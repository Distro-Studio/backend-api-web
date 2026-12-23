<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Verifikasi tahap 3 menyimpan status 6 dan 7, yang belum ada di seeder lama
        if (DB::table('status_diklats')->exists()) {
            foreach ([6 => 'Verifikasi 3 Disetujui', 7 => 'Verifikasi 3 Ditolak'] as $id => $label) {
                DB::table('status_diklats')->insertOrIgnore(['id' => $id, 'label' => $label, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        DB::table('modul_verifikasis')->where('label', 'Diklat Eksternal')->where('max_order', '<', 3)->update(['max_order' => 3]);
        // Tahap 4 adalah publikasi sertifikat; tanpa ini hanya Super Admin yang bisa melakukannya
        DB::table('modul_verifikasis')->where('label', 'Diklat Internal')->where('max_order', '<', 4)->update(['max_order' => 4]);

        Schema::table('diklats', function (Blueprint $table) {
            $table->string('kunci_presensi', 64)->nullable(); // rahasia pembuat kode QR presensi
        });

        // Jam yang benar-benar sudah ditambahkan ke data_karyawans.masa_diklat (detik). Null = belum diakui.
        Schema::table('peserta_diklats', function (Blueprint $table) {
            $table->unsignedInteger('jam_diakui')->nullable();
            $table->timestamp('diakui_pada')->nullable();
        });

        Schema::create('presensi_diklats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('diklat_id')->constrained('diklats')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users');
            $table->date('tanggal');
            $table->boolean('hadir')->default(true);
            $table->dateTime('jam_masuk')->nullable();
            $table->dateTime('jam_keluar')->nullable();
            $table->string('metode', 10); // qr | manual
            $table->string('lat')->nullable();
            $table->string('long')->nullable();
            $table->foreignId('diubah_oleh')->nullable()->constrained('users');
            $table->text('catatan')->nullable();
            $table->timestamps();
            $table->unique(['diklat_id', 'user_id', 'tanggal']);
        });

        // Diklat lama yang jamnya sudah diberikan oleh kode sebelumnya
        DB::table('diklats')
            ->where(fn ($q) => $q->where('kategori_diklat_id', 1)->where('certificate_published', 1))
            ->orWhere(fn ($q) => $q->where('kategori_diklat_id', 2)->whereIn('status_diklat_id', [4, 6]))
            ->orderBy('id')
            ->each(fn ($d) => DB::table('peserta_diklats')->where('diklat_id', $d->id)->update([
                'jam_diakui' => max(0, (int) $d->durasi),
                'diakui_pada' => $d->updated_at,
            ]));
    }

    public function down(): void
    {
        Schema::dropIfExists('presensi_diklats');
        Schema::table('peserta_diklats', fn (Blueprint $table) => $table->dropColumn(['jam_diakui', 'diakui_pada']));
        Schema::table('diklats', fn (Blueprint $table) => $table->dropColumn('kunci_presensi'));
        // Status 6/7 dan max_order dibiarkan: bisa jadi sudah dipakai data diklat
    }
};
