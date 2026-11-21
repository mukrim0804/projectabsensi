# GeoField Perimeter — Aplikasi Absensi Anti-Curang (GPS Real-Time, Foto Timemark E2EE & Auto-Hapus 10 Menit)

Aplikasi **Absensi Anti-Curang** berbasis **Laravel 13** berpola **Zero-Auth Sandbox** yang dirancang sederhana (ramah pengguna orang tua, konsisten di Desktop & Mobile) sekaligus membuktikan pola pikir keamanan (*security & privacy mindset*):

1. **Lokasi GPS Real-Time Pengguna + Simulasi Jarak Kantor (`15m` / `150m` / `5km`)**
   - Menggunakan lokasi nyata perangkat pengguna (`navigator.geolocation`) dengan fallback mulus jika izin GPS ditolak.
   - Tombol preset menggeser **titik kantor (`office_locations`)** secara geodesi relatif terhadap posisi pengguna (`HaversineCalculator::destinationPoint`) agar HR dapat langsung menguji kondisi **`VALID` (15m)** dan **`REJECTED` (150m & 5km)** dari lokasi mereka sendiri.
2. **Foto Absen Ala Timemark + Zero-Knowledge End-to-End Encryption (`RSA-OAEP 2048 + AES-256-GCM`)**
   - Kamera live (`getUserMedia`, anti-upload galeri) + tombol **"Pakai Foto Contoh"** bagi penguji di PC tanpa webcam.
   - Watermark Timemark dicetak via HTML5 `<canvas>` (otomatis membersihkan metadata EXIF asli) menampilkan **Jam Resmi Server**, koordinat, jarak Haversine, dan stempel peringatan jika jam perangkat dimanipulasi.
   - Sebelum dikirim ke server, foto **dienkripsi di browser** menggunakan kunci acak `AES-256-GCM` yang dibungkus dengan **Public Key Bagian Kepegawaian (`RSA-OAEP 2048`)**.
   - **Developer / Admin Server tidak bisa melihat foto**: disk server hanya menyimpan file biner acak `.enc`. Hanya **Mode Bagian Kepegawaian (PIN demo: `HRD-2026`)** yang dapat mendekripsi foto secara lokal di browser dengan Private Key.
3. **Penyimpanan Sementara Maksimal 10 Menit + Tombol "Hapus Data Sekarang"**
   - Setiap file `.enc` memiliki batas waktu hidup `photo_expires_at = now()->addMinutes(10)` dengan hitung mundur live di riwayat.
   - Pembersihan otomatis (*lazy auto-purge* + command `php artisan attendance:purge-expired`) menghapus file fisik `.enc` secara permanen setelah 10 menit dan mengembalikan **`HTTP 410 Gone`** jika diakses kembali.
   - Tombol **"Hapus Data Sekarang"** (`POST /api/attendance/purge-now`) langsung memusnahkan seluruh file `.enc` dan record absensi sesi pengguna dalam 1 klik.
4. **Logika Perlindungan Manipulasi Waktu (`Server Authority Clock`)**
   - Seluruh parameter waktu yang dikirim frontend (`client_reported_time`, `client_clock_offset_minutes`, maupun injeksi `server_timestamp`) **diabaikan sepenuhnya** oleh backend saat menulis `server_timestamp`.
   - Selisih jam (`clock_skew_seconds`) tetap dicatat sebagai bukti audit jika tombol simulasi `-2 Jam` / `+3 Jam` digunakan, dan foto Timemark tetap tercetak jam server asli.
5. **Anti-Spam & Kuota Harian Absensi (`1× VALID` & Maks `2× REJECTED` per Hari)**
   - Setiap karyawan (pencocokan nama *case-insensitive* per hari otoritas server) hanya dapat mencatat **`VALID` 1 kali per hari** — percobaan ulang ditolak backend dengan **`HTTP 409 Conflict`**.
   - Percobaan di luar radius (`REJECTED`) dibatasi maksimal **2 kali per hari**. Pada percobaan gagal ke-3 dan seterusnya, backend menolak spam dengan **`HTTP 429 Too Many Requests`** serta menampilkan peringatan untuk memenuhi ketentuan lokasi kantor atau **menghubungi Bagian Kepegawaian** jika GPS bermasalah. Jika karyawan kemudian memenuhi radius 100m, 1 kesempatan absen `VALID` tetap dapat dicatat.

---

## Struktur Database & ERD

- **`office_locations`**: `id`, `sandbox_token`, `name`, `latitude DECIMAL(10,7)`, `longitude DECIMAL(10,7)`, `radius_meters` (default `100`).
- **`attendances`** (relasi 1:N ke `office_locations`): `id`, `sandbox_token`, `office_id`, `employee_name`, `submitted_lat DECIMAL(10,7)`, `submitted_lng DECIMAL(10,7)`, `distance_meters`, `server_timestamp`, `status` (`VALID` / `REJECTED`), `gps_source`, `photo_source`, `encrypted_photo_path`, `encryption_alg`, `encryption_iv`, `wrapped_key`, `photo_sha256`, `photo_size_bytes`, `photo_expires_at`, `photo_purged_at`, `clock_skew_seconds`.

---

## Menjalankan Lokal & Automated Tests

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
php artisan serve --port=8004
```

Menjalankan seluruh unit & feature test:

```bash
php artisan test
```

Menjalankan pembersihan manual file kedaluwarsa (> 10 menit):

```bash
php artisan attendance:purge-expired
```
