<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>GeoField Perimeter — Absensi Anti-Curang</title>
    <meta name="description" content="Demo Aplikasi Absensi Anti-Curang berbasis Laravel dengan tampilan sederhana, ramah pengguna, Peta Perimeter 100m Leaflet.js, Jam Otoritas Server, dan Audit Log.">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@500;600;700&family=Space+Grotesk:wght@500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin="">
    <link rel="stylesheet" href="{{ asset('css/attendance.css') }}?v=2">
</head>
<body>
    <div class="survey-shell">
        {{-- ================================================================
             PANEL KIRI: KONTROL ABSENSI SEDERHANA (#1E293B)
             Dirancang besar, kontras tinggi, dan mudah dibaca semua usia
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
                            Absensi Anti-Curang &middot;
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

            {{-- LANGKAH 1: PILIH LOKASI SIMULASI --}}
            <section class="console-card" aria-label="Langkah 1 Pilih Lokasi">
                <div class="step-head">
                    <span class="step-num">1</span>
                    <div>
                        <h2 class="step-title">Pilih Lokasi Anda</h2>
                        <p class="step-sub">Batas kantor maksimal <strong>{{ $initialState['office']['radius_meters'] }} meter</strong></p>
                    </div>
                </div>

                <div class="preset-list" id="presetRack" role="radiogroup" aria-label="Pilihan lokasi simulasi">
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
                                    {{ $preset['expected_status'] === 'VALID' ? 'Di dalam area kantor — Bisa absen' : 'Di luar area kantor — Akan ditolak' }}
                                </span>
                            </span>
                        </button>
                    @endforeach
                </div>
            </section>

            {{-- LANGKAH 2: ISI NAMA & TOMBOL ABSEN BESAR --}}
            <form id="checkInForm" class="console-card" novalidate>
                <div class="step-head">
                    <span class="step-num">2</span>
                    <div>
                        <h2 class="step-title">Masukkan Nama &amp; Absen</h2>
                        <p class="step-sub" id="activeLocationTag">Lokasi aktif: Dalam Kantor (15m)</p>
                    </div>
                </div>

                <div class="input-wrap">
                    <label for="employeeNameInput">Nama Karyawan</label>
                    <input
                        type="text"
                        id="employeeNameInput"
                        name="employee_name"
                        value="{{ $initialState['default_employee_name'] }}"
                        maxlength="80"
                        autocomplete="off"
                        required
                        placeholder="Ketik nama di sini..."
                    >
                </div>

                <button type="submit" id="btnCheckIn" class="btn-checkin">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" aria-hidden="true">
                        <path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/>
                        <circle cx="12" cy="10" r="3"/>
                    </svg>
                    <span id="btnCheckInLabel">Absen Sekarang</span>
                </button>
            </form>

            {{-- BAGIAN JAM SERVER VS JAM PERANGKAT (BESAR & JELAS) --}}
            <section class="console-card" aria-label="Perbandingan Jam Server dan Perangkat">
                <div class="clock-head">
                    <h2 class="step-title">Jam Resmi Server vs Perangkat</h2>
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
                    <span class="tamper-label">Coba ubah jam perangkat (simulasi curang):</span>
                    <div class="tamper-switches" role="group" aria-label="Simulasi ubah jam browser">
                        <button type="button" class="tamper-btn is-active" data-offset="0">Normal</button>
                        <button type="button" class="tamper-btn" data-offset="-120">-2 Jam</button>
                        <button type="button" class="tamper-btn" data-offset="180">+3 Jam</button>
                    </div>
                </div>

                <div class="tamper-note" id="tamperWarningBanner" hidden>
                    <strong id="tamperWarningText">Jam perangkat diubah, tetapi server akan tetap mencatat jam resmi server.</strong>
                </div>

                <details class="extra-test-box">
                    <summary>Uji Keamanan Tambahan (Koordinat Salah)</summary>
                    <div class="extra-test-body">
                        <p class="coord-summary">
                            Koordinat aktif:
                            <code id="activeLatReadout">{{ $initialState['presets'][0]['latitude_formatted'] }}</code>,
                            <code id="activeLngReadout">{{ $initialState['presets'][0]['longitude_formatted'] }}</code>
                        </p>
                        <button type="button" id="btnTestInvalidCoords" class="btn-edge-test">
                            Uji Koordinat Tidak Valid (Ditolak 422)
                        </button>
                    </div>
                </details>
            </section>
        </aside>

        {{-- ================================================================
             AREA KANAN: PETA LOKASI & RIWAYAT ABSENSI (#EFECE6)
             ================================================================ --}}
        <main class="topo-workspace" aria-label="Peta Kantor dan Riwayat Absensi">
            {{-- HEADER KANTOR RINGKAS --}}
            <header class="topo-header">
                <div class="office-heading">
                    <span class="office-badge">RADIUS KANTOR {{ $initialState['office']['radius_meters'] }} METER</span>
                    <h2>{{ $initialState['office']['name'] }}</h2>
                    <p class="office-address">{{ $initialState['office']['address'] }}</p>
                </div>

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
            </header>

            {{-- HASIL ABSEN TERAKHIR (BESAR & LANGSUNG TERBACA) --}}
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

            {{-- DETAIL JSON TEKNIS (TERLIPAT RAPI UNTUK HR/DEVELOPER) --}}
            <pre class="raw-json-box" id="inspectorRawJson" hidden></pre>

            {{-- PETA INTERAKTIF LEAFLET.JS (RADIUS 100 METER) --}}
            <section class="map-card" aria-label="Peta Radius Kantor 100 Meter">
                <div class="map-card__top">
                    <div class="map-card__title">
                        <strong>Peta Posisi &amp; Batas Kantor ({{ $initialState['office']['radius_meters'] }}m)</strong>
                        <span>Garis putus-putus oranye adalah batas area absen. Anda juga bisa klik peta untuk menggeser titik.</span>
                    </div>
                    <div class="map-card__tools">
                        <button type="button" id="btnFocusOffice" class="map-btn">Pusat Kantor</button>
                        <button type="button" id="btnFitVector" class="map-btn">Lihat Jarak</button>
                    </div>
                </div>

                <div id="perimeterMap" class="perimeter-map" role="region" aria-label="Peta interaktif OpenStreetMap"></div>

                <div class="distance-strip">
                    <div class="distance-strip__item">
                        <span class="distance-strip__label">Jarak ke Kantor</span>
                        <strong class="distance-strip__value" id="teleDistance">{{ number_format($initialState['presets'][0]['estimated_distance_meters'], 1) }} meter</strong>
                    </div>
                    <div class="distance-strip__item">
                        <span class="distance-strip__label">Keterangan Batas ({{ $initialState['office']['radius_meters'] }}m)</span>
                        <strong class="distance-strip__value" id="teleDelta">Di dalam batas kantor</strong>
                    </div>
                    <div class="distance-strip__status">
                        <span class="status-pill status-pill--valid" id="telePrediction">BISA ABSEN</span>
                    </div>
                </div>
            </section>

            {{-- RIWAYAT ABSENSI (AUDIT LOG) --}}
            <section class="audit-card" aria-label="Riwayat Absensi">
                <div class="audit-card__head">
                    <div>
                        <h3>Riwayat Absensi (<span id="kpiTotal">{{ $initialState['summary']['total_attempts'] }}</span>)</h3>
                        <p class="audit-sub">Semua percobaan — termasuk yang ditolak — tetap tercatat otomatis.</p>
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
                                <th>Jarak</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody id="auditTableBody">
                            {{-- Diisi dari state awal --}}
                        </tbody>
                    </table>
                </div>

                <div class="audit-empty" id="auditEmptyState" hidden>
                    Belum ada catatan untuk pilihan ini.
                </div>
            </section>
        </main>
    </div>

    {{-- TOMBOL CEPAT BAWAH UNTUK LAYAR HP (< 1040px) --}}
    <div class="mobile-dock" id="mobileDock" aria-label="Tombol absen cepat">
        <div class="mobile-dock__info">
            <strong id="mobileDockPreset">Dalam Kantor</strong>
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
                    <strong>System Log (Proses Backend)</strong>
                    <span>Bukti Haversine, Jam Server &amp; Audit DB</span>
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
    <script src="{{ asset('js/attendance.js') }}?v=2" defer></script>
</body>
</html>
