# Polisi

Instalasi mandiri untuk mengelola aduan, tiket, dan tindak lanjut petugas. Jangan hubungkan ke akun, token, basis data, atau server Senlert. Repo ini hanya membawa `.env.example` tanpa key asli; berkas `.env` dan alur kerja GitHub Actions untuk produksi lama tidak disertakan.

## Jalankan versi lokal tanpa API eksternal

Butuh PHP 8.4, Composer, ekstensi PDO SQLite, dan SQLite. Gunakan basis data baru.

1. Pasang dependensi dan buat `.env` dari contohnya. Perintah ini tidak menimpa `.env` yang sudah ada:

   ```sh
   composer install
   php -r "file_exists('.env') || copy('.env.example', '.env');"
   ```

2. Hanya untuk instalasi baru, buat kunci aplikasi dan basis data. Lewati langkah ini bila instalasi sudah berisi data:

   ```sh
   php artisan key:generate
   php -r "touch('database/database.sqlite');"
   php artisan migrate --seed
   ```

3. Jalankan aplikasi, lalu buka http://127.0.0.1:8000:

   ```sh
   php artisan serve --host=127.0.0.1 --port=8000
   ```

Perintahnya sama di Windows, macOS, dan Linux. Konfigurasi awal memakai data contoh (`EWS_SUMBER_DRIVER=fake`), jadi tidak memanggil API dan tidak memakai kredit. Untuk scraping sungguhan, setel `EWS_SUMBER_DRIVER=apify` di `.env` dan isi API key-nya, lihat [Menambah API key Apify](#menambah-api-key-apify). Setiap kali `.env` berubah, jalankan `php artisan config:clear` lalu hentikan dan jalankan lagi `php artisan serve`.

Perintah di atas hanya untuk pengembangan lokal. Pertahankan `APP_KEY` yang sama pada restart sebuah instalasi; kunci yang baru akan membuat data terenkripsi lama tidak terbaca. Untuk instalasi nyata, simpan variabel di pengelola rahasia server. Gunakan server, domain, basis data, penyimpanan, kunci aplikasi, dan pengirim OTP milik tim sendiri. Jangan gunakan seeder akun lokal di produksi.

## Aktifkan Apify dari akun tim sendiri

Pengambilan Apify tidak aktif pada konfigurasi awal. Jika dibutuhkan:

1. Buat akun atau organisasi Apify milik tim. Pilih Actor yang boleh dipakai, tentukan batas biaya, lalu buat [API token dengan izin terbatas](https://docs.apify.com/account/api-tokens).
2. Pasang API key di pengelola rahasia server: isi `APIFY_TOKEN` dengan satu key atau lebih, dipisah koma. Caranya ada di [Menambah API key Apify](#menambah-api-key-apify). Jangan taruh key di JavaScript, APK, GitHub, dokumen, atau berkas yang akan dikirim ke pihak lain.
3. Setel `EWS_SUMBER_DRIVER=apify` dan isi variabel `APIFY_ACTOR_*` bila memakai Actor pilihan tim. ID bawaan dalam kode adalah rujukan katalog publik, bukan token. Atur `APIFY_BUDGET_DAILY_USD` atau konfigurasi anggaran tim, `APIFY_BUDGET_RUN_CAP_USD` dan `APIFY_BUDGET_MAX_ITEMS` sebelum mulai.
4. Bila perlu pengambilan terjadwal, jalankan scheduler Laravel di server sendiri. Pemicu dari GitHub tidak disetel dan workflow lama tidak dipakai. Jika memilih pemicu dari luar, buat sendiri kredensial dan job untuk instalasi Polisi, jangan arahkan ke repo Senlert.
5. Jika memakai klasifikasi AI, email, webhook, atau Web Push, buat juga konfigurasi dan kredensial terpisah. Nama variabel historis seperti `POLISI_AI_ENCRYPTION_KEY` hanya nama konfigurasi; nilainya wajib baru dan tidak dibagikan.

### Menambah API key Apify

Aplikasi bisa memakai banyak API key Apify. Key dipakai menurut urutannya. Bila satu key ditolak atau kredit akunnya habis, pengambilan otomatis pindah ke key berikutnya. Jumlah key tidak dibatasi.

1. Masuk ke Apify Console dengan akun yang akan ditambahkan, buka **Settings > API & Integrations**, lalu salin API token-nya.
2. Buka berkas `.env` di folder utama proyek (untuk Docker: `infra/.env.production`). Tambahkan key baru di belakang key yang sudah ada pada `APIFY_TOKEN`, dipisah koma, dalam satu baris:

   ```dotenv
   APIFY_TOKEN=apify_api_key_satu,apify_api_key_dua,apify_api_key_tiga
   ```

   Key dicoba dari kiri ke kanan.
3. Muat ulang konfigurasi, lalu hentikan dan jalankan lagi `php artisan serve` dan scheduler bila sedang berjalan:

   ```sh
   php artisan config:clear
   ```

   Untuk Docker: `docker compose --env-file infra/.env.production -f infra/docker-compose.yml up -d`.
4. Cek semua key. Perintah ini tidak menjalankan Actor:

   ```sh
   php artisan ews:pemakaian-apify
   ```

   Tiap key tampil dengan nomor urut, pemakaian, dan batasnya. Key yang salah tampil sebagai `GAGAL`.

Untuk menghapus key, hapus dari `.env` lalu ulangi langkah 3 dan 4.

Yang perlu diketahui:

- Beberapa key dari akun Apify yang sama berbagi satu kuota. Cadangan kredit hanya bertambah bila key berasal dari akun yang berbeda.
- Ketentuan Apify melarang satu orang membuat atau memakai beberapa Personal Account tanpa izin Apify, walau emailnya berbeda ([General Terms, pasal 4.3](https://docs.apify.com/legal/general-terms-and-conditions)). Pakai akun organisasi atau akun yang memang sah dipakai tim.
- Batas kredit harian dan per jam di aplikasi berlaku untuk gabungan semua key. Menambah key tidak menaikkan batas itu; ubah di menu Parameter bila perlu.
- Jangan pernah commit `.env`.

Android release tetap memerlukan `-PapiRelease=https://<domain-polisi-sendiri>/api/`. Jangan arahkan ke API Senlert atau distribusikan sebagai pengganti APK Senlert gunakan identitas aplikasi Polisi dan kunci penandatanganan sendiri.

## Docker

Untuk Docker, jalankan dari root dengan project Compose `polisi` dan berkas `infra/.env.production` buatan sendiri yang tidak dilacak Git. Isi `POLISI_DOMAIN` dan `POLISI_ACME_EMAIL` untuk Caddy, lalu atur port `POLISI_HTTP_PORT` dan `POLISI_HTTPS_PORT` agar tidak bertabrakan. Jangan gunakan volume atau arsip cadangan Senlert.

Paket ini hanya berisi kode dan aset yang diperlukan. Tidak ada riwayat Git, konfigurasi lama, dokumen internal, data kontak, model internal, tangkapan layar panduan lama, atau basis data yang sudah terisi. Impor kontak dan akun resmi memakai daftar kosong; tim penerima dapat mengisinya secara sah pada instalasi sendiri. Dukungan DeepSeek bersifat opsional dan tidak menyertakan kunci API atau konfigurasi akun lama.
