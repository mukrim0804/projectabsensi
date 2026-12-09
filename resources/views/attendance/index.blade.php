<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ __('attendance.meta.title') }}</title>
    <meta name="description" content="{{ __('attendance.meta.description') }}">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@500;600;700&family=Space+Grotesk:wght@500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin="">
    <link rel="stylesheet" href="{{ asset('css/attendance.css') }}?v=10">
</head>
<body>
    @php
        $activeLocale = app()->getLocale();
        $firstPresetShortLabel = $initialState['presets'][0]['short_label'] ?? __('attendance.presets.in_office.short_label');
        $officeRadius = $initialState['office']['radius_meters'];
        $photoTtl = $initialState['photo_ttl_minutes'];
    @endphp
    <div class="survey-shell">
        {{-- ================================================================
             LEFT PANEL: 3-STEP ATTENDANCE CONSOLE (#1E293B)
             Elder-Friendly + Zero-Knowledge E2EE Privacy + Real-Time GPS
             ================================================================ --}}
        <aside class="instrument-console" aria-label="{{ __('attendance.aria.console_panel') }}">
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
                            {{ __('attendance.header.subtitle_prefix') }} &middot;
                            <code id="sandboxTokenCode">{{ $initialState['sandbox_token'] }}</code>
                        </p>
                    </div>
                </div>

                <div class="console-header-actions">
                    <nav class="lang-switch" aria-label="{{ __('attendance.aria.lang_switcher') }}">
                        <a
                            href="{{ route('attendance.locale', ['locale' => 'id']) }}"
                            class="lang-switch__btn {{ $activeLocale === 'id' ? 'is-active' : '' }}"
                            @if ($activeLocale === 'id') aria-current="true" @endif
                        >ID</a>
                        <a
                            href="{{ route('attendance.locale', ['locale' => 'en']) }}"
                            class="lang-switch__btn {{ $activeLocale === 'en' ? 'is-active' : '' }}"
                            @if ($activeLocale === 'en') aria-current="true" @endif
                        >EN</a>
                    </nav>

                    <button type="button" id="btnResetDemo" class="btn-reset" title="{{ __('attendance.header.reset_title') }}">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" aria-hidden="true">
                            <path d="M3 12a9 9 0 1 0 3-6.7L3 8"/>
                            <path d="M3 3v5h5"/>
                        </svg>
                        <span>{{ __('attendance.header.reset_btn') }}</span>
                    </button>
                </div>
            </header>

            {{-- PRIVACY GUARANTEE BADGE --}}
            <div class="privacy-pill" role="note">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true">
                    <rect x="3" y="11" width="18" height="11" rx="2" ry="2"/>
                    <path d="M7 11V7a5 5 0 0 1 10 0v4"/>
                </svg>
                <span>
                    <strong>{{ __('attendance.privacy.label') }}</strong> {{ __('attendance.privacy.text') }} <strong>{{ __('attendance.privacy.minutes_unit', ['minutes' => $photoTtl]) }}</strong>.
                </span>
            </div>

            {{-- STEP 1: REAL-TIME GPS LOCATION & OFFICE DISTANCE SIMULATION --}}
            <section class="console-card" aria-label="{{ __('attendance.aria.step1') }}">
                <div class="step-head">
                    <span class="step-num">1</span>
                    <div>
                        <h2 class="step-title">{{ __('attendance.step1.title') }}</h2>
                        <p class="step-sub">{!! __('attendance.step1.subtitle_html') !!}</p>
                    </div>
                </div>

                <div class="gps-status-box" id="gpsStatusBox">
                    <div class="gps-status-text">
                        <span class="gps-dot" id="gpsDot" aria-hidden="true"></span>
                        <div>
                            <strong id="gpsStatusTitle">{{ __('attendance.step1.gps_checking') }}</strong>
                            <span id="gpsStatusCoords">{{ __('attendance.step1.gps_waiting') }}</span>
                        </div>
                    </div>
                    <button type="button" id="btnRequestGps" class="btn-gps-refresh">
                        {{ __('attendance.step1.gps_btn') }}
                    </button>
                </div>

                <div class="preset-list" id="presetRack" role="radiogroup" aria-label="{{ __('attendance.aria.preset_group') }}">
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
                                    {{ $preset['expected_status'] === 'VALID'
                                        ? __('attendance.step1.preset_valid_hint')
                                        : __('attendance.step1.preset_reject_hint', ['radius' => $officeRadius]) }}
                                </span>
                            </span>
                        </button>
                    @endforeach
                </div>
            </section>

            {{-- STEP 2: EMPLOYEE NAME & TIMEMARK PHOTO (LIVE CAMERA OR SAMPLE) --}}
            <form id="checkInForm" class="console-form-stack" novalidate>
                <section class="console-card" aria-label="{{ __('attendance.aria.step2') }}">
                    <div class="step-head">
                        <span class="step-num">2</span>
                        <div>
                            <h2 class="step-title">{{ __('attendance.step2.title') }}</h2>
                            <p class="step-sub">{{ __('attendance.step2.subtitle') }}</p>
                        </div>
                    </div>

                    <div class="input-wrap">
                        <label for="employeeNameInput">{{ __('attendance.step2.name_label') }} <span class="req-mark">*</span></label>
                        <input
                            type="text"
                            id="employeeNameInput"
                            name="employee_name"
                            value=""
                            maxlength="80"
                            autocomplete="off"
                            required
                            placeholder="{{ __('attendance.step2.name_placeholder') }}"
                        >
                        <p id="nameValidationError" class="inline-field-error" role="alert" hidden>
                            {{ __('attendance.step2.name_error_default') }}
                        </p>
                    </div>

                    <div class="camera-stage" id="cameraStage">
                        <video id="cameraVideo" class="camera-video" autoplay playsinline muted hidden></video>
                        <img id="photoPreviewImg" class="photo-preview-img" alt="{{ __('attendance.step2.photo_preview_alt') }}" hidden>
                        <div id="cameraPlaceholder" class="camera-placeholder">
                            <svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                                <path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/>
                                <circle cx="12" cy="13" r="4"/>
                            </svg>
                            <strong>{{ __('attendance.step2.no_photo_title') }}</strong>
                            <span>{{ __('attendance.step2.no_photo_sub') }}</span>
                        </div>
                    </div>

                    <div class="camera-actions">
                        <button type="button" id="btnToggleCamera" class="btn-cam btn-cam--primary">
                            {{ __('attendance.step2.btn_open_camera') }}
                        </button>
                        <button type="button" id="btnCaptureLive" class="btn-cam btn-cam--snap" hidden>
                            {{ __('attendance.step2.btn_capture_live') }}
                        </button>
                        <button type="button" id="btnSamplePhoto" class="btn-cam btn-cam--secondary">
                            {{ __('attendance.step2.btn_sample_photo') }}
                        </button>
                    </div>

                    <div class="photo-ready-bar" id="photoReadyBar" hidden>
                        <span id="photoReadyMeta">{{ __('attendance.step2.photo_ready_default') }}</span>
                        <button type="button" id="btnRetakePhoto" class="link-console-btn">{{ __('attendance.step2.btn_retake') }}</button>
                    </div>

                    <canvas id="timemarkCanvas" width="720" height="540" hidden></canvas>
                </section>

                {{-- STEP 3: SUBMIT CHECK-IN --}}
                <section class="console-card" aria-label="{{ __('attendance.aria.step3') }}">
                    <div class="step-head">
                        <span class="step-num">3</span>
                        <div>
                            <h2 class="step-title">{{ __('attendance.step3.title') }}</h2>
                            <p class="step-sub" id="activeLocationTag">{{ $firstPresetShortLabel }}</p>
                        </div>
                    </div>

                    <div class="quota-hint" id="quotaHintBox">
                        {!! __('attendance.step3.quota_default_html') !!}
                    </div>

                    <button type="submit" id="btnCheckIn" class="btn-checkin">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" aria-hidden="true">
                            <path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/>
                            <circle cx="12" cy="10" r="3"/>
                        </svg>
                        <span id="btnCheckInLabel">{{ __('attendance.step3.btn_checkin') }}</span>
                    </button>
                </section>
            </form>

            {{-- SERVER AUTHORITY CLOCK VS DEVICE CLOCK --}}
            <section class="console-card" aria-label="{{ __('attendance.aria.clock_section') }}">
                <div class="clock-head">
                    <h2 class="step-title">{{ __('attendance.clock.title') }}</h2>
                    <button type="button" id="btnSyncClock" class="link-console-btn">{{ __('attendance.clock.btn_refresh') }}</button>
                </div>

                <div class="clock-pair">
                    <div class="clock-box clock-box--server">
                        <span class="clock-box__label">{{ __('attendance.clock.server_label') }}</span>
                        <div class="clock-box__time" id="serverClockDisplay">{{ $initialState['clock']['server_time'] }}</div>
                        <span class="clock-box__meta" id="serverClockDate">{{ $initialState['clock']['timezone_label'] }}</span>
                    </div>

                    <div class="clock-box clock-box--client" id="clientClockCard">
                        <span class="clock-box__label" id="clientClockLabel">{{ __('attendance.clock.client_label') }}</span>
                        <div class="clock-box__time" id="clientClockDisplay">--:--:--</div>
                        <span class="clock-box__meta" id="clientClockSub">{{ __('attendance.clock.client_normal') }}</span>
                    </div>
                </div>

                <div class="tamper-section">
                    <span class="tamper-label">{{ __('attendance.clock.tamper_label') }}</span>
                    <div class="tamper-switches" role="group" aria-label="{{ __('attendance.aria.tamper_group') }}">
                        <button type="button" class="tamper-btn is-active" data-offset="0">{{ __('attendance.clock.tamper_normal') }}</button>
                        <button type="button" class="tamper-btn" data-offset="-120">{{ __('attendance.clock.tamper_minus_2') }}</button>
                        <button type="button" class="tamper-btn" data-offset="180">{{ __('attendance.clock.tamper_plus_3') }}</button>
                    </div>
                </div>

                <div class="tamper-note" id="tamperWarningBanner" hidden>
                    <strong id="tamperWarningText">{{ __('attendance.clock.tamper_default_warning') }}</strong>
                </div>

                <details class="extra-test-box">
                    <summary>{{ __('attendance.clock.extra_summary') }}</summary>
                    <div class="extra-test-body">
                        <p class="coord-summary">
                            {{ __('attendance.clock.your_position') }}
                            <code id="activeLatReadout">{{ $initialState['office']['latitude_formatted'] }}</code>,
                            <code id="activeLngReadout">{{ $initialState['office']['longitude_formatted'] }}</code>
                        </p>
                        <button type="button" id="btnTestInvalidCoords" class="btn-edge-test">
                            {{ __('attendance.clock.btn_invalid_coords') }}
                        </button>
                    </div>
                </details>
            </section>
        </aside>

        {{-- ================================================================
             RIGHT AREA: REAL-TIME MAP, HR MODE & AUDIT LOG (#EFECE6)
             ================================================================ --}}
        <main class="topo-workspace" aria-label="{{ __('attendance.aria.workspace') }}">
            {{-- OFFICE HEADER + INSTANT PURGE BUTTON --}}
            <header class="topo-header">
                <div class="office-heading">
                    <span class="office-badge">{{ __('attendance.workspace.office_badge', ['radius' => $officeRadius, 'ttl' => $photoTtl]) }}</span>
                    <h2 id="officeNameHeading">{{ $initialState['office']['name'] }}</h2>
                    <p class="office-address">{{ __('attendance.workspace.office_address') }}</p>
                </div>

                <div class="header-right-group">
                    <div class="summary-pills" aria-label="{{ __('attendance.aria.summary_pills') }}">
                        <div class="summary-pill summary-pill--valid">
                            <span>{{ __('attendance.workspace.summary_valid') }}</span>
                            <strong id="kpiValid">{{ $initialState['summary']['valid_count'] }}</strong>
                        </div>
                        <div class="summary-pill summary-pill--rejected">
                            <span>{{ __('attendance.workspace.summary_rejected') }}</span>
                            <strong id="kpiRejected">{{ $initialState['summary']['rejected_count'] }}</strong>
                        </div>
                    </div>

                    <button type="button" id="btnPurgeNow" class="btn-purge-now" title="{{ __('attendance.workspace.btn_purge_title') }}">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true">
                            <polyline points="3 6 5 6 21 6"/>
                            <path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/>
                            <path d="M10 11v6M14 11v6"/>
                        </svg>
                        <span>{{ __('attendance.workspace.btn_purge') }}</span>
                    </button>
                </div>
            </header>

            {{-- LATEST VERDICT BANNER --}}
            <section class="verdict-banner" id="verdictBanner" role="status" aria-live="polite" hidden>
                <div class="verdict-main">
                    <span class="verdict-stamp" id="verdictStamp">{{ __('attendance.verdict.stamp_valid') }}</span>
                    <div class="verdict-text">
                        <strong id="verdictHeadline">{{ __('attendance.verdict.default_headline') }}</strong>
                        <p id="verdictDetail"></p>
                    </div>
                </div>
                <div class="verdict-actions">
                    <button type="button" id="btnToggleRawJson" class="btn-outline-ink" aria-expanded="false" hidden>
                        <span id="rawJsonBtnLabel">{{ __('attendance.verdict.btn_raw_open') }}</span>
                    </button>
                    <button type="button" id="btnCloseVerdict" class="btn-close-banner" aria-label="{{ __('attendance.aria.close_notice') }}">&times;</button>
                </div>
            </section>

            <pre class="raw-json-box" id="inspectorRawJson" hidden></pre>

            {{-- INTERACTIVE LEAFLET.JS MAP --}}
            <section class="map-card" aria-label="{{ __('attendance.aria.map_section', ['radius' => $officeRadius]) }}">
                <div class="map-card__top">
                    <div class="map-card__title">
                        <strong>{{ __('attendance.map.title', ['radius' => $officeRadius]) }}</strong>
                        <span>{{ __('attendance.map.subtitle') }}</span>
                    </div>
                    <div class="map-card__tools">
                        <button type="button" id="btnFocusUser" class="map-btn">{{ __('attendance.map.btn_focus_user') }}</button>
                        <button type="button" id="btnFitVector" class="map-btn">{{ __('attendance.map.btn_fit_vector') }}</button>
                    </div>
                </div>

                <div id="perimeterMap" class="perimeter-map" role="region" aria-label="{{ __('attendance.aria.map_region') }}"></div>

                <div class="distance-strip">
                    <div class="distance-strip__item">
                        <span class="distance-strip__label">{{ __('attendance.map.label_distance') }}</span>
                        <strong class="distance-strip__value" id="teleDistance">{{ __('attendance.map.default_distance') }}</strong>
                    </div>
                    <div class="distance-strip__item">
                        <span class="distance-strip__label">{{ __('attendance.map.label_limit', ['radius' => $officeRadius]) }}</span>
                        <strong class="distance-strip__value" id="teleDelta">{{ __('attendance.map.default_delta') }}</strong>
                    </div>
                    <div class="distance-strip__status">
                        <span class="status-pill status-pill--valid" id="telePrediction">{{ __('attendance.map.default_prediction') }}</span>
                    </div>
                </div>
            </section>

            {{-- HR VERIFICATION MODE (ZERO-KNOWLEDGE E2EE PROOF) --}}
            <section class="hrd-vault-bar" id="hrdVaultBar" aria-label="{{ __('attendance.aria.hrd_section') }}">
                <div class="hrd-vault-bar__info">
                    <span class="hrd-badge" id="hrdRoleBadge">{{ __('attendance.hrd.badge_locked') }}</span>
                    <p id="hrdVaultText">
                        {!! __('attendance.hrd.text_locked_html') !!}
                    </p>
                </div>

                <div class="hrd-vault-bar__controls" id="hrdUnlockForm">
                    <input
                        type="password"
                        id="hrdPinInput"
                        class="hrd-pin-input"
                        value="{{ $initialState['hrd_demo_pin'] }}"
                        placeholder="{{ __('attendance.hrd.pin_placeholder') }}"
                        aria-label="{{ __('attendance.aria.hrd_pin') }}"
                    >
                    <button type="button" id="btnUnlockHrd" class="btn-hrd btn-hrd--unlock">
                        {{ __('attendance.hrd.btn_unlock') }}
                    </button>
                    <span class="hrd-pin-hint">{{ __('attendance.hrd.pin_hint') }} <code>{{ $initialState['hrd_demo_pin'] }}</code></span>
                </div>

                <div class="hrd-vault-bar__unlocked" id="hrdUnlockedControls" hidden>
                    <button type="button" id="btnLockHrd" class="btn-hrd btn-hrd--lock">
                        {{ __('attendance.hrd.btn_lock') }}
                    </button>
                </div>
            </section>

            {{-- ATTENDANCE HISTORY (AUDIT LOG + 10-MINUTE COUNTDOWN) --}}
            <section class="audit-card" aria-label="{{ __('attendance.aria.audit_section') }}">
                <div class="audit-card__head">
                    <div>
                        <h3>{{ __('attendance.audit.title') }} (<span id="kpiTotal">{{ $initialState['summary']['total_attempts'] }}</span>)</h3>
                        <p class="audit-sub">{{ __('attendance.audit.subtitle', ['ttl' => $photoTtl]) }}</p>
                    </div>

                    <div class="filter-tabs" role="tablist" aria-label="{{ __('attendance.aria.audit_filter') }}">
                        <button type="button" class="filter-tab is-active" data-filter="ALL" role="tab" aria-selected="true">{{ __('attendance.audit.filter_all') }}</button>
                        <button type="button" class="filter-tab" data-filter="VALID" role="tab" aria-selected="false">{{ __('attendance.audit.filter_valid') }}</button>
                        <button type="button" class="filter-tab" data-filter="REJECTED" role="tab" aria-selected="false">{{ __('attendance.audit.filter_rejected') }}</button>
                    </div>
                </div>

                <div class="audit-table-wrap">
                    <table class="audit-table" id="auditTable">
                        <thead>
                            <tr>
                                <th>{{ __('attendance.audit.col_server_time') }}</th>
                                <th>{{ __('attendance.audit.col_name_location') }}</th>
                                <th>{{ __('attendance.audit.col_distance_photo') }}</th>
                                <th>{{ __('attendance.audit.col_status') }}</th>
                            </tr>
                        </thead>
                        <tbody id="auditTableBody">
                            {{-- Populated via JS --}}
                        </tbody>
                    </table>
                </div>

                <div class="audit-empty" id="auditEmptyState" hidden>
                    {{ __('attendance.audit.empty') }}
                </div>
            </section>
        </main>
    </div>

    {{-- ATTENDANCE RESULT CONFIRMATION POP-UP MODAL --}}
    <div class="vault-modal" id="resultModal" role="dialog" aria-modal="true" aria-labelledby="resultModalTitle" hidden>
        <div class="vault-modal__backdrop" id="resultModalBackdrop"></div>
        <div class="vault-modal__card result-modal__card" id="resultModalCard">
            <div class="result-modal__body">
                <div class="result-modal__icon" id="resultModalIcon" aria-hidden="true"></div>
                <span class="result-modal__badge" id="resultModalBadge">{{ __('attendance.verdict.stamp_valid') }}</span>
                <h3 class="result-modal__title" id="resultModalTitle">{{ __('attendance.modal.result_default_title') }}</h3>
                <p class="result-modal__msg" id="resultModalMsg"></p>
                <div class="result-modal__meta" id="resultModalMeta" hidden></div>
                <div class="result-modal__actions">
                    <button type="button" id="btnResultScrollAudit" class="btn-result btn-result--secondary" hidden>
                        {{ __('attendance.modal.btn_view_audit') }}
                    </button>
                    <button type="button" id="btnCloseResultModal" class="btn-result btn-result--primary">
                        {{ __('attendance.modal.btn_ok') }}
                    </button>
                </div>
            </div>
        </div>
    </div>

    {{-- ENCRYPTED PHOTO VAULT INSPECTION MODAL --}}
    <div class="vault-modal" id="vaultModal" role="dialog" aria-modal="true" aria-labelledby="vaultModalTitle" hidden>
        <div class="vault-modal__backdrop" id="vaultModalBackdrop"></div>
        <div class="vault-modal__card">
            <div class="vault-modal__head">
                <strong id="vaultModalTitle">{{ __('attendance.modal.vault_default_title') }}</strong>
                <button type="button" id="btnCloseVaultModal" class="btn-close-banner" aria-label="{{ __('attendance.aria.close_modal') }}">&times;</button>
            </div>
            <div class="vault-modal__body" id="vaultModalBody"></div>
        </div>
    </div>

    {{-- MOBILE QUICK CHECK-IN DOCK (< 1040px) --}}
    <div class="mobile-dock" id="mobileDock" aria-label="{{ __('attendance.aria.mobile_dock') }}">
        <div class="mobile-dock__info">
            <strong id="mobileDockPreset">{{ $firstPresetShortLabel }}</strong>
            <span id="mobileDockDist">{{ __('attendance.mobile_dock.default_dist') }}</span>
        </div>
        <button type="button" id="btnMobileCheckIn" class="mobile-dock__btn">
            {{ __('attendance.mobile_dock.btn_checkin') }}
        </button>
    </div>

    {{-- SYSTEM LOG CORNER WIDGET --}}
    <div class="syslog-widget" id="syslogWidget">
        <button type="button" id="btnToggleSyslog" class="syslog-trigger" aria-expanded="false" aria-controls="syslogDrawer">
            <i class="beacon-dot" aria-hidden="true"></i>
            <span>{{ __('attendance.syslog.trigger') }}</span>
            <span class="syslog-count" id="syslogCount">0</span>
        </button>

        <div id="syslogDrawer" class="syslog-drawer" hidden>
            <div class="syslog-drawer__head">
                <div class="syslog-drawer__title">
                    <strong>{{ __('attendance.syslog.title') }}</strong>
                    <span>{{ __('attendance.syslog.subtitle', ['ttl' => $photoTtl]) }}</span>
                </div>
                <div class="syslog-drawer__actions">
                    <button type="button" id="btnClearSyslog" class="syslog-mini-btn">{{ __('attendance.syslog.btn_clear') }}</button>
                    <button type="button" id="btnCloseSyslog" class="syslog-mini-btn" aria-label="{{ __('attendance.aria.close_syslog') }}">&times;</button>
                </div>
            </div>
            <div id="syslogList" class="syslog-list" role="log" aria-live="polite"></div>
        </div>
    </div>

    <script>
        window.__I18N__ = @json($i18n);
        window.__ATTENDANCE_BOOTSTRAP__ = {
            locale: @json($activeLocale),
            state: @json($initialState),
            seedMeta: @json($initialSeedMeta),
            endpoints: @json($endpoints),
        };
    </script>
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin="" defer></script>
    <script src="{{ asset('js/attendance.js') }}?v=8" defer></script>
</body>
</html>
