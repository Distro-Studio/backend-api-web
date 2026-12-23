<?php

namespace App\Services\Payroll;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PremiCalculator
{
    private const PREMI_BPJS_KESEHATAN = 1;

    private const KELUARGA_TAMBAHAN = ['Anak Ke-4', 'Anak Ke-5', 'Bapak', 'Ibu', 'Bapak Mertua', 'Ibu Mertua'];

    /**
     * Premi milik karyawan beserta besarannya. Total premi dan rincian slip gaji
     * sama-sama diambil dari sini supaya angkanya tidak bisa berbeda.
     *
     * @return Collection<int, array{nama_premi: string, besaran: float}>
     */
    public function untukKaryawan(int $dataKaryawanId, $bruto, $brutoTotal, $gajiPokok): Collection
    {
        $premis = DB::table('pengurang_gajis')
            ->join('premis', 'pengurang_gajis.premi_id', '=', 'premis.id')
            ->where('pengurang_gajis.data_karyawan_id', $dataKaryawanId)
            ->whereNull('pengurang_gajis.deleted_at')
            ->select('premis.*')
            ->get();

        return $premis->map(fn ($premi) => [
            'nama_premi' => $premi->nama_premi,
            'besaran' => self::hitung(
                $premi,
                $bruto,
                $brutoTotal,
                $gajiPokok,
                $premi->id == self::PREMI_BPJS_KESEHATAN ? $this->jumlahKeluargaTambahan($dataKaryawanId) : 0
            ),
        ]);
    }

    public static function hitung(object $premi, $bruto, $brutoTotal, $gajiPokok, int $keluargaTambahan = 0): float
    {
        $basis = match ((int) $premi->kategori_potongan_id) {
            3 => $brutoTotal,
            2 => $gajiPokok,
            default => $bruto,
        };
        $basisRate = self::batasi($basis, $premi->minimal_rate, $premi->maksimal_rate);

        if ($premi->id == self::PREMI_BPJS_KESEHATAN) {
            return ($premi->besaran_premi / 100) * $basisRate * (1 + $keluargaTambahan);
        }

        if ($premi->jenis_premi != 0) { // Nominal
            return (float) $premi->besaran_premi;
        }

        return ($premi->besaran_premi / 100) * ($premi->has_custom_formula ? $basisRate : $basis);
    }

    public static function batasi($basis, $minimal, $maksimal): float
    {
        if (! is_null($minimal)) {
            $basis = max($basis, $minimal);
        }
        if (! is_null($maksimal)) {
            $basis = min($basis, $maksimal);
        }

        return (float) $basis;
    }

    private function jumlahKeluargaTambahan(int $dataKaryawanId): int
    {
        $keluarga = DB::table('data_keluargas')
            ->where('data_karyawan_id', $dataKaryawanId)
            ->where('is_bpjs', 1)
            ->where('status_hidup', 1)
            ->whereNotNull('verifikator_1')
            ->get();

        // Selama masih ada anggota keluarga yang belum disetujui, tidak ada tambahan premi
        if (! $keluarga->every(fn ($k) => $k->status_keluarga_id == 2)) {
            return 0;
        }

        return $keluarga->whereIn('hubungan', self::KELUARGA_TAMBAHAN)->count();
    }
}
