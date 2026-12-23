<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pengumumans', function (Blueprint $table) {
            $table->string('tipe', 10)->default('tertutup'); // terbuka = semua karyawan aktif | tertutup = karyawan terpilih
            $table->timestamp('push_dikirim_pada')->nullable();
        });
        // Pengumuman lama tidak boleh ikut dikirim sebagai notifikasi baru
        DB::table('pengumumans')->update(['push_dikirim_pada' => now()]);

        Schema::create('pengumuman_dibacas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pengumuman_id')->constrained('pengumumans')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['pengumuman_id', 'user_id']);
        });

        if (DB::table('kategori_notifikasis')->exists() && DB::table('kategori_notifikasis')->where('label', 'Pengumuman')->doesntExist()) {
            DB::table('kategori_notifikasis')->insert(['label' => 'Pengumuman', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('pengumuman_dibacas');
        Schema::table('pengumumans', fn (Blueprint $table) => $table->dropColumn(['tipe', 'push_dikirim_pada']));
    }
};
