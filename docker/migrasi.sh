#!/bin/sh
# Dijalankan sekali setiap "docker compose up", sebelum aplikasi menyala.
set -e

nilai() { php artisan tinker --execute="echo 'HASIL='.(int) ($1);" | grep -o 'HASIL=[0-9]*' | cut -d= -f2; }

if [ "$(nilai "Schema::hasTable('users')")" = 0 ]; then
  echo "Database kosong, membuat tabel..."
  # Beberapa migrasi lama merujuk tabel yang baru dibuat oleh migrasi berikutnya
  php artisan tinker --execute="DB::statement('SET foreign_key_checks=0'); Artisan::call('migrate', ['--force' => true], new Symfony\Component\Console\Output\ConsoleOutput);"
  # Berhenti di sini bila ada migrasi yang gagal
  php artisan migrate --force

  echo "Mengisi data contoh..."
  php artisan db:seed --force
  # Seeder tidak memberi semua izin (misalnya Hak Cuti) kepada Super Admin
  php artisan tinker --execute="Spatie\Permission\Models\Role::where('name', 'Super Admin')->first()->syncPermissions(Spatie\Permission\Models\Permission::all());"
else
  if [ "$(nilai "Schema::hasTable('hak_cutis') && Schema::hasColumn('data_karyawans', 'spesialisasi_id')")" = 0 ]; then
    echo "GAGAL: isi database terlalu lama untuk kode ini (file .sql di repo termasuk). Pakai dump terbaru dari production."
    exit 1
  fi
  # Hanya migrasi baru, sama seperti langkah production di INSTALL.md
  for file in database/migrations/202[6-9]_*.php; do
    php artisan migrate --force --path="$file"
  done
fi

# Skrip ini berjalan sebagai root, sedangkan Apache memakai www-data
chown -R www-data:www-data storage
