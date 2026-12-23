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

## Memperbarui server production (tanpa Docker, PM2)

`git pull` lalu restart PM2 cukup untuk rilis yang hanya mengubah kode PHP. Bila rilis membawa migrasi atau perubahan frontend, langkah di bawah ini wajib. **Rilis MoM April 2026 termasuk keduanya.**

1. Backup database.
2. Backend web, di luar jam sibuk:

   ```
   git pull
   php artisan migrate:status
   ```

   Lihat baris `Pending`. Bila yang tertunda hanya file `2026_12_23_*`, jalankan `php artisan migrate --force`. Bila ada file lama yang ikut `Pending` padahal tabelnya sudah ada, perintah itu akan gagal. Jalankan migrasi barunya saja:

   ```
   for f in database/migrations/2026_12_23_*.php; do php artisan migrate --force --path="$f"; done
   ```

3. Masih di backend web: `php artisan config:clear` dan `php artisan queue:restart`.
4. Backend mobile, **setelah** migrasi selesai karena kodenya membaca kolom baru: `git pull` dan `php artisan config:clear`.
5. Kedua frontend, **setelah** kedua backend karena layarnya memanggil endpoint baru: `git pull`, `npm ci`, `npm run build`.
6. Restart semua proses: `pm2 restart all`.

Server perlu punya proses PM2 untuk queue worker. Bila belum ada:

```
pm2 start "php artisan queue:work --tries=3 --timeout=1800" --name sika-queue
pm2 save
```

File Docker di keempat repo tidak dibaca oleh PHP, npm, maupun PM2, jadi aman ikut ter-pull.

## Staging dengan Docker

Keempat repo punya `docker-compose.yml` sendiri. Database, Mailpit, dan queue worker ada di `backend-api-web`, jadi repo itu **selalu di-deploy lebih dulu**. Repo lain gagal dengan pesan `network sika-staging ... could not be found` bila urutannya terbalik.

| Yang memanggil | Alamat |
|---|---|
| Frontend admin | API `https://backendhrisweb.exium.web.id` |
| Frontend karyawan | API `https://backendhrismobile.exium.web.id` |
| Kedua backend | Storage `https://storagehris.exium.web.id` |

Alamat ini sudah menjadi nilai bawaan di `docker-compose.yml`. Frontend tidak menyimpan alamat storage sendiri: link foto dan dokumen dikirim oleh backend dan sudah berisi alamat di atas.

| Aplikasi | Port di server |
|---|---|
| Frontend admin (`rski-personalia`) | 3100 |
| Frontend karyawan (`rski-karyawan`) | 3101 |
| Backend web | 3102 |
| Backend mobile | 3103 |

Port ditulis langsung di `docker-compose.yml` masing-masing repo dan melayani HTTP. Kamera dan lokasi hanya berjalan lewat domain HTTPS.

### Lewat Dokploy

1. **Domain.** Siapkan satu domain untuk masing-masing frontend. HTTPS wajib, karena kamera dan lokasi tidak berjalan di HTTP. Bila domain lewat Cloudflare, mode SSL/TLS harus *Full*; mode *Flexible* menyebabkan redirect berulang.
2. **Akses GitHub.** Repo tersebar di dua organisasi (`Distro-Studio` dan `exium-studio`). Hubungkan GitHub App Dokploy ke keduanya, atau pakai provider Git dengan SSH key.
3. **Buat empat service** bertipe **Compose** (Compose Type: *Docker Compose*, bukan *Stack*) dalam satu project. Untuk masing-masing pilih repo, branch `feature/perbaikan-mom-april-2026`, dan Compose Path `./docker-compose.yml`.
4. **Environment.** Isi `docker/staging.env.example`, lalu tempel isi yang sama ke tab Environment keempat service. Biarkan pembuatan file `.env` tetap aktif, serta *Isolated Deployment* dan *Randomize Compose* tetap mati, karena keempat service harus saling terhubung.
5. **Domains.** Pasang di masing-masing service, dengan HTTPS aktif:

   | Repo | Host | Service Name | Container Port |
   |---|---|---|---|
   | `backend-api-web` | `backendhrisweb.exium.web.id` | `sika-api-web` | 80 |
   | `backend-api-mobile` | `backendhrismobile.exium.web.id` | `sika-api-mobile` | 80 |
   | `rski-personalia` | domain admin | `sika-admin` | 80 |
   | `rski-karyawan` | domain karyawan | `sika-karyawan` | 80 |

   Container Port tetap **80**, bukan 3100-3103. Port 3100-3103 adalah port di server, sedangkan Dokploy menghubungi container langsung.

   `storagehris.exium.web.id` dipasang di service storage, yang repo-nya terpisah.

6. **Isi database**, sebelum deploy pertama:
   - **Data mirip production (disarankan):** unggah satu dump **terbaru** dari production ke `/etc/dokploy/compose/<nama-app-backend-web>/files/mysql-init/` di server. Buat foldernya bila belum ada. Nama app terlihat di halaman service.
   - **Data contoh:** lewati langkah ini.
7. **Deploy** berurutan: `backend-api-web`, `backend-api-mobile`, `rski-personalia`, `rski-karyawan`. Deploy dianggap gagal bila migrasi gagal; penyebabnya ada di log container `migrasi`.

Jangan menaruh dump di folder repo pada server, karena Dokploy menghapus folder itu setiap deploy. Mengganti domain di Environment baru berlaku setelah kedua frontend di-deploy ulang.

### Tanpa Dokploy

1. Salin `docker/staging.env.example` menjadi `docker/staging.env`. Hapus baris `SIKA_DUMP_DIR`. Bila API belum punya domain, isi `SIKA_URL_API_WEB=http://IP:3102` dan `SIKA_URL_API_MOBILE=http://IP:3103`. Salin file yang sama ke tiga repo lainnya.
2. Bila memakai dump production, taruh di `docker/mysql/init/`. File di sana tidak ikut git.
3. Jalankan di setiap repo dengan urutan yang sama:

   ```
   docker compose --env-file docker/staging.env up -d --build
   ```

Admin terbuka di `http://IP:3100`, karyawan di `http://IP:3101`.

### Login data contoh

Admin `super_admin@admin.rski` / `SAP_super_admin_password`, karyawan `user0@example.com` / `password0`. Password ini tertulis di repo, jadi segera ganti bila staging bisa dibuka dari internet.

File `db_rski_personalia*.sql` di repo tidak bisa dipakai karena strukturnya terlalu lama.

### Sehari-hari

- Versi baru: Deploy ulang di Dokploy, atau `git pull` dan `up -d --build`. Migrasi berjalan sendiri dan data tetap ada.
- Log aplikasi: `tail -n 100 storage/logs/laravel*.log` di terminal container `sika-api-web` atau `sika-api-mobile`. Untuk melihat detail error langsung di respons API, isi `SIKA_APP_DEBUG=true` sementara.
- Email staging dan database hanya bisa dibuka dari server. Dari komputer sendiri: `ssh -L 8025:127.0.0.1:8025 -L 3307:127.0.0.1:3307 user@server`, lalu buka `http://localhost:8025` (Mailpit) atau sambungkan aplikasi database ke port 3307 (database dan user `sika`).
- Ulang dari database baru (**menghapus semua data staging**): hentikan service, hapus volume yang berakhiran `_db`, lalu deploy lagi. Dump baru hanya dibaca lewat cara ini.
- Scheduler sengaja mati. Untuk menguji tugas terjadwal, jalankan perintahnya satu per satu di terminal container `sika-api-web`, misalnya `php artisan app:kirim-pengumuman`.

### Batasan staging

- **Foto dan dokumen** membutuhkan `storagehris.exium.web.id` yang sudah menyala, dengan akun yang sama seperti `SIKA_STORAGE_USERNAME` dan `SIKA_STORAGE_PASSWORD`. Tanpa itu unggahan gagal, termasuk foto presensi.
- Push notification mati, karena kredensial Firebase production sengaja tidak dipakai.

## Masalah umum

| Gejala | Yang diperiksa |
|---|---|
| Browser menolak karena CORS | Header `Access-Control-Allow-Origin` harus muncul tepat satu kali di respons. Backend mobile mengirimnya lewat `public/.htaccess`; isi `CORS_ALLOWED_ORIGINS` hanya bila web server tidak membaca `.htaccess`. |
| Foto atau dokumen tidak tampil | `STORAGE_API_URL` dan `STORAGE_PUBLIC_URL` harus menunjuk server yang sama. |
| Layar putih di HP | `storage/logs/client*.log` di backend mobile berisi pesan error, browser, dan halamannya. |
| Push tidak masuk | `REACT_APP_FIREBASE_*` terisi saat build frontend karyawan, queue worker berjalan, `FIREBASE_CREDENTIALS_FILE` terbaca, dan ada data di tabel `user_device_tokens`. |
| Perubahan `.env` tidak terbaca | `php artisan config:clear` |
