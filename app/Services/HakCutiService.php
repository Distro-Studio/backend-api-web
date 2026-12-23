<?php

namespace App\Services;

use App\Models\Cuti;
use App\Models\HakCuti;
use App\Models\TipeCuti;
use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * Satu-satunya aturan perhitungan cuti:
 * - kuota    = hak penuh karyawan, tidak pernah dikurangi saat cuti dipakai
 * - terpakai = jumlah hari cuti yang disetujui penuh (status 4) dalam periode
 * - sisa     = kuota - terpakai
 *
 * File ini ada di backend web dan backend mobile. Bila diubah, ubah keduanya.
 */
class HakCutiService
{
    private const STATUS_DISETUJUI = 4;

    private const STATUS_DITOLAK = [3, 5];

    /** @return array{0: Carbon, 1: Carbon} */
    public static function tahun(?int $tahun = null): array
    {
        $awal = Carbon::create($tahun ?? Carbon::now('Asia/Jakarta')->year, 1, 1)->startOfDay();

        return [$awal, $awal->copy()->endOfYear()];
    }

    /** Jumlah hari cuti disetujui. Tipe cuti `is_alltime` dihitung sepanjang masa kerja. */
    public function terpakai(int $userId, TipeCuti $tipe, ?CarbonInterface $mulai = null, ?CarbonInterface $selesai = null, ?int $kecualiCutiId = null): int
    {
        if (! $mulai || ! $selesai) {
            [$mulai, $selesai] = self::tahun();
        }

        return (int) Cuti::where('user_id', $userId)
            ->where('tipe_cuti_id', $tipe->id)
            ->where('status_cuti_id', self::STATUS_DISETUJUI)
            ->when($kecualiCutiId, fn ($q) => $q->where('id', '!=', $kecualiCutiId))
            ->get(['id', 'tgl_from', 'tgl_to', 'durasi'])
            ->sum(fn (Cuti $cuti) => $tipe->is_alltime
                ? $cuti->durasi
                : min($cuti->durasi, self::hariDalamPeriode(Carbon::parse($cuti->tgl_from), Carbon::parse($cuti->tgl_to), $mulai, $selesai)));
    }

    /** @return array{kuota: int, used_kuota: int, sisa_kuota: int} */
    public function ringkasan(HakCuti $hakCuti, int $userId, TipeCuti $tipe, ?CarbonInterface $mulai = null, ?CarbonInterface $selesai = null): array
    {
        $terpakai = $this->terpakai($userId, $tipe, $mulai, $selesai);

        return [
            'kuota' => (int) $hakCuti->kuota,
            'used_kuota' => $terpakai,
            'sisa_kuota' => $tipe->is_unlimited ? 0 : max(0, $hakCuti->kuota - $terpakai),
        ];
    }

    /**
     * Sisa kuota yang kurang untuk cuti ini, atau null bila kuota cukup.
     * Cuti yang melewati pergantian tahun diperiksa terhadap kuota masing-masing tahun.
     */
    public function kekuranganKuota(HakCuti $hakCuti, int $userId, TipeCuti $tipe, CarbonInterface $dari, CarbonInterface $sampai, ?int $kecualiCutiId = null): ?int
    {
        if ($tipe->is_unlimited) {
            return null;
        }

        for ($tahun = $dari->year; $tahun <= $sampai->year; $tahun++) {
            [$mulai, $selesai] = self::tahun($tahun);
            $diminta = $tipe->is_alltime
                ? self::hariDalamPeriode($dari, $sampai, $dari, $sampai)
                : self::hariDalamPeriode($dari, $sampai, $mulai, $selesai);
            $sisa = $hakCuti->kuota - $this->terpakai($userId, $tipe, $mulai, $selesai, $kecualiCutiId);

            if ($diminta > $sisa) {
                return max(0, $sisa);
            }
        }

        return null;
    }

    /** Cuti lain (selain yang ditolak) pada rentang tanggal yang sama. */
    public function bentrok(int $userId, CarbonInterface $dari, CarbonInterface $sampai, ?int $kecualiCutiId = null): bool
    {
        return Cuti::where('user_id', $userId)
            ->whereNotIn('status_cuti_id', self::STATUS_DITOLAK)
            ->when($kecualiCutiId, fn ($q) => $q->where('id', '!=', $kecualiCutiId))
            ->get(['id', 'tgl_from', 'tgl_to'])
            ->contains(fn (Cuti $cuti) => self::hariDalamPeriode(Carbon::parse($cuti->tgl_from), Carbon::parse($cuti->tgl_to), $dari, $sampai) > 0);
    }

    /** Simpan ulang kolom used_kuota dari data cuti, bukan dengan menambah atau mengurangi nilainya. */
    public function sinkronkan(HakCuti $hakCuti, int $userId, TipeCuti $tipe): void
    {
        $hakCuti->update(['used_kuota' => $tipe->is_unlimited ? 0 : $this->terpakai($userId, $tipe)]);
    }

    public static function hariDalamPeriode(CarbonInterface $dari, CarbonInterface $sampai, CarbonInterface $mulai, CarbonInterface $selesai): int
    {
        // Dibandingkan sebagai tanggal polos agar zona waktu tidak menggeser hari
        $awal = max($dari->format('Y-m-d'), $mulai->format('Y-m-d'));
        $akhir = min($sampai->format('Y-m-d'), $selesai->format('Y-m-d'));

        return $awal > $akhir ? 0 : (int) Carbon::parse($awal)->diffInDays(Carbon::parse($akhir)) + 1;
    }
}
