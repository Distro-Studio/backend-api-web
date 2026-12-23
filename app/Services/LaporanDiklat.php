<?php

namespace App\Services;

use App\Models\DataKaryawan;
use App\Models\Diklat;
use App\Models\PesertaDiklat;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

/** Satu sumber data untuk daftar dan export masa diklat, supaya isinya selalu sama. */
class LaporanDiklat
{
    private Carbon $dari;
    private Carbon $sampai;

    public function __construct(private array $filters)
    {
        $lengkap = !empty($filters['tgl_mulai']) && !empty($filters['tgl_selesai']);
        $this->dari = $lengkap ? Carbon::parse($filters['tgl_mulai']) : now('Asia/Jakarta')->startOfYear();
        $this->sampai = $lengkap ? Carbon::parse($filters['tgl_selesai']) : now('Asia/Jakarta')->endOfYear();
    }

    /** Karyawan yang lolos filter, dengan kolom jam_periode (detik). */
    public function karyawan(): Builder
    {
        $total = $this->diakui()->whereColumn('peserta_diklats.peserta', 'data_karyawans.user_id')
            ->selectRaw('COALESCE(SUM(peserta_diklats.jam_diakui), 0)');

        $query = DataKaryawan::where('data_karyawans.id', '!=', 1)
            ->select('data_karyawans.*')
            ->selectSub($total, 'jam_periode')
            ->with(['users.roles', 'users.foto_profiles', 'unit_kerjas', 'status_karyawans'])
            ->whereHas('users', fn ($q) => $q->whereIn('status_aktif', (array) ($this->filters['status_aktif'] ?? 2)))
            ->orderBy('nik');

        if (!empty($this->filters['unit_kerja'])) {
            $query->whereIn('unit_kerja_id', (array) $this->filters['unit_kerja']);
        }
        if (isset($this->filters['less_than'])) {
            $query->where($total, '<=', (int) $this->filters['less_than']);
        }
        if (isset($this->filters['more_than'])) {
            $query->where($total, '>', (int) $this->filters['more_than']);
        }
        if (!empty($this->filters['search'])) {
            $cari = '%' . $this->filters['search'] . '%';
            $query->where(fn ($q) => $q->where('nik', 'like', $cari)->orWhereHas('users', fn ($u) => $u->where('nama', 'like', $cari)));
        }

        return $query;
    }

    /** Diklat yang sudah final dan jamnya diakui, dikelompokkan per user. */
    public function diklatPerUser(iterable $userIds)
    {
        return $this->diakui()->whereIn('peserta_diklats.peserta', collect($userIds))
            ->select('peserta_diklats.*')
            ->with(['diklats.kategori_diklats', 'diklats.status_diklats'])
            ->orderBy('peserta_diklats.id')
            ->get()
            ->groupBy('peserta');
    }

    private function diakui(): Builder
    {
        return PesertaDiklat::query()
            ->join('diklats', 'diklats.id', '=', 'peserta_diklats.diklat_id')
            ->whereNotNull('peserta_diklats.jam_diakui')
            ->whereRaw('(' . Diklat::TGL_MULAI . ') BETWEEN ? AND ?', [$this->dari->format('Y-m-d'), $this->sampai->format('Y-m-d')]);
    }
}
