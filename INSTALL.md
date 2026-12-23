# Instalasi SIKA

SIKA terdiri dari lima aplikasi. Panduan ini mencakup dua backend (repo ini dan `backend-api-mobile`) serta dua frontend (`rski-personalia` untuk admin dan `rski-karyawan` untuk karyawan). Storage punya repo sendiri dan belum dibahas di sini.

## Kebutuhan

- PHP 8.2 atau 8.3 dengan ekstensi `gd`, `zip`, `mbstring`, `pdo_mysql`, `fileinfo`, `openssl`. Versi yang lebih baru belum didukung penuh oleh paket yang dipakai.
- Composer 2 dan MySQL 8
- Node.js 18 atau lebih baru untuk kedua frontend
- Server storage SIKA yang sudah berjalan

Periksa komputer sebelum mulai:

```
composer check-platform-reqs
php -m
```

Pesan `Class "ZipArchive" not found` berarti ekstensi `zip` belum aktif di `php.ini`.

## 1. Backend web

Migrasi database hanya ada di repo ini. Pasang lebih dulu daripada backend mobile.

```
composer install
cp .env.example .env
php artisan key:generate
```

Isi koneksi database dan bagian `SIKA` di `.env`, lalu pilih salah satu:

- **Database kosong:** `php artisan migrate --seed`
- **Salinan database yang sudah ada:** impor file SQL, lalu `php artisan migrate`

Jangan menjalankan `migrate:fresh` atau `--seed` pada database yang sudah berisi data.

```
php artisan serve --port=8000
```

## 2. Backend mobile

```
composer install
cp .env.example .env
php artisan key:generate
php artisan serve --port=8001
```

Gunakan database yang sama dengan backend web. Jangan menjalankan migrasi dari repo ini.

## 3. Queue dan scheduler (backend web)

Penggajian, sertifikat, dan push pengumuman berjalan lebih baik di belakang layar. Di server, isi `QUEUE_CONNECTION=database` lalu jalankan terus-menerus lewat Supervisor atau Windows Service:

```
php artisan queue:work --tries=3 --timeout=1800
```

Nilai `--timeout` harus lebih kecil dari `DB_QUEUE_RETRY_AFTER` (bawaan 3600 detik). Bila tidak, job yang masih berjalan bisa diambil ulang oleh worker lain.

Scheduler dijalankan tiap menit lewat cron atau Task Scheduler:

```
php artisan schedule:run
```

## 4. Frontend admin dan karyawan

Jalankan di masing-masing folder `rski-personalia` dan `rski-karyawan`:

```
npm ci
cp .env.example .env
npm start
```

Isi `.env` lebih dulu. `REACT_APP_API_BASE_URL` pada `rski-personalia` menunjuk backend web, sedangkan pada `rski-karyawan` menunjuk backend mobile. Bila `.env` sudah ada, periksa alamatnya sebelum `npm start` supaya komputer lokal tidak memakai server produksi.

Untuk server, jalankan `npm run build` lalu salin isi folder `build`. Nilai `.env` ditanam saat build, jadi setiap perubahan `.env` perlu build ulang.

Pengaturan web server untuk kedua frontend:

- Alamat yang bukan file harus mengembalikan `index.html`, **kecuali** `/static/*`. File JS yang tidak ada harus menghasilkan 404.
- `index.html`, `sw.js`, dan `offline.html` dikirim dengan `Cache-Control: no-cache`. Tanpa ini HP bisa memakai `index.html` lama setelah rilis dan menampilkan layar putih.
- Gunakan HTTPS. Kamera, lokasi, dan push notification tidak berjalan di HTTP selain `localhost`.

Push notification di HP membutuhkan nilai `REACT_APP_FIREBASE_*` dari project Firebase yang sama dengan backend. Di iPhone, SIKA harus ditambahkan ke Layar Utama dulu (iOS 16.4 atau lebih baru).

## Memperbarui server

1. Backup database.
2. Pasang kode baru dan jalankan `php artisan migrate` di backend web. Lakukan di luar jam sibuk.
3. Perbarui backend mobile **setelah** migrasi selesai, karena kodenya membaca kolom baru.
4. Jalankan `php artisan config:clear` di kedua backend dan `php artisan queue:restart` di backend web.
5. Pasang kedua frontend **setelah** kedua backend, karena layarnya memanggil endpoint baru.

## Masalah umum

| Gejala | Yang diperiksa |
|---|---|
| Browser menolak karena CORS | `CORS_ALLOWED_ORIGINS` di backend mobile. Header CORS juga tidak boleh ditambahkan lagi oleh Nginx/Apache. |
| Foto atau dokumen tidak tampil | `STORAGE_API_URL` dan `STORAGE_PUBLIC_URL` harus menunjuk server yang sama. |
| Layar putih di HP | `storage/logs/client*.log` di backend mobile berisi pesan error, browser, dan halamannya. |
| Push tidak masuk | `REACT_APP_FIREBASE_*` terisi saat build frontend karyawan, queue worker berjalan, `FIREBASE_CREDENTIALS_FILE` terbaca, dan ada data di tabel `user_device_tokens`. |
| Perubahan `.env` tidak terbaca | `php artisan config:clear` |
