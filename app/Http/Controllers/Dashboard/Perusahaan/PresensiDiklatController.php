<?php

namespace App\Http\Controllers\Dashboard\Perusahaan;

use App\Http\Controllers\Controller;
use App\Http\Resources\Publik\WithoutData\WithoutDataResource;
use App\Models\Diklat;
use App\Models\PesertaDiklat;
use App\Models\PresensiDiklat;
use App\Services\DiklatService;
use App\Services\KodePresensiDiklat;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

class PresensiDiklatController extends Controller
{
    /** Kode QR yang ditampilkan panitia. Frontend memanggil ulang setelah sisa_detik habis. */
    public function qr($diklatId)
    {
        if (!Gate::allows('edit diklat')) {
            return $this->pesan(Response::HTTP_FORBIDDEN, 'Anda tidak memiliki hak akses untuk melakukan proses ini.');
        }
        $diklat = Diklat::where('kategori_diklat_id', 1)->find($diklatId);
        if (!$diklat) {
            return $this->pesan(Response::HTTP_NOT_FOUND, 'Diklat internal tidak ditemukan.');
        }
        if ($diklat->status_diklat_id != 6) {
            return $this->pesan(Response::HTTP_BAD_REQUEST, "Diklat '{$diklat->nama}' belum disetujui sampai verifikasi tahap 3.");
        }

        return response()->json([
            'status' => Response::HTTP_OK,
            'message' => 'Kode presensi diklat berhasil dibuat.',
            'data' => ['kode' => KodePresensiDiklat::buat($diklat), 'sisa_detik' => KodePresensiDiklat::sisaDetik()],
        ], Response::HTTP_OK);
    }

    public function rekap(DiklatService $layanan, $diklatId)
    {
        if (!Gate::allows('view diklat')) {
            return $this->pesan(Response::HTTP_FORBIDDEN, 'Anda tidak memiliki hak akses untuk melakukan proses ini.');
        }
        $diklat = Diklat::find($diklatId);
        if (!$diklat) {
            return $this->pesan(Response::HTTP_NOT_FOUND, 'Diklat tidak ditemukan.');
        }

        $hari = $layanan->hari($diklat);
        $hadir = $layanan->pesertaHadir($diklat);
        $presensi = PresensiDiklat::where('diklat_id', $diklat->id)->get()->groupBy('user_id');

        $peserta = PesertaDiklat::with('users.data_karyawans.unit_kerjas')->where('diklat_id', $diklat->id)->get()
            ->map(function ($p) use ($hari, $hadir, $presensi) {
                $milik = $presensi->get($p->peserta, collect())->keyBy(fn ($x) => Carbon::parse($x->tanggal)->format('Y-m-d'));

                return [
                    'user_id' => $p->peserta,
                    'nama' => $p->users->nama ?? null,
                    'nik' => $p->users->data_karyawans->nik ?? null,
                    'unit_kerja' => $p->users->data_karyawans->unit_kerjas->nama_unit ?? null,
                    'berhak_sertifikat' => $hadir->contains($p->peserta),
                    'jam_diakui' => $p->jam_diakui,
                    'presensi' => collect($hari)->map(fn ($tanggal) => [
                        'tanggal' => $tanggal,
                        'hadir' => (bool) ($milik->get($tanggal)->hadir ?? false),
                        'jam_masuk' => $milik->get($tanggal)->jam_masuk ?? null,
                        'jam_keluar' => $milik->get($tanggal)->jam_keluar ?? null,
                        'metode' => $milik->get($tanggal)->metode ?? null,
                        'catatan' => $milik->get($tanggal)->catatan ?? null,
                        'diubah_oleh' => $milik->get($tanggal)->diubah_oleh ?? null,
                    ]),
                ];
            });

        return response()->json([
            'status' => Response::HTTP_OK,
            'message' => "Rekap presensi diklat '{$diklat->nama}' berhasil ditampilkan.",
            'data' => $peserta,
        ], Response::HTTP_OK);
    }

    /** Koreksi manual oleh panitia; pengubah dan alasannya selalu tersimpan. */
    public function koreksi(Request $request, DiklatService $layanan, $diklatId)
    {
        if (!Gate::allows('edit diklat')) {
            return $this->pesan(Response::HTTP_FORBIDDEN, 'Anda tidak memiliki hak akses untuk melakukan proses ini.');
        }
        $validator = Validator::make($request->all(), [
            'user_id' => 'required|array|min:1',
            'user_id.*' => 'integer',
            'tanggal' => 'required|date_format:d-m-Y',
            'hadir' => 'required|boolean',
            'catatan' => 'required|string|max:500',
        ], [
            'user_id.*' => 'Pilih minimal satu peserta.',
            'tanggal.*' => 'Tanggal presensi wajib diisi dengan format dd-mm-yyyy.',
            'hadir.*' => 'Status kehadiran wajib diisi.',
            'catatan.*' => 'Alasan koreksi wajib diisi.',
        ]);
        if ($validator->fails()) {
            return $this->pesan(Response::HTTP_BAD_REQUEST, implode(' ', $validator->errors()->all()));
        }

        $diklat = Diklat::where('kategori_diklat_id', 1)->find($diklatId);
        if (!$diklat) {
            return $this->pesan(Response::HTTP_NOT_FOUND, 'Diklat internal tidak ditemukan.');
        }
        $tanggal = Carbon::createFromFormat('d-m-Y', $request->tanggal)->format('Y-m-d');
        if (!in_array($tanggal, $layanan->hari($diklat), true)) {
            return $this->pesan(Response::HTTP_BAD_REQUEST, 'Tanggal tersebut di luar pelaksanaan diklat.');
        }

        $userIds = array_unique(array_map('intval', $request->user_id));
        $peserta = PesertaDiklat::where('diklat_id', $diklat->id)->whereIn('peserta', $userIds)->get();
        if ($peserta->pluck('peserta')->unique()->count() !== count($userIds)) {
            return $this->pesan(Response::HTTP_BAD_REQUEST, 'Terdapat karyawan yang bukan peserta diklat ini.');
        }
        if (!$request->boolean('hadir') && $peserta->whereNotNull('jam_diakui')->isNotEmpty()) {
            return $this->pesan(Response::HTTP_BAD_REQUEST, 'Peserta yang sertifikatnya sudah terbit tidak dapat diubah menjadi tidak hadir.');
        }

        foreach ($userIds as $userId) {
            PresensiDiklat::updateOrCreate(
                ['diklat_id' => $diklat->id, 'user_id' => $userId, 'tanggal' => $tanggal],
                ['hadir' => $request->boolean('hadir'), 'metode' => 'manual', 'catatan' => $request->catatan, 'diubah_oleh' => Auth::id()]
            );
        }

        return $this->pesan(Response::HTTP_OK, 'Presensi ' . count($userIds) . ' peserta berhasil diperbarui.');
    }

    private function pesan(int $status, string $pesan)
    {
        return response()->json(new WithoutDataResource($status, $pesan), $status);
    }
}
