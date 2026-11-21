# GeoField Perimeter — Aplikasi Absensi Anti-Curang (Laravel)

Aplikasi **Absensi Anti-Curang (Geofence & Server Authority Clock)** berbasis **Laravel 13** yang dirancang sebagai live demo portofolio interaktif berpola **Zero-Auth Sandbox** untuk mendemonstrasikan pola pikir keamanan aplikasi (*security mindset*): **sinkronisasi jam otoritas server**, **kalkulasi jarak permukaan bumi menggunakan rumus Haversine di sisi backend**, **validasi ketat batas koordinat WGS84**, serta **Security Audit Trail** yang mencatat seluruh percobaan absensi — termasuk yang ditolak (`REJECTED`).

---

## Prinsip Demo Portofolio (Zero-Auth Sandbox & Konsistensi Desktop + Mobile)

1. **Akses Instan Tanpa Login (`Zero-Auth Sandbox`)**:
   - Setiap rekruter/HR yang membuka `/` otomatis memperoleh *guest sandbox token* unik melalui Laravel Session (contoh `SBX-4F9A`) sehingga seluruh pengujian terisolasi per pengunjung tanpa registrasi maupun login.
2. **Pre-Seeded Data Otomatis + Tombol Reset Demo 1 Klik**:
   - Saat halaman pertama kali dibuka, `AttendanceSandboxService` otomatis membuat **1 Stasiun Kantor (`office_locations`)** beradius **100 meter** beserta **4 catatan audit awal (`attendances`)** (gabungan `VALID`, `REJECTED` luar radius/luar kota, serta bukti deteksi manipulasi jam).
   - Tombol **Reset** mengembalikan data sandbox ke kondisi awal dalam satu transaksi database.
3. **System Log / Proof Indicator Real-Time**:
   - Panel sudut layar menampilkan jejak proses backend yang benar-benar dieksekusi pada setiap permintaan: `CLOCK_AUTHORITY`, `COORDINATE_BOUNDS`, `HAVERSINE_DISTANCE`, `AUDIT_TRAIL_INSERT`, beserta latensi eksekusi (`ms`).
4. **Konsisten di Web Desktop maupun Mobile**:
   - Desktop menampilkan tata letak *split cartographic instrument* (Panel Kontrol Batu Tulis Gelap `#1E293B` + Kanvas Peta Topografi `#EFECE6`).
   - Mobile menumpuk modul secara bersih tanpa *horizontal overflow*, mengubah tabel audit menjadi kartu survei yang mudah dibaca, menyertakan **Sticky Mobile Action Dock** untuk check-in cepat 1 ketukan, dan memosisikan tombol **System Log** di atas dock agar tidak pernah saling bertumpuk.

---

## Logika Perlindungan Manipulasi Waktu (Server Authority Clock)

Salah satu celah paling umum pada aplikasi absensi berbasis web/mobile adalah mempercayai stempel waktu yang dikirim dari perangkat pengguna (`new Date()` atau header waktu klien). Karyawan yang terlambat dapat dengan mudah memundurkan jam sistem operasi HP/laptop sebesar 2 jam agar terlihat check-in tepat waktu.

**Mekanisme perlindungan di aplikasi ini bekerja pada 4 lapis:**

1. **Zero-Trust terhadap Input Waktu Frontend (`Record Layer`)**:
   - Endpoint `POST /api/attendance/check-in` melalui `CheckInRequest` dan `AttendanceSandboxService::recordCheckIn()` **tidak pernah membaca atau menyimpan parameter waktu klien sebagai `server_timestamp`**.
   - Bahkan jika klien sengaja menyuntikkan field `server_timestamp`, `timestamp`, atau memanipulasi `client_reported_time` melalui tombol **Simulasi Ubah Jam Browser (-2 Jam / +3 Jam)** maupun DevTools, server mengabaikannya sepenuhnya dan selalu memanggil `CarbonImmutable::now(config('attendance.timezone'))` di sisi PHP/Server.
2. **Sinkronisasi Visual Jam Otoritas Server vs Jam Perangkat (`Dual Chronometer`)**:
   - Server mengirimkan `server_epoch_ms` dan `timezone_label` saat halaman dimuat serta menyediakan endpoint sinkronisasi `GET /api/attendance/server-time`.
   - Frontend menghitung `serverOffsetMs = server_epoch_ms - Date.now()` sehingga layar dapat menampilkan **Jam Otoritas Server** berdampingan dengan **Jam Perangkat (Browser)**. Saat tombol simulasi ubah jam ditekan, hanya Jam Perangkat yang bergeser sementara Jam Otoritas Server tetap terkunci.
3. **Deteksi Anomali Selisih Jam (`Clock Skew Audit Detection`)**:
   - Field opsional `client_reported_time` / `client_clock_offset_minutes` hanya diinspeksi untuk menghitung `clock_skew_seconds = client_timestamp - server_timestamp`.
   - Jika selisih melebihi ambang toleransi (`>= 30 detik`), sistem menandai `clock_tamper_detected = true`, menyimpan bukti selisih di kolom audit (`clock_skew_seconds`, `client_reported_time`), dan menampilkan badge peringatan **"Jam klien -120m diabaikan"** pada tabel Audit Log & panel **System Log**.
4. **Header Bukti HTTP**:
   - Setiap respons check-in menyertakan header `X-Server-Authority-Time`, `X-Haversine-Distance-Meters`, dan `X-Attendance-Status` sebagai bukti langsung yang dapat diperiksa lewat Network tab browser.

---

## Kalkulasi Jarak Haversine & Validasi Koordinat

Seluruh perhitungan jarak dilakukan di backend (`App\Services\HaversineCalculator`) menggunakan jari-jari rata-rata bumi $R = 6\,371\,000\text{ meter}$:

$$a = \sin^2\left(\frac{\Delta\phi}{2}\right) + \cos(\phi_1)\cos(\phi_2)\sin^2\left(\frac{\Delta\lambda}{2}\right)$$

$$c = 2 \cdot \operatorname{atan2}\left(\sqrt{a}, \sqrt{1-a}\right), \qquad d = R \cdot c$$

- **Validasi Rentang Koordinat (Edge Case Guard)**:
  - `latitude` wajib numerik dalam rentang `[-90, 90]`.
  - `longitude` wajib numerik dalam rentang `[-180, 180]`.
  - Koordinat di luar rentang valid (tersedia tombol **Uji Koordinat Invalid HTTP 422**) langsung ditolak oleh `CheckInRequest` sebelum menyentuh database.
- **Preset Simulasi Lapangan (untuk pengujian jarak jauh oleh HR)**:
  - **Dalam Kantor (`~15 m`)** → dalam radius `100 m` → HTTP `201 Created`, status **`VALID`**.
  - **Luar Radius (`~150 m`)** → selisih `+50 m` melewati batas `100 m` → HTTP `422 Unprocessable Entity`, status **`REJECTED`** (tetap disimpan ke tabel audit).
  - **Luar Kota (`~5.0 km`)** → selisih `+4.9 km` melewati batas `100 m` → HTTP `422 Unprocessable Entity`, status **`REJECTED`** (tetap disimpan ke tabel audit).
  - HR juga dapat **mengklik atau menggeser pin langsung pada peta Leaflet.js** untuk menguji titik koordinat kustom mana pun.

---

## ERD & Struktur Database

Relasi antar entitas adalah **One-to-Many (`office_locations` 1 ──< N `attendances`)**:

| Tabel | Kolom Utama | Tipe & Analisa Desain |
| :--- | :--- | :--- |
| `office_locations` | `id`, `sandbox_token`, `name`, `latitude`, `longitude`, `radius_meters` | Koordinat pusat kantor bertipe **`DECIMAL(10,7)`** (akurasi ~1,1 cm di permukaan bumi) dengan batas radius default `100` meter. |
| `attendances` | `id`, `sandbox_token`, `office_id`, `employee_name`, `submitted_lat`, `submitted_lng`, `distance_meters`, `server_timestamp`, `status`, `location_label`, `rejection_reason`, `client_reported_time`, `clock_skew_seconds` | **`submitted_lat` / `submitted_lng` (`DECIMAL(10,7)`)** menjaga presisi GPS tanpa galat biner float. Percobaan yang ditolak tetap disimpan dengan **`status = REJECTED`** sebagai *security audit trail*. |

---

## Skenario Uji Cepat HR (40 Detik)

1. Buka halaman utama `/` — tanpa login, peta perimeter 100m, jam otoritas server, dan 4 log audit awal langsung aktif.
2. Pastikan preset **Dalam Kantor (15m)** terpilih → klik **Check-In** → sistem mencatat status **`VALID`** (HTTP `201`) dengan waktu otoritas server.
3. Klik sakelar preset **Luar Radius (150m)** → perhatikan pin bergerak keluar dari lingkaran putus-putus 100m di peta Leaflet → klik **Check-In** → sistem menolak (HTTP `422`) dan tetap mencatat baris **`REJECTED`** di tabel Audit Log lengkap dengan selisih `+50.xx m`.
4. (Opsional) Klik tombol simulasi jam **`-2 Jam`**, lalu klik **Check-In** → lihat bahwa jam browser mundur 2 jam, tetapi catatan di Audit Log & panel **System Log** membuktikan server mengabaikan jam browser dan mengunci waktu otoritas server.
5. (Opsional) Klik **Uji Koordinat Invalid (HTTP 422)** untuk menguji penolakan koordinat di luar rentang bumi, lalu klik **Reset** untuk kembali ke data awal.

---

## Menjalankan Lokal & Automated Tests

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
php artisan serve --port=8004
```

Buka di browser: `http://127.0.0.1:8004`

Menjalankan seluruh unit & feature test (PHPUnit):

```bash
php artisan test
```

---

## Tech Stack

- **Backend**: Laravel 13, PHP 8.3, SQLite/MySQL compatible migrations (`DECIMAL(10,7)`), Service Layer (`HaversineCalculator`, `AttendanceSandboxService`), Form Request Validation (`CheckInRequest`)
- **Frontend**: Blade Templates, Topographic Field Survey CSS (`#EFECE6`, `#1E293B`, `#EA580C`, `#0F766E`, Space Grotesk & JetBrains Mono), Vanilla JS, Leaflet.js + OpenStreetMap
- **Testing**: PHPUnit 12 (Unit + Feature Tests)
