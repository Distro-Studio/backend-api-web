<?php

namespace App\Http\Controllers\Dashboard;

use Carbon\Carbon;
use App\Models\User;
use App\Models\Pengumuman;
use App\Jobs\KirimPengumumanJob;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Gate;
use App\Http\Requests\StorePengumumanRequest;
use App\Http\Requests\UpdatePengumumanRequest;
use App\Http\Resources\Publik\WithoutData\WithoutDataResource;

class PengumumanController extends Controller
{
    public function index()
    {
        if (!Gate::allows('view pengumuman')) {
            return response()->json(new WithoutDataResource(Response::HTTP_FORBIDDEN, 'Anda tidak memiliki hak akses untuk melakukan proses ini.'), Response::HTTP_FORBIDDEN);
        }

        // Ambil semua pengumuman dari database
        $pengumuman = Pengumuman::withCount('pembaca')->orderBy('created_at', 'desc')->get();
        if ($pengumuman->isEmpty()) {
            return response()->json(new WithoutDataResource(Response::HTTP_NOT_FOUND, 'Tidak ada data pengumuman yang tersedia.'), Response::HTTP_NOT_FOUND);
        }

        $formattedData = $pengumuman->map(function ($pengumuman) {
            return [
                'id' => $pengumuman->id,
                'judul' => $pengumuman->judul,
                'konten' => $pengumuman->konten,
                'tipe' => $pengumuman->tipe,
                'is_read' => $pengumuman->is_read,
                'jumlah_dibaca' => $pengumuman->pembaca_count,
                'push_dikirim_pada' => $pengumuman->push_dikirim_pada,
                'tgl_mulai' => $pengumuman->tgl_mulai,
                'tgl_berakhir' => $pengumuman->tgl_berakhir,
                'created_at' => $pengumuman->created_at,
                'updated_at' => $pengumuman->updated_at,
            ];
        });

        return response()->json([
            'status' => Response::HTTP_OK,
            'message' => 'Data pengumuman berhasil didapatkan.',
            'data' => $formattedData,
        ], Response::HTTP_OK);
    }

    public function store(StorePengumumanRequest $request)
    {
        if (!Gate::allows('create pengumuman')) {
            return response()->json(new WithoutDataResource(Response::HTTP_FORBIDDEN, 'Anda tidak memiliki hak akses untuk melakukan proses ini.'), Response::HTTP_FORBIDDEN);
        }

        DB::beginTransaction();
        try {
            $tanggalMulai = Carbon::parse($request->tgl_mulai)->format('Y-m-d');
            $tanggalBerakhir = Carbon::parse($request->tgl_berakhir)->format('Y-m-d');
            $userIds = $this->penerima($request);

            $users = User::whereIn('id', $userIds)->get();
            $foundUserIds = $users->pluck('id')->toArray();
            $invalidUserIds = array_diff($userIds, $foundUserIds);

            if (!empty($invalidUserIds)) {
                DB::rollBack();
                Log::error('User ID ' . implode(', ', $invalidUserIds) . ' tidak ditemukan atau tidak valid.');
                return response()->json([
                    'status' => Response::HTTP_BAD_REQUEST,
                    'message' => 'Tidak dapat melanjutkan proses. Terdapat karyawan yang tidak valid.',
                ], Response::HTTP_BAD_REQUEST);
            }

            $pengumuman = Pengumuman::create([
                'user_id' => $userIds,
                'tipe' => $request->input('tipe', 'tertutup'),
                'judul' => $request->judul,
                'konten' => $request->konten,
                'tgl_mulai' => $tanggalMulai,
                'tgl_berakhir' => $tanggalBerakhir,
                'is_read' => 0,
                'created_at' => Carbon::now('Asia/Jakarta'),
            ]);

            DB::commit();

            // Yang mulai tayang nanti dikirim oleh app:kirim-pengumuman pada tanggalnya
            $this->kirim($pengumuman->id);

            return response()->json([
                'status' => Response::HTTP_CREATED,
                'message' => "Pengumuman '{$request->judul}' berhasil dibuat.",
            ], Response::HTTP_CREATED);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('| Pengumuman | - Error pada fungsi store: ' . $e->getMessage());
            return response()->json(new WithoutDataResource(Response::HTTP_INTERNAL_SERVER_ERROR, 'Terjadi kesalahan pada sistem. Silakan coba lagi nanti atau hubungi SIM RS.'), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function show($id)
    {
        if (!Gate::allows('view pengumuman')) {
            return response()->json(new WithoutDataResource(Response::HTTP_FORBIDDEN, 'Anda tidak memiliki hak akses untuk melihat pengumuman ini.'), Response::HTTP_FORBIDDEN);
        }

        $pengumuman = Pengumuman::find($id);

        if (!$pengumuman) {
            return response()->json(new WithoutDataResource(Response::HTTP_NOT_FOUND, 'Pengumuman tidak ditemukan.'), Response::HTTP_NOT_FOUND);
        }

        $baseUrl = config('storage_server.public_url');
        $users = User::whereIn('id', $pengumuman->user_id)->get()->map(function ($user) use ($baseUrl) {
            return [
                'id' => $user->id,
                'nama' => $user->nama,
                'username' => $user->username,
                'email_verified_at' => $user->email_verified_at,
                'data_karyawan_id' => $user->data_karyawan_id,
                'foto_profil' => $user->foto_profiles ? [
                    'id' => $user->foto_profiles->id,
                    'user_id' => $user->foto_profiles->user_id,
                    'file_id' => $user->foto_profiles->file_id,
                    'nama' => $user->foto_profiles->nama,
                    'nama_file' => $user->foto_profiles->nama_file,
                    'path' => $baseUrl . $user->foto_profiles->path,
                    'ext' => $user->foto_profiles->ext,
                    'size' => $user->foto_profiles->size,
                ] : null,
                'data_completion_step' => $user->data_completion_step,
                'status_aktif' => $user->status_aktif,
                'created_at' => $user->created_at,
                'updated_at' => $user->updated_at,
            ];
        });

        $formattedData = [
            'id' => $pengumuman->id,
            'user' => $users,
            'judul' => $pengumuman->judul,
            'konten' => $pengumuman->konten,
            'tipe' => $pengumuman->tipe,
            'is_read' => $pengumuman->is_read,
            'dibaca_oleh' => $pengumuman->pembaca()->pluck('users.id'),
            'push_dikirim_pada' => $pengumuman->push_dikirim_pada,
            'tgl_mulai' => $pengumuman->tgl_mulai,
            'tgl_berakhir' => $pengumuman->tgl_berakhir,
            'created_at' => $pengumuman->created_at,
            'updated_at' => $pengumuman->updated_at,
        ];

        return response()->json([
            'status' => Response::HTTP_OK,
            'message' => "Detail pengumuman '{$pengumuman->judul}' berhasil ditampilkan.",
            'data' => $formattedData,
        ], Response::HTTP_OK);
    }

    public function update(UpdatePengumumanRequest $request, $id)
    {
        if (!Gate::allows('edit pengumuman')) {
            return response()->json(new WithoutDataResource(Response::HTTP_FORBIDDEN, 'Anda tidak memiliki hak akses untuk melakukan proses ini.'), Response::HTTP_FORBIDDEN);
        }

        $pengumuman = Pengumuman::find($id);

        if (!$pengumuman) {
            return response()->json(new WithoutDataResource(Response::HTTP_NOT_FOUND, 'Pengumuman tidak ditemukan.'), Response::HTTP_NOT_FOUND);
        }

        $validatedData = $request->validated();
        $userIds = $this->penerima($request);

        // Cek apakah user_id yang diberikan valid
        $users = User::whereIn('id', $userIds)->get();
        $foundUserIds = $users->pluck('id')->toArray();
        $invalidUserIds = array_diff($userIds, $foundUserIds);

        if (!empty($invalidUserIds)) {
            Log::error('User ID ' . implode(', ', $invalidUserIds) . ' tidak ditemukan atau tidak valid saat update.');
            return response()->json([
                'status' => Response::HTTP_BAD_REQUEST,
                'message' => 'Tidak dapat melanjutkan proses. Terdapat karyawan yang tidak valid.',
            ], Response::HTTP_BAD_REQUEST);
        }

        $pengumuman->update([
            'user_id' => $userIds,
            'tipe' => $request->input('tipe', $pengumuman->tipe),
            'judul' => $validatedData['judul'],
            'konten' => $validatedData['konten'],
            'tgl_mulai' => Carbon::parse($validatedData['tgl_mulai'])->format('Y-m-d'),
            'tgl_berakhir' => Carbon::parse($validatedData['tgl_berakhir'])->format('Y-m-d'),
        ]);

        $this->kirim($pengumuman->id);

        return response()->json([
            'status' => Response::HTTP_OK,
            'message' => "Pengumuman '{$pengumuman->judul}' berhasil diperbarui."
        ], Response::HTTP_OK);
    }

    /** Gagal mengantre tidak membatalkan pengumuman yang sudah tersimpan; scheduler akan mencobanya lagi. */
    private function kirim(int $id): void
    {
        rescue(function () use ($id) {
            KirimPengumumanJob::dispatch($id);
        });
    }

    /** Pencarian penerima di mobile memakai JSON angka, jadi ID harus disimpan sebagai angka. */
    private function penerima($request): array
    {
        return $request->input('tipe') === 'terbuka' ? [] : array_values(array_unique(array_map('intval', (array) $request->input('user_id', []))));
    }

    public function destroy(Pengumuman $pengumuman)
    {
        if (!Gate::allows('delete pengumuman', $pengumuman)) {
            return response()->json(new WithoutDataResource(Response::HTTP_FORBIDDEN, 'Anda tidak memiliki hak akses untuk melakukan proses ini.'), Response::HTTP_FORBIDDEN);
        }

        $pengumuman->delete();

        $successMessage = "Data pengumuman '{$pengumuman->judul}' berhasil dihapus.";
        return response()->json(new WithoutDataResource(Response::HTTP_OK, $successMessage), Response::HTTP_OK);
    }
}
