<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Kolom ini sudah dipakai kode dan kemungkinan sudah ditambahkan manual di produksi
        if (! Schema::hasColumn('tipe_cutis', 'is_alltime')) {
            Schema::table('tipe_cutis', function (Blueprint $table) {
                $table->boolean('is_alltime')->default(0); // 1 = kuota berlaku sepanjang masa kerja, bukan per tahun
            });
        }

        Schema::table('hak_cutis', function (Blueprint $table) {
            $table->timestamp('direkonsiliasi_pada')->nullable();
        });
    }

    public function down(): void
    {
        // is_alltime sengaja tidak dihapus karena bisa jadi sudah ada sebelum migrasi ini
        Schema::table('hak_cutis', function (Blueprint $table) {
            $table->dropColumn('direkonsiliasi_pada');
        });
    }
};
