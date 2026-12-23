<?php

namespace App\Services;

use App\Models\DataKaryawan;
use App\Models\Diklat;
use App\Models\PesertaDiklat;
use App\Models\PresensiDiklat;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class DiklatService
{
    /** Tambahkan jam diklat ke karyawan, paling banyak satu kali per peserta. */
    public function akui(Diklat $diklat, int $userId): bool
    {
        return DB::transaction(function () use ($diklat, $userId) {
            $peserta = PesertaDiklat::where('diklat_id', $diklat->id)->where('peserta', $userId)->lockForUpdate()->first();
            if (! $peserta || $peserta->jam_diakui !== null) {
                return false;
            }
            $peserta->update(['jam_diakui' => max(0, (int) $diklat->durasi), 'diakui_pada' => now()]);
            $this->ubahMasaDiklat($userId, (int) $diklat->durasi);

            return true;
        });
    }

    /** Tarik kembali jam yang pernah diakui. Peserta yang belum diakui tidak berubah. */
    public function batalkan(Diklat $diklat, int $userId): void
    {
        DB::transaction(function () use ($diklat, $userId) {
            $peserta = PesertaDiklat::where('diklat_id', $diklat->id)->where('peserta', $userId)->lockForUpdate()->first();
            if (! $peserta || $peserta->jam_diakui === null) {
                return;
            }
            // masa_diklat dikosongkan tiap akhir tahun, jadi jam tahun lalu sudah tidak ada di sana
            if ($peserta->diakui_pada?->isSameYear(now())) {
                $this->ubahMasaDiklat($userId, -$peserta->jam_diakui);
            }
            $peserta->update(['jam_diakui' => null, 'diakui_pada' => null]);
        });
    }

    /** Sesuaikan jam peserta yang sudah diakui setelah durasi diklat berubah. */
    public function ubahDurasi(Diklat $diklat, int $durasiBaru): void
    {
        $diakui = PesertaDiklat::where('diklat_id', $diklat->id)->whereNotNull('jam_diakui')->get();
        foreach ($diakui as $peserta) {
            if ($peserta->diakui_pada?->isSameYear(now())) {
                $this->ubahMasaDiklat($peserta->peserta, $durasiBaru - $peserta->jam_diakui);
            }
            $peserta->update(['jam_diakui' => $durasiBaru]);
        }
    }

    /** Peserta yang berhak atas sertifikat dan jam: hadir pada setiap hari diklat. */
    public function pesertaHadir(Diklat $diklat): Collection
    {
        $peserta = PesertaDiklat::where('diklat_id', $diklat->id)->pluck('peserta');
        $presensi = PresensiDiklat::where('diklat_id', $diklat->id)->get();

        if ($presensi->isEmpty() && ! config('diklat.wajib_presensi')) {
            return $peserta;
        }

        $hari = $this->hari($diklat);
        $hadir = $presensi->where('hadir', true)->groupBy('user_id')
            ->map(fn ($baris) => $baris->map(fn ($p) => Carbon::parse($p->tanggal)->format('Y-m-d'))->all());

        return $peserta->filter(fn ($id) => array_diff($hari, $hadir->get($id, [])) === [])->values();
    }

    /** @return string[] tanggal pelaksanaan, Y-m-d */
    public function hari(Diklat $diklat): array
    {
        $hari = [];
        $akhir = Carbon::parse($diklat->tgl_selesai)->startOfDay();
        for ($t = Carbon::parse($diklat->tgl_mulai)->startOfDay(); $t->lte($akhir); $t->addDay()) {
            $hari[] = $t->format('Y-m-d');
        }

        return $hari;
    }

    private function ubahMasaDiklat(int $userId, int $detik): void
    {
        $karyawan = DataKaryawan::where('user_id', $userId)->lockForUpdate()->first();
        $karyawan?->update(['masa_diklat' => max(0, (int) $karyawan->masa_diklat + $detik)]);
    }
}
