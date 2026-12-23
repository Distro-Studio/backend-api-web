<?php

namespace App\Services\Payroll;

use App\Models\Lembur;
use App\Models\Penggajian;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class LemburCalculator
{
    /**
     * Penggajian berjalan di awal bulan, jadi lembur yang dibayar adalah lembur bulan
     * kalender sebelumnya (sama dengan reward presensi). Ubah di sini bila RS
     * menetapkan tanggal cut-off lain.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function periode(CarbonInterface $tanggalPenggajian): array
    {
        $bulanLalu = Carbon::parse($tanggalPenggajian->format('Y-m-d'))->startOfMonth()->subMonth();

        return [$bulanLalu, $bulanLalu->copy()->endOfMonth()];
    }

    public static function upah($tarifPerJam, $durasiDetik): float
    {
        return $tarifPerJam * ((int) $durasiDetik / 3600);
    }

    /**
     * Lembur yang belum pernah dibayar: tanggalnya di dalam periode, atau lebih lama
     * tetapi baru diinput setelah gaji terakhir karyawan dibuat (input terlambat).
     */
    public function belumDibayar(int $userId, int $dataKaryawanId, CarbonInterface $tanggalPenggajian): Collection
    {
        [$mulai, $selesai] = self::periode($tanggalPenggajian);

        $gajiTerakhir = Penggajian::where('data_karyawan_id', $dataKaryawanId)->max('created_at');
        $gajiTerakhir = $gajiTerakhir ? Carbon::parse($gajiTerakhir) : null;

        return Lembur::where('user_id', $userId)
            ->whereNull('penggajian_id')
            ->get()
            ->filter(function (Lembur $lembur) use ($mulai, $selesai, $gajiTerakhir) {
                if (! Carbon::hasFormat($lembur->tgl_pengajuan, 'd-m-Y')) {
                    Log::error("| Lembur | Tanggal lembur ID {$lembur->id} tidak valid: '{$lembur->tgl_pengajuan}'. Tidak dibayarkan.");

                    return false;
                }
                $tanggal = Carbon::createFromFormat('!d-m-Y', $lembur->tgl_pengajuan);

                if ($tanggal->gt($selesai)) {
                    return false;
                }

                return $tanggal->gte($mulai)
                    || ($gajiTerakhir && $lembur->created_at?->gt($gajiTerakhir));
            })
            ->values();
    }

    public function total(Collection $lemburs, $tarifPerJam): float
    {
        return $lemburs->sum(fn (Lembur $lembur) => self::upah($tarifPerJam, $lembur->durasi));
    }
}
