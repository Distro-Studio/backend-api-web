<?php

namespace App\Exports\Perusahaan;

use App\Services\LaporanDiklat;
use Carbon\Carbon;
use Maatwebsite\Excel\Concerns\Exportable;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;

class MasaDiklatExport implements FromCollection, WithHeadings
{
    use Exportable;

    public function __construct(private array $filters)
    {
    }

    public function collection()
    {
        $laporan = new LaporanDiklat($this->filters);
        $karyawan = $laporan->karyawan()->get();
        $diklat = $laporan->diklatPerUser($karyawan->pluck('user_id'));

        return $karyawan->values()->map(function ($k, $i) use ($diklat) {
            $milik = $diklat->get($k->user_id, collect())->pluck('diklats');

            return [
                $i + 1,
                $k->nik,
                $k->users->nama ?? 'N/A',
                $k->unit_kerjas->nama_unit ?? 'N/A',
                $milik->pluck('nama')->implode(', ') ?: 'N/A',
                $milik->map(fn ($d) => $this->tanggal($d))->implode(', ') ?: 'N/A',
                $this->formatDuration((int) $k->jam_periode),
            ];
        });
    }

    public function headings(): array
    {
        return ['no', 'nik', 'nama', 'unit_kerja', 'nama_pelatihan', 'tanggal_pelatihan', 'durasi'];
    }

    private function tanggal($diklat): string
    {
        $mulai = Carbon::parse($diklat->tgl_mulai)->format('d-m-Y');
        $selesai = Carbon::parse($diklat->tgl_selesai)->format('d-m-Y');

        return $mulai === $selesai ? $mulai : "{$mulai} s/d {$selesai}";
    }

    private function formatDuration(int $detik): string
    {
        return sprintf('%d jam %d menit', intdiv($detik, 3600), intdiv($detik % 3600, 60));
    }
}
