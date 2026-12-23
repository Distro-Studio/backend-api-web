<?php

namespace App\Jobs;

use App\Helpers\FirebaseFCMHelper;
use App\Models\KategoriNotifikasi;
use App\Models\Notifikasi;
use App\Models\Pengumuman;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

class KirimPengumumanJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3;
    public $timeout = 1800;

    public function __construct(private int $pengumumanId)
    {
    }

    public function handle(): void
    {
        // Notifikasi dibuat tepat satu kali, walau job dan scheduler berjalan bersamaan
        $hasil = DB::transaction(function () {
            $pengumuman = Pengumuman::siapDikirim()->lockForUpdate()->find($this->pengumumanId);
            if (!$pengumuman) {
                return null;
            }

            $penerima = $this->penerima($pengumuman);
            $kategori = KategoriNotifikasi::firstOrCreate(['label' => 'Pengumuman'])->id;
            foreach ($penerima->chunk(500) as $bagian) {
                Notifikasi::insert($bagian->map(fn ($id) => [
                    'kategori_notifikasi_id' => $kategori,
                    'user_id' => $id,
                    'message' => "Pengumuman: {$pengumuman->judul}",
                    'notification_key' => "pengumuman-{$pengumuman->id}",
                    'is_read' => false,
                    'created_at' => now('Asia/Jakarta'),
                    'updated_at' => now('Asia/Jakarta'),
                ])->all());
            }
            $pengumuman->update(['push_dikirim_pada' => now()]);

            return [$pengumuman, $penerima];
        });

        if ($hasil) {
            [$pengumuman, $penerima] = $hasil;
            foreach ($penerima->chunk(500) as $bagian) {
                FirebaseFCMHelper::kirimKeUser($bagian, $pengumuman->judul, trim(html_entity_decode(strip_tags($pengumuman->konten))), [
                    'tipe' => 'pengumuman',
                    'pengumuman_id' => $pengumuman->id,
                ], config('app.mobile_url'));
            }
        }
    }

    private function penerima(Pengumuman $pengumuman)
    {
        return User::where('status_aktif', 2)->where('id', '!=', 1)
            ->when($pengumuman->tipe !== 'terbuka', fn ($q) => $q->whereIn('id', $pengumuman->user_id ?? []))
            ->pluck('id');
    }
}
