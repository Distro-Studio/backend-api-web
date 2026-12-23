<?php

namespace App\Imports\Presensi;

use App\Models\Cuti;
use App\Models\DataKaryawan;
use App\Models\HariLibur;
use App\Models\Jadwal;
use App\Models\KategoriPresensi;
use App\Models\Lembur;
use App\Models\LokasiKantor;
use App\Models\NonShift;
use App\Models\Presensi;
use App\Models\RewardbulanLalu;
use App\Models\RiwayatIzin;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Maatwebsite\Excel\Concerns\Importable;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

/**
 * Menerima dua bentuk file:
 * - ekspor mesin absensi: tanggal, jam, pin (satu baris per scan)
 * - template aplikasi: nik, tanggal_masuk, jam_masuk, jam_keluar (satu baris per hari kerja)
 *
 * Baris yang salah dicatat di $gagal, baris lain tetap disimpan. Mengimpor file yang
 * sama berulang kali menghasilkan data yang sama.
 */
class PresensiImportNew implements ToCollection, WithHeadingRow
{
    use Importable;

    /** Scan lebih jauh dari ini terhadap jam kerja tidak dianggap milik jam kerja tersebut. */
    private const TOLERANSI_DETIK = 6 * 3600;

    private const HARI = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];

    public int $berhasil = 0;

    /** @var array<int, array{baris: int, pin: string, alasan: string}> */
    public array $gagal = [];

    private Collection $karyawan;

    private Collection $kategori;

    private Collection $nonShifts;

    private Collection $hariLibur;

    private ?LokasiKantor $lokasi;

    public function __construct()
    {
        $this->karyawan = DataKaryawan::with('unit_kerjas')->get(['id', 'nik', 'user_id', 'unit_kerja_id']);
        $this->kategori = KategoriPresensi::pluck('id', 'label');
        $this->nonShifts = NonShift::all()->keyBy('nama');
        $this->hariLibur = HariLibur::pluck('tanggal')->map(fn ($tanggal) => substr($tanggal, 0, 10))->flip();
        $this->lokasi = LokasiKantor::first();
    }

    public function collection(Collection $rows)
    {
        $scanPerKaryawan = [];

        foreach ($rows as $index => $row) {
            if ($row->filter(fn ($nilai) => trim((string) $nilai) !== '')->isEmpty()) {
                continue;
            }

            $baris = $index + 2; // baris 1 adalah judul kolom
            $pin = trim((string) ($row['pin'] ?? $row['nik'] ?? ''));

            try {
                $karyawan = $this->cariKaryawan($pin);
                foreach ($this->bacaScan($row) as $scan) {
                    $scanPerKaryawan[$karyawan->id][] = $scan + ['baris' => $baris, 'pin' => $pin];
                }
            } catch (\InvalidArgumentException $e) {
                $this->catatGagal($baris, $pin, $e->getMessage());
            }
        }

        foreach ($scanPerKaryawan as $dataKaryawanId => $scans) {
            $karyawan = $this->karyawan->firstWhere('id', $dataKaryawanId);
            try {
                DB::transaction(fn () => $this->prosesKaryawan($karyawan, collect($scans)->sortBy('waktu')->values()));
            } catch (\Throwable $e) {
                Log::channel('import_presensi')->error("Gagal memproses karyawan ID {$dataKaryawanId}: {$e->getMessage()}", ['file' => $e->getFile(), 'line' => $e->getLine()]);
                foreach (collect($scans)->unique('baris') as $scan) {
                    $this->catatGagal($scan['baris'], $scan['pin'], 'Terjadi kesalahan sistem saat menyimpan data karyawan ini.');
                }
            }
        }

        usort($this->gagal, fn ($a, $b) => $a['baris'] <=> $b['baris']);
    }

    /* ============================ Membaca file ============================ */

    /** @return array<int, array{waktu: Carbon, jenis: ?string}> jenis null berarti ditentukan dari jam kerja */
    private function bacaScan(Collection $row): array
    {
        if (! $row->has('jam_masuk')) {
            return [['waktu' => $this->gabung($row['tanggal'] ?? null, $row['jam'] ?? null), 'jenis' => null]];
        }

        $masuk = $this->gabung($row['tanggal_masuk'] ?? $row['tanggal'] ?? null, $row['jam_masuk']);
        $scans = [['waktu' => $masuk, 'jenis' => 'masuk']];

        if (trim((string) ($row['jam_keluar'] ?? '')) !== '') {
            $keluar = $this->gabung($row['tanggal_masuk'] ?? $row['tanggal'] ?? null, $row['jam_keluar']);
            $scans[] = ['waktu' => $keluar->lte($masuk) ? $keluar->addDay() : $keluar, 'jenis' => 'keluar', 'masuk' => $masuk];
        }

        return $scans;
    }

    private function gabung($tanggal, $jam): Carbon
    {
        return Carbon::parse(
            $this->baca($tanggal, 'Y-m-d', ['d-m-Y', 'd/m/Y', 'Y-m-d'], 'Tanggal', 'dd-mm-yyyy').' '.
            $this->baca($jam, 'H:i:s', ['H:i:s', 'H:i', 'G:i:s', 'G:i'], 'Jam', 'jj:mm:dd')
        );
    }

    /** Sel bertipe tanggal atau jam di Excel terbaca sebagai angka. */
    private function baca($nilai, string $hasil, array $format, string $nama, string $contoh): string
    {
        if ($nilai instanceof \DateTimeInterface) {
            return $nilai->format($hasil);
        }

        $nilai = trim((string) $nilai);
        if ($nilai === '') {
            throw new \InvalidArgumentException("{$nama} kosong.");
        }
        if (is_numeric($nilai)) {
            return ExcelDate::excelToDateTimeObject((float) $nilai)->format($hasil);
        }
        foreach ($format as $f) {
            if (Carbon::hasFormat($nilai, $f)) {
                return Carbon::createFromFormat("!{$f}", $nilai)->format($hasil);
            }
        }

        throw new \InvalidArgumentException("{$nama} '{$nilai}' tidak valid. Gunakan format {$contoh}.");
    }

    private function cariKaryawan(string $nik): DataKaryawan
    {
        if (! ctype_digit($nik)) {
            throw new \InvalidArgumentException($nik === '' ? 'PIN / NIK kosong.' : "PIN / NIK '{$nik}' harus berupa angka.");
        }

        if (strlen($nik) >= 2 && strlen($nik) <= 4) {
            $akhiran = str_pad($nik, 4, '0', STR_PAD_LEFT);
            $cocok = $this->karyawan->filter(fn ($k) => strlen((string) $k->nik) >= 4 && str_ends_with((string) $k->nik, $akhiran));
        } elseif (strlen($nik) === 8) {
            $cocok = $this->karyawan->where('nik', $nik);
        } else {
            throw new \InvalidArgumentException("PIN / NIK '{$nik}' tidak valid. Gunakan 2-4 digit terakhir atau 8 digit penuh.");
        }

        if ($cocok->isEmpty()) {
            throw new \InvalidArgumentException("Karyawan dengan PIN / NIK '{$nik}' tidak ditemukan.");
        }
        if ($cocok->count() > 1) {
            throw new \InvalidArgumentException("Lebih dari satu karyawan memiliki NIK berakhiran '{$nik}'. Gunakan NIK 8 digit.");
        }

        return $cocok->first();
    }

    private function catatGagal(int $baris, string $pin, string $alasan): void
    {
        $this->gagal[] = ['baris' => $baris, 'pin' => $pin, 'alasan' => $alasan];
        Log::channel('import_presensi')->warning("Baris {$baris} (PIN {$pin}): {$alasan}");
    }

    /* ============================ Mencocokkan ke jam kerja ============================ */

    private function prosesKaryawan(DataKaryawan $karyawan, Collection $scans): void
    {
        $jamKerja = $this->jamKerja($karyawan, $scans->first()['waktu'], $scans->last()['waktu']);
        $perJamKerja = [];

        foreach ($scans as $scan) {
            // Jam pulang dari template mengikuti jam kerja dari jam masuknya
            $terdekat = $this->terdekat($jamKerja, $scan['masuk'] ?? $scan['waktu']);
            if ($terdekat === null) {
                $this->catatGagal($scan['baris'], $scan['pin'], 'Tidak ada jadwal, jam kerja, atau lembur di sekitar '.$scan['waktu']->format('d-m-Y H:i:s').'.');

                continue;
            }
            $perJamKerja[$terdekat][] = $scan;
        }

        $bulan = [];
        foreach ($perJamKerja as $i => $kelompok) {
            if ($this->simpan($karyawan, $jamKerja[$i], collect($kelompok))) {
                $bulan[$jamKerja[$i]['mulai']->format('Y-m')] = max($bulan[$jamKerja[$i]['mulai']->format('Y-m')] ?? '', $jamKerja[$i]['mulai']->format('Y-m-d'));
            }
        }

        foreach ($bulan as $tanggalTerakhir) {
            $this->perbaruiReward($karyawan, Carbon::parse($tanggalTerakhir));
        }
    }

    /** @return array<int, array{jenis: string, mulai: Carbon, selesai: Carbon, jadwal_id: ?int, lembur: ?Lembur}> */
    private function jamKerja(DataKaryawan $karyawan, Carbon $dari, Carbon $sampai): array
    {
        $dari = $dari->copy()->subDay()->startOfDay();
        $sampai = $sampai->copy()->addDay()->startOfDay();
        $hasil = [];

        if (($karyawan->unit_kerjas->jenis_karyawan ?? null) == 1) {
            $jadwals = Jadwal::with('shifts')
                ->where('user_id', $karyawan->user_id)
                ->whereDate('tgl_mulai', '<=', $sampai->format('Y-m-d'))
                ->where(fn ($q) => $q->whereNull('tgl_selesai')->orWhereDate('tgl_selesai', '>=', $dari->format('Y-m-d')))
                ->get()
                ->filter(fn ($jadwal) => $jadwal->shifts?->jam_from && $jadwal->shifts?->jam_to);
            foreach ($jadwals as $jadwal) {
                $hasil[] = $this->rentang('shift', substr($jadwal->tgl_mulai, 0, 10), $jadwal->shifts->jam_from, $jadwal->shifts->jam_to, $jadwal->id);
            }
        } else {
            for ($tanggal = $dari->copy(); $tanggal->lte($sampai); $tanggal->addDay()) {
                if ($jam = $this->jamNonShift($tanggal)) {
                    $hasil[] = $this->rentang('non_shift', $tanggal->format('Y-m-d'), $jam->jam_from, $jam->jam_to);
                }
            }
        }

        $lemburs = Lembur::where('user_id', $karyawan->user_id)->where('tipe_lembur', 'luar_jadwal')->get()
            ->filter(fn ($lembur) => $lembur->jam_mulai && Carbon::parse($lembur->tgl_pengajuan)->between($dari, $sampai));
        foreach ($lemburs as $lembur) {
            $hasil[] = $this->rentang('lembur', Carbon::parse($lembur->tgl_pengajuan)->format('Y-m-d'), $lembur->jam_mulai, $lembur->jam_selesai, null, $lembur);
        }

        return $hasil;
    }

    private function jamNonShift(Carbon $tanggal): ?NonShift
    {
        if ($tanggal->isSunday() || $this->hariLibur->has($tanggal->format('Y-m-d'))) {
            return null;
        }
        $jam = $this->nonShifts->get(self::HARI[$tanggal->dayOfWeek]);

        return $jam?->jam_from && $jam->jam_to ? $jam : null;
    }

    private function rentang(string $jenis, string $tanggal, string $dari, string $sampai, ?int $jadwalId = null, ?Lembur $lembur = null): array
    {
        $mulai = Carbon::parse("{$tanggal} {$dari}");
        $selesai = Carbon::parse("{$tanggal} {$sampai}");

        return [
            'jenis' => $jenis,
            'mulai' => $mulai,
            'selesai' => $selesai->lte($mulai) ? $selesai->addDay() : $selesai,
            'jadwal_id' => $jadwalId,
            'lembur' => $lembur,
        ];
    }

    private function terdekat(array $jamKerja, Carbon $waktu): ?int
    {
        $terdekat = null;
        $jarakTerdekat = self::TOLERANSI_DETIK + 1;

        foreach ($jamKerja as $i => $jam) {
            $jarak = max(0, $jam['mulai']->timestamp - $waktu->timestamp, $waktu->timestamp - $jam['selesai']->timestamp);
            if ($jarak < $jarakTerdekat) {
                [$terdekat, $jarakTerdekat] = [$i, $jarak];
            }
        }

        return $terdekat;
    }

    /* ============================ Menyimpan ============================ */

    private function simpan(DataKaryawan $karyawan, array $jam, Collection $scans): bool
    {
        $presensi = $this->presensiTersimpan($karyawan, $jam);
        if ($presensi && $presensi->kategori_presensi_id == $this->kategori['Cuti']) {
            foreach ($scans as $scan) {
                $this->catatGagal($scan['baris'], $scan['pin'], 'Karyawan tercatat cuti pada '.$jam['mulai']->format('d-m-Y').'.');
            }

            return false;
        }

        $tengah = $jam['mulai']->copy()->addSeconds(intdiv($jam['selesai']->timestamp - $jam['mulai']->timestamp, 2));
        $masuk = $scans->filter(fn ($s) => $s['jenis'] === 'masuk' || (! $s['jenis'] && $s['waktu']->lte($tengah)))->pluck('waktu');
        $keluar = $scans->filter(fn ($s) => $s['jenis'] === 'keluar' || (! $s['jenis'] && $s['waktu']->gt($tengah)))->pluck('waktu');

        if ($presensi) {
            $masuk->push(Carbon::parse($presensi->jam_masuk));
            if ($presensi->jam_keluar) {
                $keluar->push(Carbon::parse($presensi->jam_keluar));
            }
        } elseif ($masuk->isEmpty() && $keluar->count() > 1) {
            $masuk->push($keluar->min()); // datang setelah lewat setengah jam kerja
        }

        if ($masuk->isEmpty()) {
            foreach ($scans as $scan) {
                $this->catatGagal($scan['baris'], $scan['pin'], 'Hanya ada scan pulang untuk '.$jam['mulai']->format('d-m-Y').', scan masuk tidak ditemukan.');
            }

            return false;
        }

        $jamMasuk = $masuk->min();
        $jamKeluar = $keluar->max();
        $jamKeluar = $jamKeluar && $jamKeluar->gt($jamMasuk) ? $jamKeluar : null;
        $terlambat = $jam['jenis'] !== 'lembur' && $jamMasuk->gt($jam['mulai']);

        $data = [
            'user_id' => $karyawan->user_id,
            'data_karyawan_id' => $karyawan->id,
            'jadwal_id' => $jam['jadwal_id'],
            'jam_masuk' => $jamMasuk->format('Y-m-d H:i:s'),
            'jam_keluar' => $jamKeluar?->format('Y-m-d H:i:s'),
            'durasi' => $jamKeluar ? $jamMasuk->diffInSeconds($jamKeluar) : null,
            'lat' => $presensi->lat ?? $this->lokasi?->lat,
            'long' => $presensi->long ?? $this->lokasi?->long,
            'latkeluar' => $jamKeluar ? ($presensi->latkeluar ?? $this->lokasi?->lat) : null,
            'longkeluar' => $jamKeluar ? ($presensi->longkeluar ?? $this->lokasi?->long) : null,
            'kategori_presensi_id' => $this->kategori[$terlambat ? 'Terlambat' : 'Tepat Waktu'],
            'is_pembatalan_reward' => $jam['jenis'] !== 'lembur' && ($terlambat || ($jamKeluar && $jamKeluar->lt($jam['selesai']))),
        ];

        $presensi ? $presensi->update($data) : $presensi = Presensi::create($data);
        $jam['lembur']?->update(['presensi_id' => $presensi->id]);
        $this->berhasil++;

        return $jam['jenis'] !== 'lembur';
    }

    private function presensiTersimpan(DataKaryawan $karyawan, array $jam): ?Presensi
    {
        if ($jam['jenis'] === 'lembur') {
            return $jam['lembur']->presensi_id ? Presensi::find($jam['lembur']->presensi_id) : null;
        }

        $query = Presensi::where('user_id', $karyawan->user_id);
        if ($jam['jadwal_id'] && $presensi = (clone $query)->where('jadwal_id', $jam['jadwal_id'])->first()) {
            return $presensi;
        }

        return $query->whereNull('jadwal_id')
            ->whereDate('jam_masuk', $jam['mulai']->format('Y-m-d'))
            ->whereNotIn('id', Lembur::whereNotNull('presensi_id')->select('presensi_id'))
            ->first();
    }

    /* ============================ Reward presensi ============================ */

    /** Reward diberikan bila semua hari kerja hingga tanggal terakhir yang diimpor hadir penuh dan tepat waktu. */
    private function perbaruiReward(DataKaryawan $karyawan, Carbon $sampai): void
    {
        $awal = $sampai->copy()->startOfMonth();
        $berjalan = Carbon::now('Asia/Jakarta')->startOfMonth()->format('Y-m');

        $layak = ! $this->adaIzin($karyawan, $awal)
            && ! $this->adaCutiNonAdministratif($karyawan, $awal)
            && $this->semuaHariKerjaTepatWaktu($karyawan, $awal, $sampai);

        if ($awal->format('Y-m') === $berjalan) {
            DataKaryawan::whereKey($karyawan->id)->update(['status_reward_presensi' => $layak]);
        } elseif ($awal->copy()->addMonth()->format('Y-m') === $berjalan) {
            // Bulan yang akan dibayar pada penggajian berikutnya disimpan terpisah
            RewardbulanLalu::updateOrCreate(['data_karyawan_id' => $karyawan->id], ['status_reward' => $layak]);
        }
    }

    private function semuaHariKerjaTepatWaktu(DataKaryawan $karyawan, Carbon $awal, Carbon $sampai): bool
    {
        $hadir = Presensi::where('data_karyawan_id', $karyawan->id)
            ->whereDate('jam_masuk', '>=', $awal->format('Y-m-d'))
            ->whereDate('jam_masuk', '<=', $sampai->copy()->addDay()->format('Y-m-d'))
            ->whereNotIn('id', Lembur::whereNotNull('presensi_id')->select('presensi_id'))
            ->get()
            ->filter(fn ($p) => $p->is_anulir_presensi
                || ($p->kategori_presensi_id == $this->kategori['Tepat Waktu'] && ! $p->is_pembatalan_reward));

        if (($karyawan->unit_kerjas->jenis_karyawan ?? null) == 1) {
            return Jadwal::where('user_id', $karyawan->user_id)
                ->whereHas('shifts')
                ->whereDate('tgl_mulai', '>=', $awal->format('Y-m-d'))
                ->whereDate('tgl_mulai', '<=', $sampai->format('Y-m-d'))
                ->pluck('id')
                ->diff($hadir->pluck('jadwal_id'))
                ->isEmpty();
        }

        $tanggalHadir = $hadir->map(fn ($p) => substr($p->jam_masuk, 0, 10))->flip();
        $cuti = Cuti::where('user_id', $karyawan->user_id)->where('status_cuti_id', 4)->get(['tgl_from', 'tgl_to']);

        for ($tanggal = $awal->copy(); $tanggal->lte($sampai); $tanggal->addDay()) {
            $sedangCuti = $cuti->contains(fn ($c) => $tanggal->between(Carbon::parse($c->tgl_from)->startOfDay(), Carbon::parse($c->tgl_to)->endOfDay()));
            if ($this->jamNonShift($tanggal) && ! $sedangCuti && ! $tanggalHadir->has($tanggal->format('Y-m-d'))) {
                return false;
            }
        }

        return true;
    }

    private function adaIzin(DataKaryawan $karyawan, Carbon $awal): bool
    {
        return RiwayatIzin::where('user_id', $karyawan->user_id)
            ->where('tgl_izin', 'like', $awal->format('Y-m').'%')
            ->where('status_izin_id', 2)
            ->exists();
    }

    private function adaCutiNonAdministratif(DataKaryawan $karyawan, Carbon $awal): bool
    {
        return Cuti::where('user_id', $karyawan->user_id)
            ->where('status_cuti_id', 4)
            ->whereHas('tipe_cutis', fn ($q) => $q->where('cuti_administratif', 0))
            ->get(['tgl_from', 'tgl_to'])
            ->contains(fn ($cuti) => Carbon::parse($cuti->tgl_from)->lte($awal->copy()->endOfMonth()) && Carbon::parse($cuti->tgl_to)->gte($awal));
    }
}
