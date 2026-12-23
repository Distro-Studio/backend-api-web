<?php

namespace App\Console\Commands;

use App\Models\Cuti;
use App\Models\HakCuti;
use App\Services\HakCutiService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Versi lama mengurangi `kuota` setiap cuti disetujui. Perintah ini mengembalikan
 * pengurangan itu untuk cuti yang disetujui sejak reset terakhir hingga perbaikan dipasang.
 */
class RekonsiliasiHakCuti extends Command
{
    protected $signature = 'app:rekonsiliasi-hak-cuti
        {--sebelum= : Tanggal (Y-m-d) server berhenti mengurangi kuota saat cuti disetujui}
        {--terapkan : Simpan hasilnya. Tanpa opsi ini hanya menampilkan daftar}';

    protected $description = 'Menampilkan atau memperbaiki kuota cuti yang terlanjur dikurangi versi lama';

    public function handle(HakCutiService $service): int
    {
        if (! Carbon::hasFormat((string) $this->option('sebelum'), 'Y-m-d')) {
            $this->error('Isi --sebelum=Y-m-d dengan tanggal perbaikan kuota (commit 2c51ec3e) dipasang di server.');

            return self::INVALID;
        }
        $sebelum = Carbon::createFromFormat('!Y-m-d', $this->option('sebelum'));

        $baris = HakCuti::with(['data_karyawans.users', 'tipe_cutis'])
            ->whereNull('direkonsiliasi_pada')
            ->get()
            ->filter(fn ($hak) => $hak->tipe_cutis && ! $hak->tipe_cutis->is_unlimited && $hak->data_karyawans)
            ->map(function (HakCuti $hak) use ($service, $sebelum) {
                $userId = $hak->data_karyawans->user_id;
                $dikurangi = (int) Cuti::where('hak_cuti_id', $hak->id)
                    ->where('status_cuti_id', 4)
                    ->where('updated_at', '<', $sebelum)
                    ->when($hak->last_reset, fn ($q, $reset) => $q->where('updated_at', '>=', $reset))
                    ->sum('durasi');
                $kuotaBaru = $hak->kuota + $dikurangi;
                if (! is_null($hak->tipe_cutis->kuota)) {
                    $kuotaBaru = max($hak->kuota, min($kuotaBaru, $hak->tipe_cutis->kuota));
                }

                return [
                    'id' => $hak->id,
                    'nik' => $hak->data_karyawans->nik,
                    'nama' => $hak->data_karyawans->users->nama ?? '-',
                    'tipe' => $hak->tipe_cutis->nama,
                    'kuota_lama' => $hak->kuota,
                    'kuota_baru' => $kuotaBaru,
                    'used_lama' => $hak->used_kuota,
                    'used_baru' => $service->terpakai($userId, $hak->tipe_cutis),
                ];
            })
            ->filter(fn ($b) => $b['kuota_lama'] !== $b['kuota_baru'] || $b['used_lama'] !== $b['used_baru'])
            ->values();

        if ($baris->isEmpty()) {
            $this->info('Tidak ada hak cuti yang perlu dikoreksi.');

            return self::SUCCESS;
        }

        $judul = array_keys($baris->first());
        $this->table($judul, $baris);

        $csv = fopen('php://temp', 'r+');
        fputcsv($csv, $judul, ',', '"', '');
        $baris->each(fn ($b) => fputcsv($csv, $b, ',', '"', ''));
        rewind($csv);
        $berkas = 'rekonsiliasi-cuti/'.now('Asia/Jakarta')->format('Ymd-His').($this->option('terapkan') ? '-diterapkan' : '-simulasi').'.csv';
        Storage::disk('local')->put($berkas, stream_get_contents($csv));
        $this->info('Daftar disimpan di '.Storage::disk('local')->path($berkas));

        if (! $this->option('terapkan')) {
            $this->warn('Simulasi: belum ada data yang diubah. Tambahkan --terapkan setelah daftar disetujui HR.');

            return self::SUCCESS;
        }

        DB::transaction(fn () => $baris->each(fn ($b) => HakCuti::whereKey($b['id'])->update([
            'kuota' => $b['kuota_baru'],
            'used_kuota' => $b['used_baru'],
            'direkonsiliasi_pada' => now(), // kuota yang sama tidak boleh ditambah dua kali
        ])));
        $this->info("{$baris->count()} hak cuti dikoreksi.");

        return self::SUCCESS;
    }
}
