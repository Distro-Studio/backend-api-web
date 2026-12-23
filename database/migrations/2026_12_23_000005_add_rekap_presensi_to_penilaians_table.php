<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('penilaians', fn (Blueprint $table) => $table->text('rekap_presensi')->nullable());
    }

    public function down(): void
    {
        Schema::table('penilaians', fn (Blueprint $table) => $table->dropColumn('rekap_presensi'));
    }
};
