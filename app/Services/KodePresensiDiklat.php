<?php

namespace App\Services;

use App\Models\Diklat;
use Illuminate\Support\Str;

/**
 * Kode QR presensi diklat yang berganti tiap 30 detik.
 * File ini harus sama persis di backend web (pembuat kode) dan backend mobile (pemeriksa kode).
 */
class KodePresensiDiklat
{
    public const DETIK = 30;

    public static function buat(Diklat $diklat): string
    {
        if (! $diklat->kunci_presensi) {
            // Kondisi whereNull mencegah dua panitia saling menimpa kunci
            Diklat::whereKey($diklat->id)->whereNull('kunci_presensi')->update(['kunci_presensi' => Str::random(64)]);
            $diklat->refresh();
        }

        return self::kode($diklat, self::slot());
    }

    /** Diklat pemilik kode, atau null bila kode salah atau sudah kedaluwarsa. */
    public static function periksa(string $kode): ?Diklat
    {
        [$id] = explode('.', $kode);
        $diklat = ctype_digit($id) ? Diklat::find((int) $id) : null;
        if (! $diklat?->kunci_presensi) {
            return null;
        }

        // Satu slot sebelum dan sesudah, untuk jeda saat memindai dan selisih jam antar server
        foreach ([0, -1, 1] as $geser) {
            if (hash_equals(self::kode($diklat, self::slot() + $geser), $kode)) {
                return $diklat;
            }
        }

        return null;
    }

    public static function sisaDetik(): int
    {
        return self::DETIK - now()->getTimestamp() % self::DETIK;
    }

    private static function slot(): int
    {
        return intdiv(now()->getTimestamp(), self::DETIK);
    }

    private static function kode(Diklat $diklat, int $slot): string
    {
        return $diklat->id . '.' . substr(hash_hmac('sha256', $diklat->id . '|' . $slot, $diklat->kunci_presensi), 0, 24);
    }
}
