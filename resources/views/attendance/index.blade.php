<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>GeoField Perimeter — Absensi Anti-Curang (GPS Real-Time &amp; Foto Timemark E2EE)</title>
    <meta name="description" content="Demo Aplikasi Absensi Anti-Curang berbasis Laravel dengan GPS Real-Time, Simulasi Jarak Kantor 15m/150m/5km, Foto Timemark Terenkripsi E2EE (RSA-OAEP + AES-256-GCM), Auto-Hapus 10 Menit, dan Hapus Instan.">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@500;600;700&family=Space+Grotesk:wght@500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin="">
    <link rel="stylesheet" href="{{ asset('css/attendance.css') }}?v=8">
</head>
<body>
    <div class="survey-shell">
        {{-- ================================================================
             PANEL KIRI: KONTROL ABSENSI 3 LANGKAH SEDERHANA (#1E293B)
             Ramah Pengguna Orang Tua + Privasi E2EE + GPS Real-Time
             ================================================================ --}}
        <aside class="instrument-console" aria-label="Panel Absensi">
            <header class="console-header">
                <div class="brand-lockup">
                    <div class="brand-reticle" aria-hidden="true">
                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2">
                            <circle cx="12" cy="12" r="8" stroke-dasharray="3 2.5"/>
                            <circle cx="12" cy="12" r="2.5" fill="currentColor" stroke="none"/>
                            <path d="M12 2v3M12 19v3M2 12h3M19 12h3"/>
                        </svg>
                    </div>
                    <div class="brand-copy">
                        <h1>GeoField Perimeter</h1>
                        <p class="brand-subtitle">
                            GPS Real-Time &middot;
                            <code id="sandboxTokenCode">{{ $initialState['sandbox_token'] }}</code>
                        </p>
                    </div>
                </div>

                <button type="button" id="btnResetDemo" class="btn-reset" title="Kembalikan data demo ke awal">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" aria-hidden="true">
                        <path d="M3 12a9 9 0 1 0 3-6.7L3 8"/>
                        <path d="M3 3v5h5"/>
                    </svg>
                    <span>Reset</span>
                </button>
            </header>

            {{-- JAMINAN PRIVASI SINGKAT & JELAS --}}
            <div class="privacy-pill" role="note">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true">
                    <rect x="3" y="11" width="18" height="11" rx="2" ry="2"/>
                    <path d="M7 11V7a5 5 0 0 1 10 0v4"/>
                </svg>
                <span>
                    <strong>Privasi Aman:</strong> Foto dikunci E2EE (developer tidak bisa lihat) &amp; otomatis terhapus dalam <strong>{{ $initialState['photo_ttl_minutes'] }} menit</strong>.
                </span>
            </div>

            {{-- LANGKAH 1: LOKASI GPS REAL-TIME & SIMULASI JARAK KANTOR --}}
            <section class="console-card" aria-label="Langkah 1 Lokasi GPS dan Jarak Kantor">
                <div class="step-head">
                    <span class="step-num">1</span>
                    <div>
                        <h2 class="step-title">Lokasi Anda &amp; Jarak Kantor</h2>
                        <p class="step-sub">Lokasi memakai <strong>GPS Anda</strong>; tombol di bawah menggeser posisi kantor.</p>
                    </div>
                </div>

                <div class="gps-status-box" id="gpsStatusBox">
                    <div class="gps-status-text">
                        <span class="gps-dot" id="gpsDot" aria-hidden="true"></span>
                        <div>
                            <strong id="gpsStatusTitle">Memeriksa GPS Perangkat...</strong>
                            <span id="gpsStatusCoords">Menunggu izin lokasi browser</span>
                        </div>
                    </div>
                    <button type="button" id="btnRequestGps" class="btn-gps-refresh">
                        GPS Saya
                    </button>
                </div>

                <div class="preset-list" id="presetRack" role="radiogroup" aria-label="Pilih simulasi jarak kantor">
                    @foreach ($initialState['presets'] as $index => $preset)
                        <button
                            type="button"
                            class="location-btn {{ $index === 0 ? 'is-active' : '' }} {{ $preset['expected_status'] === 'VALID' ? 'location-btn--valid' : 'location-btn--reject' }}"
                            data-preset-key="{{ $preset['key'] }}"
                            aria-checked="{{ $index === 0 ? 'true' : 'false' }}"
                            role="radio"
                        >
                            <span class="location-btn__radio" aria-hidden="true"></span>
                            <span class="location-btn__text">
                                <strong>{{ $preset['label'] }} ({{ $preset['badge'] }})</strong>
                                <span>
                                    {{ $preset['expected_status'] === 'VALID' ? 'Kantor dekat Anda — Bisa absen' : 'Kantor di luar batas 100m — Ditolak' }}
                                </span>
                            </span>
                        </button>
                    @endforeach
                </div>
            </section>

            {{-- LANGKAH 2: ISI NAMA & FOTO TIMEMARK (KAMERA LIVE ATAU FOTO CONTOH) --}}
            <form id="checkInForm" class="console-form-stack" novalidate>
                <section class="console-card" aria-label="Langkah 2 Isi Nama dan Foto Absen Timemark">
                    <div class="step-head">
                        <span class="step-num">2</span>
                        <div>
                            <h2 class="step-title">Isi Nama &amp; Foto Absen</h2>
                            <p class="step-sub">Isi nama terlebih dahulu agar nama tercetak di foto Timemark.</p>
                        </div>
                    </div>

                    <div class="input-wrap">
                        <label for="employeeNameInput">Nama Karyawan <span class="req-mark">*</span></label>
                        <input
                            type="text"
                            id="employeeNameInput"
                            name="employee_name"
                            value=""
                            maxlength="80"
                            autocomplete="off"
                            required
                            placeholder="Ketik nama lengkap Anda dulu..."
                        >
                        <p id="nameValidationError" class="inline-field-error" role="alert" hidden>
                            Silakan isi Nama Karyawan terlebih dahulu sebelum mengambil foto.
                        </p>
                    </div>

                    <div class="camera-stage" id="cameraStage">
                        <video id="cameraVideo" class="camera-video" autoplay playsinline muted hidden></video>
                        <img id="photoPreviewImg" class="photo-preview-img" alt="Pratinjau foto absensi Timemark" hidden>
                        <div id="cameraPlaceholder" class="camera-placeholder">
                            <svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                                <path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/>
                                <circle cx="12" cy="13" r="4"/>
                            </svg>
                            <strong>Belum ada foto absen</strong>
                            <span>Isi nama di atas, lalu buka kamera atau pakai foto contoh</span>
                        </div>
                    </div>

                    <div class="camera-actions">
                        <button type="button" id="btnToggleCamera" class="btn-cam btn-cam--primary">
                            Buka Kamera
                        </button>
                        <button type="button" id="btnCaptureLive" class="btn-cam btn-cam--snap" hidden>
                            Jepret Foto
                        </button>
                        <button type="button" id="btnSamplePhoto" class="btn-cam btn-cam--secondary">
                            Pakai Foto Contoh
                        </button>
                    </div>

                    <div class="photo-ready-bar" id="photoReadyBar" hidden>
                        <span id="photoReadyMeta">Foto Timemark siap dikunci E2EE</span>
                        <button type="button" id="btnRetakePhoto" class="link-console-btn">Ulangi</button>
                    </div>

                    <canvas id="timemarkCanvas" width="720" height="540" hidden></canvas>
                </section>

                {{-- LANGKAH 3: KIRIM ABSENSI --}}
                <section class="console-card" aria-label="Langkah 3 Kirim Absensi">
                    <div class="step-head">
                        <span class="step-num">3</span>
                        <div>
                            <h2 class="step-title">Kirim Absensi</h2>
                            <p class="step-sub" id="activeLocationTag">Kantor Dekat (~15m)</p>
                        </div>
                    </div>

                    <div class="quota-hint" id="quotaHintBox">
                        Aturan harian: <strong>1× absen valid</strong> &amp; maks <strong>2× percobaan tidak valid</strong> per hari.
                    </div>

                    <button type="submit" id="btnCheckIn" class="btn-checkin">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" aria-hidden="true">
                            <path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/>
                            <circle cx="12" cy="10" r="3"/>
                        </svg>
                        <span id="btnCheckInLabel">Absen Sekarang</span>
                    </button>
                </section>
            </form>

            {{-- JAM OTORITAS SERVER VS JAM PERANGKAT --}}
            <section class="console-card" aria-label="Perbandingan Jam Server dan Perangkat">
                <div class="clock-head">
                    <h2 class="step-title">Jam Server vs Jam Perangkat</h2>
                    <button type="button" id="btnSyncClock" class="link-console-btn">Perbarui</button>
                </div>

                <div class="clock-pair">
                    <div class="clock-box clock-box--server">
                        <span class="clock-box__label">Jam Server (Resmi)</span>
                        <div class="clock-box__time" id="serverClockDisplay">{{ $initialState['clock']['server_time'] }}</div>
                        <span class="clock-box__meta" id="serverClockDate">{{ $initialState['clock']['timezone_label'] }}</span>
                    </div>

                    <div class="clock-box clock-box--client" id="clientClockCard">
                        <span class="clock-box__label" id="clientClockLabel">Jam Perangkat</span>
                        <div class="clock-box__time" id="clientClockDisplay">--:--:--</div>
                        <span class="clock-box__meta" id="clientClockSub">Normal</span>
                    </div>
                </div>

                <div class="tamper-section">
                    <span class="tamper-label">Simulasi ubah jam perangkat:</span>
                    <div class="tamper-switches" role="group" aria-label="Simulasi ubah jam browser">
                        <button type="button" class="tamper-btn is-active" data-offset="0">Normal</button>
                        <button type="button" class="tamper-btn" data-offset="-120">-2 Jam</button>
                        <button type="button" class="tamper-btn" data-offset="180">+3 Jam</button>
                    </div>
                </div>

                <div class="tamper-note" id="tamperWarningBanner" hidden>
                    <strong id="tamperWarningText">Jam perangkat diubah, tetapi foto Timemark &amp; catatan tetap memakai jam server.</strong>
                </div>

                <details class="extra-test-box">
                    <summary>Uji Keamanan Tambahan (Koordinat Salah 422)</summary>
                    <div class="extra-test-body">
                        <p class="coord-summary">
                            Posisi Anda:
                            <code id="activeLatReadout">{{ $initialState['office']['latitude_formatted'] }}</code>,
                            <code id="activeLngReadout">{{ $initialState['office']['longitude_formatted'] }}</code>
                        </p>
                        <button type="button" id="btnTestInvalidCoords" class="btn-edge-test">
                            Uji Koordinat Tidak Valid (Ditolak 422)
                        </button>
                    </div>
                </details>
            </section>
        </aside>

        {{-- ================================================================
             AREA KANAN: PETA REAL-TIME, MODE KEPEGAWAIAN & RIWAYAT (#EFECE6)
             ================================================================ --}}
        <main class="topo-workspace" aria-label="Peta Lokasi, Akses Kepegawaian, dan Riwayat Absensi">
            {{-- HEADER KANTOR + TOMBOL HAPUS DATA INSTAN --}}
            <header class="topo-header">
                <div class="office-heading">
                    <span class="office-badge">RADIUS KANTOR {{ $initialState['office']['radius_meters'] }} METER &middot; AUTO-HAPUS {{ $initialState['photo_ttl_minutes'] }} MENIT</span>
                    <h2 id="officeNameHeading">{{ $initialState['office']['name'] }}</h2>
                    <p class="office-address">Lingkaran putus-putus oranye adalah batas kantor yang digeser relatif dari GPS Anda.</p>
                </div>

                <div class="header-right-group">
                    <div class="summary-pills" aria-label="Ringkasan absensi">
                        <div class="summary-pill summary-pill--valid">
                            <span>Valid</span>
                            <strong id="kpiValid">{{ $initialState['summary']['valid_count'] }}</strong>
                        </div>
                        <div class="summary-pill summary-pill--rejected">
                            <span>Ditolak</span>
                            <strong id="kpiRejected">{{ $initialState['summary']['rejected_count'] }}</strong>
                        </div>
                    </div>

                    <button type="button" id="btnPurgeNow" class="btn-purge-now" title="Hapus seluruh foto terenkripsi dan riwayat Anda dari server sekarang juga">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true">
                            <polyline points="3 6 5 6 21 6"/>
                            <path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/>
                            <path d="M10 11v6M14 11v6"/>
                        </svg>
                        <span>Hapus Data Sekarang</span>
                    </button>
                </div>
            </header>

            {{-- HASIL ABSEN TERAKHIR --}}
            <section class="verdict-banner" id="verdictBanner" role="status" aria-live="polite" hidden>
                <div class="verdict-main">
                    <span class="verdict-stamp" id="verdictStamp">VALID</span>
                    <div class="verdict-text">
                        <strong id="verdictHeadline">Absen Berhasil Dicatat</strong>
                        <p id="verdictDetail"></p>
                    </div>
                </div>
                <div class="verdict-actions">
                    <button type="button" id="btnToggleRawJson" class="btn-outline-ink" aria-expanded="false" hidden>
                        <span id="rawJsonBtnLabel">Detail Teknis</span>
                    </button>
                    <button type="button" id="btnCloseVerdict" class="btn-close-banner" aria-label="Tutup pemberitahuan">&times;</button>
                </div>
            </section>

            <pre class="raw-json-box" id="inspectorRawJson" hidden></pre>

            {{-- PETA INTERAKTIF LEAFLET.JS --}}
            <section class="map-card" aria-label="Peta Posisi Anda dan Batas Kantor 100 Meter">
                <div class="map-card__top">
                    <div class="map-card__title">
                        <strong>Peta GPS Anda &amp; Batas Kantor ({{ $initialState['office']['radius_meters'] }}m)</strong>
                        <span>Klik peta jika ingin menggeser posisi Anda secara manual.</span>
                    </div>
                    <div class="map-card__tools">
                        <button type="button" id="btnFocusUser" class="map-btn">Posisi Saya</button>
                        <button type="button" id="btnFitVector" class="map-btn">Lihat Jarak</button>
                    </div>
                </div>

                <div id="perimeterMap" class="perimeter-map" role="region" aria-label="Peta interaktif OpenStreetMap"></div>

                <div class="distance-strip">
                    <div class="distance-strip__item">
                        <span class="distance-strip__label">Jarak Anda ke Kantor</span>
                        <strong class="distance-strip__value" id="teleDistance">15.0 meter</strong>
                    </div>
                    <div class="distance-strip__item">
                        <span class="distance-strip__label">Batas Kantor ({{ $initialState['office']['radius_meters'] }}m)</span>
                        <strong class="distance-strip__value" id="teleDelta">Di dalam batas kantor (aman)</strong>
                    </div>
                    <div class="distance-strip__status">
                        <span class="status-pill status-pill--valid" id="telePrediction">BISA ABSEN</span>
                    </div>
                </div>
            </section>

            {{-- PANEL AKSES BAGIAN KEPEGAWAIAN (BUKTI ZERO-KNOWLEDGE E2EE) --}}
            <section class="hrd-vault-bar" id="hrdVaultBar" aria-label="Akses Bagian Kepegawaian untuk Membuka Foto Terenkripsi">
                <div class="hrd-vault-bar__info">
                    <span class="hrd-badge" id="hrdRoleBadge">MODE UMUM / DEVELOPER (TERKUNCI)</span>
                    <p id="hrdVaultText">
                        Foto di server berbentuk <strong>data acak terenkripsi (E2EE)</strong> sehingga developer tidak bisa membukanya. Masukkan PIN Kepegawaian untuk membuka foto secara lokal di browser.
                    </p>
                </div>

                <div class="hrd-vault-bar__controls" id="hrdUnlockForm">
                    <input
                        type="password"
                        id="hrdPinInput"
                        class="hrd-pin-input"
                        value="{{ $initialState['hrd_demo_pin'] }}"
                        placeholder="PIN Kepegawaian"
                        aria-label="PIN Bagian Kepegawaian"
                    >
                    <button type="button" id="btnUnlockHrd" class="btn-hrd btn-hrd--unlock">
                        Buka Mode Kepegawaian
                    </button>
                    <span class="hrd-pin-hint">PIN demo: <code>{{ $initialState['hrd_demo_pin'] }}</code></span>
                </div>

                <div class="hrd-vault-bar__unlocked" id="hrdUnlockedControls" hidden>
                    <button type="button" id="btnLockHrd" class="btn-hrd btn-hrd--lock">
                        Kunci Kembali (Mode Developer)
                    </button>
                </div>
            </section>

            {{-- RIWAYAT ABSENSI (AUDIT LOG + HITUNG MUNDUR 10 MENIT) --}}
            <section class="audit-card" aria-label="Riwayat Absensi">
                <div class="audit-card__head">
                    <div>
                        <h3>Riwayat Absensi (<span id="kpiTotal">{{ $initialState['summary']['total_attempts'] }}</span>)</h3>
                        <p class="audit-sub">Percobaan ditolak tetap tercatat. Foto terenkripsi hilang otomatis setelah {{ $initialState['photo_ttl_minutes'] }} menit.</p>
                    </div>

                    <div class="filter-tabs" role="tablist" aria-label="Filter riwayat absensi">
                        <button type="button" class="filter-tab is-active" data-filter="ALL" role="tab" aria-selected="true">Semua</button>
                        <button type="button" class="filter-tab" data-filter="VALID" role="tab" aria-selected="false">Valid</button>
                        <button type="button" class="filter-tab" data-filter="REJECTED" role="tab" aria-selected="false">Ditolak</button>
                    </div>
                </div>

                <div class="audit-table-wrap">
                    <table class="audit-table" id="auditTable">
                        <thead>
                            <tr>
                                <th>Jam Server</th>
                                <th>Nama &amp; Lokasi</th>
                                <th>Jarak &amp; Bukti Foto</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody id="auditTableBody">
                            {{-- Diisi via JS --}}
                        </tbody>
                    </table>
                </div>

                <div class="audit-empty" id="auditEmptyState" hidden>
                    Tidak ada catatan absensi. Semua data bersih atau sesuai filter.
                </div>
            </section>
        </main>
    </div>

    {{-- MODAL POP-UP KEPASTIAN HASIL ABSENSI (BERHASIL / GAGAL) --}}
    <div class="vault-modal" id="resultModal" role="dialog" aria-modal="true" aria-labelledby="resultModalTitle" hidden>
        <div class="vault-modal__backdrop" id="resultModalBackdrop"></div>
        <div class="vault-modal__card result-modal__card" id="resultModalCard">
            <div class="result-modal__body">
                <div class="result-modal__icon" id="resultModalIcon" aria-hidden="true"></div>
                <span class="result-modal__badge" id="resultModalBadge">VALID</span>
                <h3 class="result-modal__title" id="resultModalTitle">Absen Berhasil!</h3>
                <p class="result-modal__msg" id="resultModalMsg"></p>
                <div class="result-modal__meta" id="resultModalMeta" hidden></div>
                <div class="result-modal__actions">
                    <button type="button" id="btnResultScrollAudit" class="btn-result btn-result--secondary" hidden>
                        Lihat di Riwayat
                    </button>
                    <button type="button" id="btnCloseResultModal" class="btn-result btn-result--primary">
                        OK, Mengerti
                    </button>
                </div>
            </div>
        </div>
    </div>

    {{-- MODAL INSPEKSI FOTO TERENKRIPSI (SISI DEVELOPER VS BAGIAN KEPEGAWAIAN) --}}
    <div class="vault-modal" id="vaultModal" role="dialog" aria-modal="true" aria-labelledby="vaultModalTitle" hidden>
        <div class="vault-modal__backdrop" id="vaultModalBackdrop"></div>
        <div class="vault-modal__card">
            <div class="vault-modal__head">
                <strong id="vaultModalTitle">Bukti Foto Terenkripsi</strong>
                <button type="button" id="btnCloseVaultModal" class="btn-close-banner" aria-label="Tutup jendela">&times;</button>
            </div>
            <div class="vault-modal__body" id="vaultModalBody"></div>
        </div>
    </div>

    {{-- TOMBOL CEPAT BAWAH LAYAR HP (< 1040px) --}}
    <div class="mobile-dock" id="mobileDock" aria-label="Tombol absen cepat">
        <div class="mobile-dock__info">
            <strong id="mobileDockPreset">Kantor Dekat (~15m)</strong>
            <span id="mobileDockDist">15 meter &middot; Bisa Absen</span>
        </div>
        <button type="button" id="btnMobileCheckIn" class="mobile-dock__btn">
            Absen Sekarang
        </button>
    </div>

    {{-- PANEL SUDUT SYSTEM LOG / PROOF INDICATOR --}}
    <div class="syslog-widget" id="syslogWidget">
        <button type="button" id="btnToggleSyslog" class="syslog-trigger" aria-expanded="false" aria-controls="syslogDrawer">
            <i class="beacon-dot" aria-hidden="true"></i>
            <span>System Log</span>
            <span class="syslog-count" id="syslogCount">0</span>
        </button>

        <div id="syslogDrawer" class="syslog-drawer" hidden>
            <div class="syslog-drawer__head">
                <div class="syslog-drawer__title">
                    <strong>System Log (Proses Backend &amp; E2EE)</strong>
                    <span>GPS &middot; Haversine &middot; RSA+AES &middot; Auto-Hapus 10m</span>
                </div>
                <div class="syslog-drawer__actions">
                    <button type="button" id="btnClearSyslog" class="syslog-mini-btn">Hapus</button>
                    <button type="button" id="btnCloseSyslog" class="syslog-mini-btn" aria-label="Tutup System Log">&times;</button>
                </div>
            </div>
            <div id="syslogList" class="syslog-list" role="log" aria-live="polite"></div>
        </div>
    </div>

    <script>
        window.__ATTENDANCE_BOOTSTRAP__ = {
            state: @json($initialState),
            seedMeta: @json($initialSeedMeta),
            endpoints: @json($endpoints),
        };
    </script>
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin="" defer></script>
    <script src="{{ asset('js/attendance.js') }}?v=7" defer></script>
</body>
</html>
