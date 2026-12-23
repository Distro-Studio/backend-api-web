<?php

namespace App\Console\Commands;

use App\Jobs\KirimPengumumanJob;
use App\Models\Pengumuman;
use Illuminate\Console\Command;

class KirimPengumuman extends Command
{
    protected $signature = 'app:kirim-pengumuman';

    protected $description = 'Kirim notifikasi pengumuman yang tanggal mulainya sudah tiba.';

    public function handle()
    {
        $ids = Pengumuman::siapDikirim()->pluck('id');
        $ids->each(fn ($id) => KirimPengumumanJob::dispatch($id));
        $this->info("{$ids->count()} pengumuman masuk antrean.");
    }
}
