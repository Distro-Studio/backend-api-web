<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lemburs', function (Blueprint $table) {
            $table->string('tipe_lembur', 20)->default('terjadwal'); // terjadwal | luar_jadwal
            $table->time('jam_mulai')->nullable();
            $table->time('jam_selesai')->nullable(); // lebih kecil dari jam_mulai = selesai keesokan harinya
            $table->foreignId('presensi_id')->nullable()->constrained('presensis')->nullOnDelete();
            $table->foreignId('penggajian_id')->nullable()->constrained('penggajians')->nullOnDelete(); // terisi = sudah dibayar
        });
    }

    public function down(): void
    {
        Schema::table('lemburs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('presensi_id');
            $table->dropConstrainedForeignId('penggajian_id');
            $table->dropColumn(['tipe_lembur', 'jam_mulai', 'jam_selesai']);
        });
    }
};
