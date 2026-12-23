<?php

namespace App\Services;

use App\Models\Cuti;
use App\Models\Lembur;
use App\Models\Presensi;
use App\Models\RiwayatIzin;
use App\Models\User;
use Carbon\Carbon;

/** Ringkasan kehadiran sebagai informasi pendamping penilaian. Tidak memengaruhi nilai. */
class RekapPresensi
{
    public static function untukPenilaian(User $user): array
    {
        // Sama dengan syarat penilaian: magang 3 bulan, selain itu 1 tahun
        $sampai = Carbon::now('Asia/Jakarta');
        $dari = $user->data_karyawans?->status_karyawan_id == 3 ? $sampai->copy()->subMonthsNoOverflow(3) : $sampai->copy()->subYearNoOverflow();
        $dari->addDay();
        $rentang = [$dari->format('Y-m-d'), $sampai->format('Y-m-d')];

        // Lembur di luar jadwal bukan hari kerja biasa
        $lembur = Lembur::where('user_id', $user->id)->whereNotNull('presensi_id')->pluck('presensi_id');
        $presensi = Presensi::where('user_id', $user->id)
            ->whereBetween('jam_masuk', [$rentang[0] . ' 00:00:00', $rentang[1] . ' 23:59:59'])
            ->whereNotIn('id', $lembur)
            ->pluck('kategori_presensi_id')->countBy();

        $cuti = Cuti::where('user_id', $user->id)->where('status_cuti_id', 4)->get(['tgl_from', 'tgl_to'])
            ->sum(fn ($c) => HakCutiService::hariDalamPeriode(Carbon::parse($c->tgl_from), Carbon::parse($c->tgl_to), $dari, $sampai));

        return [
            'dari' => $rentang[0],
            'sampai' => $rentang[1],
            'hadir' => $presensi->get(1, 0) + $presensi->get(2, 0),
            'terlambat' => $presensi->get(2, 0),
            'alfa' => $presensi->get(4, 0),
            'cuti_hari' => $cuti,
            'izin' => RiwayatIzin::where('user_id', $user->id)->where('status_izin_id', 2)->whereBetween('tgl_izin', $rentang)->count(),
        ];
    }
}
