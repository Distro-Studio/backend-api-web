<?php

namespace App\Services\Payroll;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class Pph21Calculator
{
    /** Batas atas lapisan PKP => tarif (UU HPP No. 7 Tahun 2021). */
    private const LAPISAN_TARIF = [
        [60_000_000, 0.05],
        [250_000_000, 0.15],
        [500_000_000, 0.25],
        [5_000_000_000, 0.30],
        [PHP_INT_MAX, 0.35],
    ];

    private const BIAYA_JABATAN_MAKS_PER_BULAN = 500_000;

    public static function pajakProgresif($pkp): float
    {
        $pajak = 0.0;
        $batasBawah = 0;

        foreach (self::LAPISAN_TARIF as [$batasAtas, $tarif]) {
            if ($pkp <= $batasBawah) {
                break;
            }
            $pajak += (min($pkp, $batasAtas) - $batasBawah) * $tarif;
            $batasBawah = $batasAtas;
        }

        return $pajak;
    }

    public static function biayaJabatan($brutoSetahun, int $jumlahBulan): float
    {
        return min(0.05 * $brutoSetahun, self::BIAYA_JABATAN_MAKS_PER_BULAN * $jumlahBulan);
    }

    /**
     * PPh 21 setahun. $iuranSetahun hanya berisi premi; tagihan obat dan koperasi
     * adalah utang karyawan sehingga tidak mengurangi penghasilan kena pajak.
     */
    public static function pajakSetahun($brutoSetahun, $iuranSetahun, $ptkp, int $jumlahBulan): float
    {
        $pkp = $brutoSetahun - self::biayaJabatan($brutoSetahun, $jumlahBulan) - $iuranSetahun - $ptkp;

        // PKP dibulatkan ke bawah hingga ribuan penuh (Pasal 17 ayat (4) UU PPh)
        return self::pajakProgresif(max(0, floor($pkp / 1000) * 1000));
    }

    /** PPh 21 Januari - November dengan tarif efektif rata-rata (TER). */
    public function bulanan($brutoTotal, $ptkpId): float
    {
        $ptkp = $this->ptkp($ptkpId);
        if (! $ptkp) {
            Log::warning("| PPH21 | PTKP ID '{$ptkpId}' tidak ditemukan. PPh21 bulanan diset 0.");

            return 0;
        }

        $ter = DB::table('ters')
            ->where('kategori_ter_id', $ptkp->kategori_ter_id)
            ->where('from_ter', '<=', $brutoTotal)
            ->where(fn ($q) => $q->where('to_ter', '>=', $brutoTotal)->orWhereNull('to_ter'))
            ->whereNull('deleted_at')
            ->first();
        if (! $ter) {
            Log::warning("| PPH21 | Tarif TER tidak ditemukan. Kategori TER ID '{$ptkp->kategori_ter_id}', bruto {$brutoTotal}.");

            return 0;
        }

        return ceil(($ter->percentage / 100) * $brutoTotal);
    }

    /**
     * PPh 21 masa Desember = pajak setahun dikurangi pajak yang sudah dipotong Januari - November.
     * Hasilnya negatif bila pajak yang sudah dipotong berlebih (dikembalikan ke karyawan).
     */
    public function desember(int $dataKaryawanId, $brutoDesember, $premiDesember, $ptkpId, ?int $tahun = null): float
    {
        $ptkp = $this->ptkp($ptkpId);
        if (! $ptkp) {
            Log::warning("| PPH21 | PTKP ID '{$ptkpId}' tidak ditemukan. PPh21 Desember diset 0.");

            return 0;
        }

        $tahun ??= Carbon::now('Asia/Jakarta')->year;

        // Slip Desember sengaja dikecualikan: nilainya sudah diberikan lewat parameter
        $sebelumnya = DB::table('penggajians')
            ->where('data_karyawan_id', $dataKaryawanId)
            ->where('tgl_penggajian', '>=', "{$tahun}-01-01 00:00:00")
            ->where('tgl_penggajian', '<', "{$tahun}-12-01 00:00:00")
            ->get(['tgl_penggajian', 'gaji_bruto', 'total_premi', 'pph_21']);

        $jumlahBulan = $sebelumnya->map(fn ($p) => substr($p->tgl_penggajian, 0, 7))->unique()->count() + 1;

        $pajakSetahun = self::pajakSetahun(
            $sebelumnya->sum('gaji_bruto') + $brutoDesember,
            $sebelumnya->sum('total_premi') + $premiDesember,
            $ptkp->nilai,
            $jumlahBulan
        );

        return ceil($pajakSetahun - $sebelumnya->sum('pph_21'));
    }

    private function ptkp($ptkpId): ?object
    {
        return $ptkpId ? DB::table('ptkps')->where('id', $ptkpId)->whereNull('deleted_at')->first() : null;
    }
}
