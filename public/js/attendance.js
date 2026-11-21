(() => {
    'use strict';

    const bootstrap = window.__ATTENDANCE_BOOTSTRAP__;
    if (!bootstrap || !bootstrap.state) {
        return;
    }

    const EARTH_RADIUS_M = 6371000;
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

    const appState = {
        data: bootstrap.state,
        endpoints: bootstrap.endpoints,
        activePresetKey: bootstrap.state.presets[0]?.key || 'in_office',
        activeLat: bootstrap.state.presets[0]?.latitude ?? bootstrap.state.office.latitude,
        activeLng: bootstrap.state.presets[0]?.longitude ?? bootstrap.state.office.longitude,
        activeLocationLabel: bootstrap.state.presets[0]?.short_label || 'Dalam Kantor (15m)',
        simulatedOffsetMinutes: 0,
        serverOffsetMs: (bootstrap.state.clock.server_epoch_ms || Date.now()) - Date.now(),
        auditFilter: 'ALL',
        lastHighlightId: null,
        isSubmitting: false,
        sysLogs: [],
    };

    const dom = {
        sandboxTokenCode: document.getElementById('sandboxTokenCode'),
        btnResetDemo: document.getElementById('btnResetDemo'),
        btnSyncClock: document.getElementById('btnSyncClock'),
        serverClockDisplay: document.getElementById('serverClockDisplay'),
        serverClockDate: document.getElementById('serverClockDate'),
        clientClockCard: document.getElementById('clientClockCard'),
        clientClockLabel: document.getElementById('clientClockLabel'),
        clientClockDisplay: document.getElementById('clientClockDisplay'),
        clientClockSub: document.getElementById('clientClockSub'),
        tamperWarningBanner: document.getElementById('tamperWarningBanner'),
        tamperWarningText: document.getElementById('tamperWarningText'),
        tamperBtns: Array.from(document.querySelectorAll('.tamper-btn')),

        presetRack: document.getElementById('presetRack'),
        activeLatReadout: document.getElementById('activeLatReadout'),
        activeLngReadout: document.getElementById('activeLngReadout'),
        activeLocationTag: document.getElementById('activeLocationTag'),

        checkInForm: document.getElementById('checkInForm'),
        employeeNameInput: document.getElementById('employeeNameInput'),
        btnCheckIn: document.getElementById('btnCheckIn'),
        btnCheckInLabel: document.getElementById('btnCheckInLabel'),
        btnTestInvalidCoords: document.getElementById('btnTestInvalidCoords'),

        kpiTotal: document.getElementById('kpiTotal'),
        kpiValid: document.getElementById('kpiValid'),
        kpiRejected: document.getElementById('kpiRejected'),

        verdictBanner: document.getElementById('verdictBanner'),
        verdictStamp: document.getElementById('verdictStamp'),
        verdictHeadline: document.getElementById('verdictHeadline'),
        verdictDetail: document.getElementById('verdictDetail'),
        btnCloseVerdict: document.getElementById('btnCloseVerdict'),
        btnToggleRawJson: document.getElementById('btnToggleRawJson'),
        rawJsonBtnLabel: document.getElementById('rawJsonBtnLabel'),
        inspectorRawJson: document.getElementById('inspectorRawJson'),

        perimeterMap: document.getElementById('perimeterMap'),
        btnFocusOffice: document.getElementById('btnFocusOffice'),
        btnFitVector: document.getElementById('btnFitVector'),

        teleDistance: document.getElementById('teleDistance'),
        teleDelta: document.getElementById('teleDelta'),
        telePrediction: document.getElementById('telePrediction'),

        filterTabs: Array.from(document.querySelectorAll('.filter-tab')),
        auditTableBody: document.getElementById('auditTableBody'),
        auditEmptyState: document.getElementById('auditEmptyState'),

        mobileDockPreset: document.getElementById('mobileDockPreset'),
        mobileDockDist: document.getElementById('mobileDockDist'),
        btnMobileCheckIn: document.getElementById('btnMobileCheckIn'),

        btnToggleSyslog: document.getElementById('btnToggleSyslog'),
        syslogDrawer: document.getElementById('syslogDrawer'),
        syslogList: document.getElementById('syslogList'),
        syslogCount: document.getElementById('syslogCount'),
        btnClearSyslog: document.getElementById('btnClearSyslog'),
        btnCloseSyslog: document.getElementById('btnCloseSyslog'),
    };

    const mapCtx = {
        map: null,
        officeMarker: null,
        radiusCircle: null,
        employeeMarker: null,
        vectorLine: null,
    };

    /* ======================================================================
       UTILITIES
       ====================================================================== */
    function escapeHtml(text) {
        return String(text ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function haversineMeters(lat1, lng1, lat2, lng2) {
        const toRad = (deg) => (deg * Math.PI) / 180;
        const p1 = toRad(lat1);
        const p2 = toRad(lat2);
        const dp = toRad(lat2 - lat1);
        const dl = toRad(lng2 - lng1);

        const a = Math.sin(dp / 2) ** 2 + Math.cos(p1) * Math.cos(p2) * Math.sin(dl / 2) ** 2;
        const c = 2 * Math.atan2(Math.sqrt(Math.min(1, a)), Math.sqrt(Math.max(0, 1 - a)));

        return Math.round(EARTH_RADIUS_M * c * 100) / 100;
    }

    function formatHumanDistance(meters) {
        if (meters >= 1000) {
            return `${(meters / 1000).toFixed(2)} km`;
        }
        return `${Math.round(meters)} meter`;
    }

    function formatExactDistance(meters) {
        if (meters >= 1000) {
            return `${(meters / 1000).toFixed(2)} km`;
        }
        return `${meters.toFixed(1)} meter`;
    }

    function formatClockTime(dateObj, timeZone) {
        try {
            return new Intl.DateTimeFormat('en-GB', {
                hour: '2-digit',
                minute: '2-digit',
                second: '2-digit',
                hour12: false,
                timeZone,
            }).format(dateObj);
        } catch {
            return dateObj.toTimeString().slice(0, 8);
        }
    }

    function getAuthoritativeServerDate() {
        return new Date(Date.now() + appState.serverOffsetMs);
    }

    function getSimulatedClientDate() {
        return new Date(Date.now() + appState.simulatedOffsetMinutes * 60 * 1000);
    }

    /* ======================================================================
       PERBANDINGAN JAM SERVER VS JAM PERANGKAT
       ====================================================================== */
    function updateClocks() {
        const tz = appState.data.clock.timezone || 'Asia/Makassar';
        const tzLabel = appState.data.clock.timezone_label || 'WITA (UTC+8)';

        const serverDate = getAuthoritativeServerDate();
        const clientDate = getSimulatedClientDate();

        dom.serverClockDisplay.textContent = formatClockTime(serverDate, tz);
        dom.serverClockDate.textContent = tzLabel;
        dom.clientClockDisplay.textContent = formatClockTime(clientDate, undefined);

        const offset = appState.simulatedOffsetMinutes;
        if (offset !== 0) {
            const sign = offset > 0 ? '+' : '';
            const hours = offset / 60;
            dom.clientClockCard.classList.add('is-tampered');
            dom.clientClockLabel.textContent = 'Jam Perangkat (Diubah)';
            dom.clientClockSub.textContent = `Digeser ${sign}${hours} jam`;
            dom.tamperWarningBanner.hidden = false;
            dom.tamperWarningText.textContent = `Jam perangkat diubah ${sign}${hours} jam (${dom.clientClockDisplay.textContent}). Server tetap akan mencatat jam resmi ${dom.serverClockDisplay.textContent}.`;
        } else {
            dom.clientClockCard.classList.remove('is-tampered');
            dom.clientClockLabel.textContent = 'Jam Perangkat';
            dom.clientClockSub.textContent = 'Sesuai perangkat';
            dom.tamperWarningBanner.hidden = true;
        }
    }

    function setSimulatedOffset(minutes) {
        appState.simulatedOffsetMinutes = minutes;

        dom.tamperBtns.forEach((btn) => {
            btn.classList.toggle('is-active', Number(btn.dataset.offset) === minutes);
        });

        updateClocks();

        if (minutes !== 0) {
            appendSysLog({
                step: 'CLIENT_CLOCK_TAMPER',
                status: 'WARN',
                detail: `Jam perangkat disimulasikan geser ${minutes > 0 ? '+' : ''}${minutes} menit. Jam otoritas server tetap terkunci.`,
            });
        } else {
            appendSysLog({
                step: 'CLIENT_CLOCK_NORMAL',
                status: 'OK',
                detail: 'Jam perangkat dikembalikan ke kondisi normal.',
            });
        }
    }

    async function resyncServerClock() {
        try {
            dom.btnSyncClock.disabled = true;
            const res = await fetch(appState.endpoints.serverTime, {
                headers: { Accept: 'application/json' },
            });
            const json = await res.json();
            if (json.clock?.server_epoch_ms) {
                appState.serverOffsetMs = json.clock.server_epoch_ms - Date.now();
                appState.data.clock = json.clock;
                updateClocks();
                if (Array.isArray(json.trace)) {
                    json.trace.forEach((entry) => appendSysLog(entry, json.latency_ms));
                }
            }
        } catch (err) {
            appendSysLog({
                step: 'CLOCK_SYNC_ERROR',
                status: 'FAIL',
                detail: `Gagal memperbarui jam server: ${err.message}`,
            });
        } finally {
            dom.btnSyncClock.disabled = false;
        }
    }

    /* ======================================================================
       PETA LEAFLET + RADIUS 100 METER
       ====================================================================== */
    function createOfficeIcon() {
        return window.L.divIcon({
            className: 'geofield-office-marker',
            html: `<div style="width:30px;height:30px;border-radius:50%;background:#1E293B;border:3px solid #EA580C;display:grid;place-items:center;box-shadow:0 3px 10px rgba(15,23,42,0.4);">
                <div style="width:9px;height:9px;border-radius:50%;background:#EA580C;"></div>
            </div>`,
            iconSize: [30, 30],
            iconAnchor: [15, 15],
        });
    }

    function createEmployeeIcon(isInside) {
        const bg = isInside ? '#0F766E' : '#EA580C';
        const ring = isInside ? 'rgba(15, 118, 110, 0.3)' : 'rgba(234, 88, 12, 0.34)';
        return window.L.divIcon({
            className: 'geofield-employee-marker',
            html: `<div style="width:28px;height:28px;border-radius:50%;background:${bg};border:3px solid #FFFFFF;box-shadow:0 0 0 6px ${ring}, 0 4px 12px rgba(15,23,42,0.38);display:grid;place-items:center;">
                <div style="width:7px;height:7px;border-radius:50%;background:#FFFFFF;"></div>
            </div>`,
            iconSize: [28, 28],
            iconAnchor: [14, 14],
        });
    }

    function buildTooltipText(distance, radius) {
        if (distance <= radius) {
            return `${formatHumanDistance(distance)} • Bisa Absen`;
        }
        return `${formatHumanDistance(distance)} • Di Luar Batas`;
    }

    function initMap() {
        if (!dom.perimeterMap || typeof window.L === 'undefined') {
            if (dom.perimeterMap) {
                dom.perimeterMap.innerHTML =
                    '<div style="height:100%;display:grid;place-items:center;padding:24px;text-align:center;font-size:0.95rem;color:#334155;">Peta membutuhkan koneksi internet. Fitur absensi dan perhitungan jarak tetap berjalan normal.</div>';
            }
            return;
        }

        const office = appState.data.office;
        const center = [office.latitude, office.longitude];

        const map = window.L.map(dom.perimeterMap, {
            center,
            zoom: 17,
            zoomControl: true,
            scrollWheelZoom: false,
        });

        window.L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '&copy; OpenStreetMap',
        }).addTo(map);

        const radiusCircle = window.L.circle(center, {
            radius: office.radius_meters,
            color: '#EA580C',
            weight: 3,
            dashArray: '8, 6',
            fillColor: '#EA580C',
            fillOpacity: 0.12,
        }).addTo(map);

        const officeMarker = window.L.marker(center, {
            icon: createOfficeIcon(),
            title: office.name,
        })
            .addTo(map)
            .bindPopup(`<strong>${escapeHtml(office.name)}</strong><br>Batas absensi: <strong>${office.radius_meters} meter</strong>`);

        const initialPos = [appState.activeLat, appState.activeLng];
        const dist = haversineMeters(office.latitude, office.longitude, appState.activeLat, appState.activeLng);
        const isInside = dist <= office.radius_meters;

        const vectorLine = window.L.polyline([center, initialPos], {
            color: isInside ? '#0F766E' : '#EA580C',
            weight: 3,
            dashArray: '6, 6',
            opacity: 0.9,
        }).addTo(map);

        const employeeMarker = window.L.marker(initialPos, {
            icon: createEmployeeIcon(isInside),
            draggable: true,
            title: 'Posisi Anda (klik peta atau geser)',
        }).addTo(map);

        employeeMarker.bindTooltip(buildTooltipText(dist, office.radius_meters), {
            permanent: true,
            direction: 'top',
            offset: [0, -16],
            className: `distance-vector-tooltip ${isInside ? 'is-valid' : ''}`,
        });

        employeeMarker.on('dragend', () => {
            const pos = employeeMarker.getLatLng();
            selectCustomCoordinate(pos.lat, pos.lng, 'Titik Pilihan di Peta');
        });

        map.on('click', (evt) => {
            selectCustomCoordinate(evt.latlng.lat, evt.latlng.lng, 'Titik Pilihan di Peta');
        });

        mapCtx.map = map;
        mapCtx.officeMarker = officeMarker;
        mapCtx.radiusCircle = radiusCircle;
        mapCtx.employeeMarker = employeeMarker;
        mapCtx.vectorLine = vectorLine;

        let resizeTimer = null;
        window.addEventListener('resize', () => {
            clearTimeout(resizeTimer);
            resizeTimer = setTimeout(() => {
                if (mapCtx.map) {
                    mapCtx.map.invalidateSize();
                }
            }, 150);
        });
    }

    function updateMapCoordinates(shouldAnimate = true) {
        if (!mapCtx.map || !mapCtx.employeeMarker || !mapCtx.vectorLine) {
            return;
        }

        const office = appState.data.office;
        const officeLatLng = [office.latitude, office.longitude];
        const targetLatLng = [appState.activeLat, appState.activeLng];
        const distance = haversineMeters(office.latitude, office.longitude, appState.activeLat, appState.activeLng);
        const isInside = distance <= office.radius_meters;

        mapCtx.employeeMarker.setLatLng(targetLatLng);
        mapCtx.employeeMarker.setIcon(createEmployeeIcon(isInside));

        mapCtx.vectorLine.setLatLngs([officeLatLng, targetLatLng]);
        mapCtx.vectorLine.setStyle({
            color: isInside ? '#0F766E' : '#EA580C',
        });

        mapCtx.employeeMarker.unbindTooltip();
        mapCtx.employeeMarker.bindTooltip(buildTooltipText(distance, office.radius_meters), {
            permanent: true,
            direction: 'top',
            offset: [0, -16],
            className: `distance-vector-tooltip ${isInside ? 'is-valid' : ''}`,
        });

        if (shouldAnimate) {
            if (distance <= 260) {
                mapCtx.map.flyTo(targetLatLng, 17, { duration: 0.65 });
            } else {
                const bounds = window.L.latLngBounds([officeLatLng, targetLatLng]).pad(0.28);
                mapCtx.map.flyToBounds(bounds, { duration: 0.75, maxZoom: 15 });
            }
        }
    }

    /* ======================================================================
       PILIHAN LOKASI & SINKRONISASI TAMPILAN
       ====================================================================== */
    function selectPreset(presetKey, shouldAnimate = true) {
        const preset = appState.data.presets.find((item) => item.key === presetKey);
        if (!preset) return;

        appState.activePresetKey = preset.key;
        appState.activeLat = preset.latitude;
        appState.activeLng = preset.longitude;
        appState.activeLocationLabel = preset.short_label;

        syncActiveCoordinateUI(shouldAnimate);
    }

    function selectCustomCoordinate(lat, lng, label) {
        appState.activePresetKey = 'custom';
        appState.activeLat = Number(lat.toFixed(7));
        appState.activeLng = Number(lng.toFixed(7));
        appState.activeLocationLabel = label;

        syncActiveCoordinateUI(false);

        const office = appState.data.office;
        const dist = haversineMeters(office.latitude, office.longitude, appState.activeLat, appState.activeLng);
        appendSysLog({
            step: 'MAP_POINT_SELECTED',
            status: dist <= office.radius_meters ? 'OK' : 'WARN',
            detail: `${label}: (${appState.activeLat.toFixed(7)}, ${appState.activeLng.toFixed(7)}) | jarak ${dist.toFixed(2)} m.`,
        });
    }

    function syncActiveCoordinateUI(shouldAnimateMap = true) {
        const office = appState.data.office;
        const distance = haversineMeters(office.latitude, office.longitude, appState.activeLat, appState.activeLng);
        const radius = office.radius_meters;
        const isInside = distance <= radius;
        const excess = Math.max(0, distance - radius);

        if (dom.presetRack) {
            dom.presetRack.querySelectorAll('.location-btn').forEach((btn) => {
                const isActive = btn.dataset.presetKey === appState.activePresetKey;
                btn.classList.toggle('is-active', isActive);
                btn.setAttribute('aria-checked', isActive ? 'true' : 'false');
            });
        }

        if (dom.activeLatReadout) dom.activeLatReadout.textContent = appState.activeLat.toFixed(7);
        if (dom.activeLngReadout) dom.activeLngReadout.textContent = appState.activeLng.toFixed(7);
        dom.activeLocationTag.textContent = `Lokasi dipilih: ${appState.activeLocationLabel}`;

        dom.btnCheckIn.classList.toggle('is-outside', !isInside);
        dom.btnCheckInLabel.textContent = isInside
            ? 'Absen Sekarang'
            : 'Coba Absen (Di Luar Batas)';

        dom.teleDistance.textContent = formatExactDistance(distance);
        dom.teleDelta.textContent = isInside
            ? `Di dalam batas kantor (aman)`
            : `Lewat ${formatExactDistance(excess)} dari batas ${radius}m`;

        dom.telePrediction.textContent = isInside ? 'BISA ABSEN' : 'AKAN DITOLAK';
        dom.telePrediction.className = `status-pill ${isInside ? 'status-pill--valid' : 'status-pill--rejected'}`;

        dom.mobileDockPreset.textContent = appState.activeLocationLabel;
        dom.mobileDockDist.textContent = `${formatHumanDistance(distance)} · ${isInside ? 'Bisa Absen' : 'Di Luar Batas'}`;
        dom.mobileDockDist.classList.toggle('is-outside', !isInside);
        dom.btnMobileCheckIn.classList.toggle('is-outside', !isInside);

        updateMapCoordinates(shouldAnimateMap);
    }

    /* ======================================================================
       RENDER RINGKASAN & RIWAYAT ABSENSI
       ====================================================================== */
    function renderState() {
        const { summary, sandbox_token } = appState.data;
        dom.sandboxTokenCode.textContent = sandbox_token;
        dom.kpiTotal.textContent = summary.total_attempts;
        dom.kpiValid.textContent = summary.valid_count;
        dom.kpiRejected.textContent = summary.rejected_count;

        renderAuditTable();
    }

    function renderAuditTable() {
        const rows = appState.data.attendances || [];
        const filtered =
            appState.auditFilter === 'ALL'
                ? rows
                : rows.filter((row) => row.status === appState.auditFilter);

        if (filtered.length === 0) {
            dom.auditTableBody.innerHTML = '';
            dom.auditEmptyState.hidden = false;
            return;
        }

        dom.auditEmptyState.hidden = true;

        dom.auditTableBody.innerHTML = filtered
            .map((row) => {
                const isValid = row.status === 'VALID';
                const highlightClass =
                    appState.lastHighlightId === row.id
                        ? isValid
                            ? 'is-new-row'
                            : 'is-new-row-rejected'
                        : '';

                const skewMinutes = Math.round((row.clock_skew_seconds || 0) / 60);
                const skewBadge = row.clock_tamper_detected
                    ? `<span class="skew-pill">Jam perangkat (${skewMinutes > 0 ? '+' : ''}${skewMinutes} mnt) diabaikan</span>`
                    : '';

                const distSub = isValid
                    ? `Di dalam batas ${row.allowed_radius_meters}m`
                    : `Lewat +${formatExactDistance(row.excess_meters)}`;

                return `
                    <tr class="${highlightClass}">
                        <td data-label="Jam Server">
                            <div class="audit-time-main">${escapeHtml(row.server_time_short)}</div>
                            <div class="audit-time-sub">${escapeHtml(row.server_date_short)} &middot; ${escapeHtml(row.timezone_label)}</div>
                            ${skewBadge}
                        </td>
                        <td data-label="Nama &amp; Lokasi">
                            <div class="audit-emp-name">${escapeHtml(row.employee_name)}</div>
                            <div class="audit-loc-label">${escapeHtml(row.location_label || '-')}</div>
                            <div class="audit-coord-sub">${escapeHtml(row.submitted_lat_formatted)}, ${escapeHtml(row.submitted_lng_formatted)}</div>
                        </td>
                        <td data-label="Jarak">
                            <div class="audit-dist-main ${isValid ? 'audit-dist-main--valid' : 'audit-dist-main--rejected'}">
                                ${escapeHtml(formatExactDistance(row.distance_meters))}
                            </div>
                            <div class="audit-dist-sub">${escapeHtml(distSub)}</div>
                        </td>
                        <td data-label="Status">
                            <span class="status-pill ${isValid ? 'status-pill--valid' : 'status-pill--rejected'}">
                                ${isValid ? 'VALID' : 'DITOLAK'}
                            </span>
                        </td>
                    </tr>
                `;
            })
            .join('');
    }

    /* ======================================================================
       PEMBERITAHUAN HASIL ABSENSI & SYSTEM LOG
       ====================================================================== */
    function showVerdict({ isValid, headline, detail, rawPayload = null }) {
        dom.verdictBanner.hidden = false;
        dom.verdictBanner.classList.toggle('is-rejected', !isValid);
        dom.verdictStamp.textContent = isValid ? 'VALID' : 'DITOLAK';
        dom.verdictHeadline.textContent = headline;
        dom.verdictDetail.textContent = detail;

        if (rawPayload) {
            dom.btnToggleRawJson.hidden = false;
            dom.inspectorRawJson.textContent = JSON.stringify(rawPayload, null, 2);
        } else {
            dom.btnToggleRawJson.hidden = true;
            dom.inspectorRawJson.hidden = true;
        }
    }

    function appendSysLog(entry, latencyMs = null) {
        const timeStr = dom.serverClockDisplay.textContent || new Date().toTimeString().slice(0, 8);
        appState.sysLogs.unshift({
            step: entry.step || 'BACKEND',
            status: entry.status || 'OK',
            detail: entry.detail || '',
            time: timeStr,
            latencyMs,
        });

        if (appState.sysLogs.length > 40) {
            appState.sysLogs.length = 40;
        }

        renderSysLogs();
    }

    function renderSysLogs() {
        dom.syslogCount.textContent = String(appState.sysLogs.length);
        dom.syslogList.innerHTML = appState.sysLogs
            .map((log) => {
                const mod =
                    log.status === 'FAIL'
                        ? 'syslog-entry--fail'
                        : log.status === 'WARN'
                        ? 'syslog-entry--warn'
                        : '';
                const latText = log.latencyMs !== null && log.latencyMs !== undefined ? ` · ${log.latencyMs}ms` : '';

                return `
                    <div class="syslog-entry ${mod}">
                        <div class="syslog-entry__top">
                            <span class="syslog-entry__step">[${escapeHtml(log.step)}]</span>
                            <span class="syslog-entry__time">${escapeHtml(log.time)}${escapeHtml(latText)}</span>
                        </div>
                        <div class="syslog-entry__detail">${escapeHtml(log.detail)}</div>
                    </div>
                `;
            })
            .join('');
    }

    /* ======================================================================
       AKSI API: ABSEN, UJI KOORDINAT SALAH, RESET
       ====================================================================== */
    async function submitCheckIn(overridePayload = null) {
        if (appState.isSubmitting) return;

        const employeeName = (dom.employeeNameInput.value || '').trim();
        if (!overridePayload && employeeName.length < 2) {
            showVerdict({
                isValid: false,
                headline: 'Nama Belum Diisi',
                detail: 'Silakan ketik nama karyawan minimal 2 huruf terlebih dahulu.',
            });
            dom.employeeNameInput.focus();
            return;
        }

        appState.isSubmitting = true;
        dom.btnCheckIn.disabled = true;
        dom.btnMobileCheckIn.disabled = true;
        if (dom.btnTestInvalidCoords) dom.btnTestInvalidCoords.disabled = true;

        const body = overridePayload || {
            employee_name: employeeName,
            latitude: appState.activeLat,
            longitude: appState.activeLng,
            location_label: appState.activeLocationLabel,
            client_reported_time: getSimulatedClientDate().toISOString(),
            client_clock_offset_minutes: appState.simulatedOffsetMinutes,
        };

        try {
            const res = await fetch(appState.endpoints.checkIn, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                },
                body: JSON.stringify(body),
            });

            const json = await res.json();

            if (json.state) {
                appState.data = json.state;
                if (json.state.clock?.server_epoch_ms) {
                    appState.serverOffsetMs = json.state.clock.server_epoch_ms - Date.now();
                }
                appState.lastHighlightId = json.attendance?.id ?? null;
                renderState();
                updateClocks();
            }

            if (Array.isArray(json.trace)) {
                json.trace.forEach((step) => appendSysLog(step, json.latency_ms ?? null));
            }

            const isValid = res.status === 201 && json.accepted === true;
            showVerdict({
                isValid,
                headline: isValid
                    ? 'Absen Berhasil (VALID)'
                    : json.code === 'VALIDATION_REJECTED'
                    ? 'Koordinat Tidak Valid Ditolak'
                    : 'Absen Ditolak — Lokasi di Luar Batas Kantor',
                detail: json.message || 'Permintaan selesai diproses.',
                rawPayload: json,
            });
        } catch (err) {
            appendSysLog({
                step: 'NETWORK_ERROR',
                status: 'FAIL',
                detail: `Koneksi gagal: ${err.message}`,
            });
            showVerdict({
                isValid: false,
                headline: 'Gagal Terhubung ke Server',
                detail: err.message,
            });
        } finally {
            appState.isSubmitting = false;
            dom.btnCheckIn.disabled = false;
            dom.btnMobileCheckIn.disabled = false;
            if (dom.btnTestInvalidCoords) dom.btnTestInvalidCoords.disabled = false;
        }
    }

    async function resetDemo() {
        if (appState.isSubmitting) return;

        dom.btnResetDemo.disabled = true;
        try {
            const res = await fetch(appState.endpoints.reset, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                },
            });
            const json = await res.json();

            if (json.state) {
                appState.data = json.state;
                appState.lastHighlightId = null;
                appState.auditFilter = 'ALL';
                dom.filterTabs.forEach((tab) => {
                    const active = tab.dataset.filter === 'ALL';
                    tab.classList.toggle('is-active', active);
                    tab.setAttribute('aria-selected', active ? 'true' : 'false');
                });
                dom.employeeNameInput.value = json.state.default_employee_name;
                setSimulatedOffset(0);
                selectPreset(json.state.presets[0]?.key || 'in_office', true);
                renderState();
            }

            if (Array.isArray(json.trace)) {
                json.trace.forEach((step) => appendSysLog(step, json.latency_ms ?? null));
            }

            showVerdict({
                isValid: true,
                headline: 'Data Demo Direset',
                detail: 'Seluruh riwayat dikembalikan ke data awal.',
            });
        } catch (err) {
            appendSysLog({
                step: 'RESET_ERROR',
                status: 'FAIL',
                detail: `Gagal reset: ${err.message}`,
            });
        } finally {
            dom.btnResetDemo.disabled = false;
        }
    }

    /* ======================================================================
       EVENTS & BOOT
       ====================================================================== */
    function bindEvents() {
        if (dom.presetRack) {
            dom.presetRack.addEventListener('click', (evt) => {
                const btn = evt.target.closest('.location-btn');
                if (!btn) return;
                selectPreset(btn.dataset.presetKey, true);
            });
        }

        dom.tamperBtns.forEach((btn) => {
            btn.addEventListener('click', () => {
                setSimulatedOffset(Number(btn.dataset.offset));
            });
        });

        dom.btnSyncClock.addEventListener('click', resyncServerClock);

        dom.checkInForm.addEventListener('submit', (evt) => {
            evt.preventDefault();
            submitCheckIn();
        });

        dom.btnMobileCheckIn.addEventListener('click', () => {
            submitCheckIn();
        });

        if (dom.btnTestInvalidCoords) {
            dom.btnTestInvalidCoords.addEventListener('click', () => {
                appendSysLog({
                    step: 'EDGE_CASE_DISPATCH',
                    status: 'WARN',
                    detail: 'Menguji koordinat tidak valid (lat: 95.1234567, lng: 210.5000000).',
                });

                submitCheckIn({
                    employee_name: (dom.employeeNameInput.value || 'Penguji').trim() || 'Penguji',
                    latitude: 95.1234567,
                    longitude: 210.5000000,
                    location_label: 'Koordinat Tidak Valid',
                    client_reported_time: getSimulatedClientDate().toISOString(),
                    client_clock_offset_minutes: appState.simulatedOffsetMinutes,
                });
            });
        }

        dom.btnResetDemo.addEventListener('click', resetDemo);

        dom.btnFocusOffice.addEventListener('click', () => {
            if (!mapCtx.map) return;
            const o = appState.data.office;
            mapCtx.map.flyTo([o.latitude, o.longitude], 17, { duration: 0.6 });
        });

        dom.btnFitVector.addEventListener('click', () => {
            if (!mapCtx.map) return;
            const o = appState.data.office;
            const bounds = window.L.latLngBounds([
                [o.latitude, o.longitude],
                [appState.activeLat, appState.activeLng],
            ]).pad(0.32);
            mapCtx.map.flyToBounds(bounds, { duration: 0.65, maxZoom: 17 });
        });

        dom.btnCloseVerdict.addEventListener('click', () => {
            dom.verdictBanner.hidden = true;
            dom.inspectorRawJson.hidden = true;
        });

        dom.btnToggleRawJson.addEventListener('click', () => {
            const willOpen = dom.inspectorRawJson.hidden;
            dom.inspectorRawJson.hidden = !willOpen;
            dom.btnToggleRawJson.setAttribute('aria-expanded', String(willOpen));
            dom.rawJsonBtnLabel.textContent = willOpen ? 'Tutup Detail' : 'Detail Teknis';
        });

        dom.filterTabs.forEach((tab) => {
            tab.addEventListener('click', () => {
                appState.auditFilter = tab.dataset.filter;
                dom.filterTabs.forEach((item) => {
                    const active = item === tab;
                    item.classList.toggle('is-active', active);
                    item.setAttribute('aria-selected', String(active));
                });
                renderAuditTable();
            });
        });

        const toggleSyslog = (forceState = null) => {
            const open = forceState !== null ? forceState : dom.syslogDrawer.hidden;
            dom.syslogDrawer.hidden = !open;
            dom.btnToggleSyslog.setAttribute('aria-expanded', String(open));
        };

        dom.btnToggleSyslog.addEventListener('click', () => toggleSyslog());
        dom.btnCloseSyslog.addEventListener('click', () => toggleSyslog(false));
        dom.btnClearSyslog.addEventListener('click', () => {
            appState.sysLogs = [];
            renderSysLogs();
        });
    }

    function boot() {
        bindEvents();
        updateClocks();
        setInterval(updateClocks, 1000);

        initMap();
        syncActiveCoordinateUI(false);
        renderState();

        const seedTraces = bootstrap.seedMeta?.trace || [];
        seedTraces.forEach((item) => appendSysLog(item));
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
