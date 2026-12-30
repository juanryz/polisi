# Polisi

Instalasi mandiri untuk mengelola aduan, tiket, dan tindak lanjut petugas. Jangan hubungkan ke akun, token, basis data, atau server Senlert. Repo ini tidak membawa berkas `.env`, contoh `.env`, atau alur kerja GitHub Actions untuk produksi lama.

## Jalankan versi lokal tanpa API eksternal

Butuh PHP 8.4, Composer, ekstensi PDO SQLite, dan SQLite. Gunakan basis data baru.

```sh
composer install
mkdir -p database
touch database/database.sqlite
export APP_NAME=Polisi APP_ENV=local APP_DEBUG=false APP_URL=http://127.0.0.1:8000
export APP_KEY="$(php artisan key:generate --show)"
export DB_CONNECTION=sqlite DB_DATABASE="$PWD/database/database.sqlite"
export EWS_SUMBER_DRIVER=fake EWS_PENARIKAN_LANGSUNG=false
export EWS_BERITA_RSS=false EWS_RSS_SITUS=false
php artisan migrate --seed
php artisan serve --host=127.0.0.1 --port=8000
```

Perintah di atas hanya untuk pengembangan lokal. Pertahankan `APP_KEY` yang sama pada restart sebuah instalasi; kunci yang baru akan membuat data terenkripsi lama tidak terbaca. Untuk instalasi nyata, simpan variabel di pengelola rahasia server. Gunakan server, domain, basis data, penyimpanan, kunci aplikasi, dan pengirim OTP milik tim sendiri. Jangan gunakan seeder akun lokal di produksi.

## Ukur ketepatan sentimen

```sh
php artisan ews:uji-sentimen
```

Perintah ini membandingkan penilaian kamus kata dengan contoh berlabel di `database/data/contoh_sentimen.php`, lalu menampilkan berapa yang benar dan mana yang salah. Autonomus tidak dipanggil, jadi tidak butuh kunci API dan tidak ada biaya. Tidak ada data yang disimpan. Contohnya karangan dan jumlahnya sedikit: pakai angkanya untuk membandingkan sebelum dan sesudah kamus diubah, bukan sebagai ketepatan pada postingan asli.

Tes otomatisnya dijalankan dengan `vendor/bin/phpunit` dan memakai basis data sementara di memori.

## Aktifkan Apify dari akun tim sendiri

Pengambilan Apify tidak aktif pada konfigurasi awal. Jika dibutuhkan:

1. Buat akun atau organisasi Apify milik tim. Pilih Actor yang boleh dipakai, tentukan batas biaya, lalu buat [API token dengan izin terbatas](https://docs.apify.com/account/api-tokens).
2. Pasang `APIFY_TOKEN` di pengelola rahasia server. Jangan taruh token di JavaScript, APK, GitHub, dokumen, atau berkas yang akan dikirim ke pihak lain.
3. Setel `EWS_SUMBER_DRIVER=apify` dan isi variabel `APIFY_ACTOR_*` bila memakai Actor pilihan tim. ID bawaan dalam kode adalah rujukan katalog publik, bukan token. Atur `APIFY_BUDGET_DAILY_USD` atau konfigurasi anggaran tim, `APIFY_BUDGET_RUN_CAP_USD` dan `APIFY_BUDGET_MAX_ITEMS` sebelum mulai.
4. Bila perlu pengambilan terjadwal, jalankan scheduler Laravel di server sendiri. Pemicu dari GitHub tidak disetel dan workflow lama tidak dipakai. Jika memilih pemicu dari luar, buat sendiri kredensial dan job untuk instalasi Polisi, jangan arahkan ke repo Senlert.
5. Jika memakai klasifikasi AI, email, webhook, atau Web Push, buat juga konfigurasi dan kredensial terpisah. Nama variabel historis seperti `POLISI_AI_ENCRYPTION_KEY` hanya nama konfigurasi; nilainya wajib baru dan tidak dibagikan.

Android release tetap memerlukan `-PapiRelease=https://<domain-polisi-sendiri>/api/`. Jangan arahkan ke API Senlert atau distribusikan sebagai pengganti APK Senlert gunakan identitas aplikasi Polisi dan kunci penandatanganan sendiri.

## Docker

Untuk Docker, jalankan dari root dengan project Compose `polisi` dan berkas `infra/.env.production` buatan sendiri yang tidak dilacak Git. Isi `POLISI_DOMAIN` dan `POLISI_ACME_EMAIL` untuk Caddy, lalu atur port `POLISI_HTTP_PORT` dan `POLISI_HTTPS_PORT` agar tidak bertabrakan. Jangan gunakan volume atau arsip cadangan Senlert.

Paket ini hanya berisi kode dan aset yang diperlukan. Tidak ada riwayat Git, konfigurasi lama, dokumen internal, data kontak, model internal, tangkapan layar panduan lama, atau basis data yang sudah terisi. Impor kontak dan akun resmi memakai daftar kosong; tim penerima dapat mengisinya secara sah pada instalasi sendiri. Dukungan DeepSeek bersifat opsional dan tidak menyertakan kunci API atau konfigurasi akun lama.
