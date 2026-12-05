# Deploy Laravel ke Vercel dengan `vercel-php`

KosThrift adalah aplikasi Laravel 12 + Inertia/React yang berjalan melalui
`api/index.php`. `vercel.json` memilih runtime PHP dan mengirim aset Vite di
`public/build` serta file statis lain ke static builder. Request selain file
statis diteruskan ke `public/index.php`.

Runtime yang dipakai adalah `vercel-php@0.9.0` (PHP 8.5; memenuhi constraint
`^8.2` di `composer.json`). Runtime ini adalah community runtime dan sudah
diarsipkan, bukan runtime resmi atau runtime yang didukung Vercel. Vercel
merekomendasikan container untuk deployment PHP baru; periksa kompatibilitas
runtime ini saat deploy.

Vercel menjalankan `npm run build` melalui static-build builder; script
menghasilkan manifest di `public/build/manifest.json` dan menyalin hanya file
statis ke output `vercel-static` (tanpa front controller PHP). Hook Composer
`vercel` juga membangun manifest di bundle function agar Laravel dapat
merender `@vite`. `api/index.php`
mengarahkan storage Laravel, cache framework, dan compiled views ke `sys_get_temp_dir()`
(di Vercel: `/tmp`). `APP_STORAGE` bukan env Laravel; path storage yang dipakai
framework adalah `LARAVEL_STORAGE_PATH`.

## Environment variables Vercel

Masukkan di **Project Settings > Environment Variables** untuk Production (dan
Preview bila deployment preview juga perlu mengakses database):

```dotenv
APP_ENV=production
APP_KEY=<key stabil hasil php artisan key:generate --show>
APP_DEBUG=false
APP_URL=https://<domain-production>
LOG_CHANNEL=stderr

DB_CONNECTION=mysql
DB_HOST=<hostname dari TiDB Cloud, tanpa skema dan port>
DB_PORT=4000
DB_DATABASE=kostthrift-prod
DB_USERNAME=<username persis dari TiDB Cloud>
DB_PASSWORD=<password TiDB Cloud>
MYSQL_ATTR_SSL_CA=isrgrootx1.pem

SESSION_DRIVER=database
SESSION_SECURE_COOKIE=true
CACHE_STORE=array
QUEUE_CONNECTION=sync
```

Jangan isi placeholder secara literal. `APP_KEY` harus dibuat sekali dan
dipertahankan stabil (jika production sudah berjalan, gunakan key yang sudah
ada). TiDB Starter/Essential dapat menambahkan prefix cluster ke username;
salin host dan username dari dialog **Connect**. Jangan set `DB_URL` bila
menggunakan variabel koneksi terpisah.

`MYSQL_ATTR_SSL_CA` menggunakan path relatif ke root proyek; konfigurasi
database mengubahnya menjadi path absolut dengan `base_path()`. Ini mendukung
root proyek Windows maupun Linux. `isrgrootx1.pem` sudah ada dan dilacak Git;
jangan masukkan kredensial database atau file `.env` ke repository.

`SESSION_DRIVER=database` memakai tabel `sessions` yang dibuat migration awal.
Jalankan migration terhadap TiDB sebelum menerima trafik. Cache `array` dan
queue `sync` menghindari ketergantungan pada filesystem dan worker yang tidak
persisten. Job yang harus berjalan di background memerlukan worker/queue
eksternal.

Filesystem `/tmp` bersifat sementara dan per-instance. `FILESYSTEM_DISK=local`
tidak cocok untuk unggahan production yang harus bertahan; gunakan object
storage eksternal. Sebelum memakai disk S3, tambahkan
`league/flysystem-aws-s3-v3` dan isi variabel `AWS_*` yang sesuai.

## Build settings dan deploy

1. Di **Build & Development Settings**, pilih preset **Other** (ditetapkan oleh
   `framework: null`), kosongkan override Output Directory seperti `dist`, dan
   gunakan root directory repository. Jangan set build command khusus dashboard;
   static-build builder menjalankan script `build` di `package.json`.
2. Pastikan PHP runtime `vercel-php@0.9.0` terdeteksi di deployment logs. Jika
   build runtime gagal, catat bahwa runtime komunitas ini sudah diarsipkan.
3. Setelah push ke `main`, tambahkan environment variables, lalu deploy ulang.
4. Jalankan `php artisan migrate --force` satu kali terhadap TiDB dari
   environment yang memiliki kredensial production; jangan jalankan migration
   pada setiap cold start.
5. Uji `/up`, halaman Inertia, file `/build/...`, login/session, serta baca/tulis
   TiDB. Periksa build dan function logs Vercel jika gagal.
