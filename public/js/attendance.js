(() => {
    'use strict';

    const bootstrap = window.__ATTENDANCE_BOOTSTRAP__;
    if (!bootstrap || !bootstrap.state) {
        return;
    }

    const I18N = window.__I18N__ || {};

    function t(key, params = {}) {
        let text = Object.prototype.hasOwnProperty.call(I18N, key) ? String(I18N[key]) : key;
        const keys = Object.keys(params).sort((a, b) => b.length - a.length);
        for (const k of keys) {
            text = text.split(`:${k}`).join(String(params[k] ?? ''));
        }
        return text;
    }

    const EARTH_RADIUS_M = 6371000;
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    const KEY_STORAGE_PREFIX = `geofield_e2ee_${bootstrap.state.sandbox_token}`;

    const appState = {
        data: bootstrap.state,
        endpoints: bootstrap.endpoints,
        // User's real-time GPS (or fallback anchor if GPS denied/unavailable)
        userLat: bootstrap.state.office.latitude,
        userLng: bootstrap.state.office.longitude,
        gpsAccuracy: null,
        gpsSource: 'FALLBACK_DEFAULT', // REALTIME_GPS | FALLBACK_DEFAULT | MAP_MANUAL
        // Simulated office preset relative to user's GPS
        activePresetKey: 'in_office',
        activeLocationLabel: bootstrap.state.presets[0]?.short_label || 'Kantor Dekat (~15m)',
        // Simulated clock tamper
        simulatedOffsetMinutes: 0,
        serverOffsetMs: (bootstrap.state.clock.server_epoch_ms || Date.now()) - Date.now(),
        // Timemark camera state
        mediaStream: null,
        capturedPhotoDataUrl: null,
        capturedPhotoSource: 'NONE', // LIVE_CAMERA | SIMULATED_SAMPLE | NONE
        // Zero-Knowledge E2EE keys (generated & kept ONLY inside browser; private key never touches server)
        e2eeSupported: Boolean(window.crypto && window.crypto.subtle),
        hrdPublicKey: null,
        hrdPrivateKey: null,
        hrdUnlocked: false,
        // UI state
        auditFilter: 'ALL',
        lastHighlightId: null,
        isSubmitting: false,
        sysLogs: [],
    };

    const dom = {
        sandboxTokenCode: document.getElementById('sandboxTokenCode'),
        btnResetDemo: document.getElementById('btnResetDemo'),
        btnPurgeNow: document.getElementById('btnPurgeNow'),
        btnSyncClock: document.getElementById('btnSyncClock'),

        gpsStatusBox: document.getElementById('gpsStatusBox'),
        gpsStatusTitle: document.getElementById('gpsStatusTitle'),
        gpsStatusCoords: document.getElementById('gpsStatusCoords'),
        btnRequestGps: document.getElementById('btnRequestGps'),

        presetRack: document.getElementById('presetRack'),
        activeLatReadout: document.getElementById('activeLatReadout'),
        activeLngReadout: document.getElementById('activeLngReadout'),
        activeLocationTag: document.getElementById('activeLocationTag'),

        cameraStage: document.getElementById('cameraStage'),
        cameraVideo: document.getElementById('cameraVideo'),
        photoPreviewImg: document.getElementById('photoPreviewImg'),
        cameraPlaceholder: document.getElementById('cameraPlaceholder'),
        btnToggleCamera: document.getElementById('btnToggleCamera'),
        btnCaptureLive: document.getElementById('btnCaptureLive'),
        btnSamplePhoto: document.getElementById('btnSamplePhoto'),
        photoReadyBar: document.getElementById('photoReadyBar'),
        photoReadyMeta: document.getElementById('photoReadyMeta'),
        btnRetakePhoto: document.getElementById('btnRetakePhoto'),
        timemarkCanvas: document.getElementById('timemarkCanvas'),

        serverClockDisplay: document.getElementById('serverClockDisplay'),
        serverClockDate: document.getElementById('serverClockDate'),
        clientClockCard: document.getElementById('clientClockCard'),
        clientClockLabel: document.getElementById('clientClockLabel'),
        clientClockDisplay: document.getElementById('clientClockDisplay'),
        clientClockSub: document.getElementById('clientClockSub'),
        tamperWarningBanner: document.getElementById('tamperWarningBanner'),
        tamperWarningText: document.getElementById('tamperWarningText'),
        tamperBtns: Array.from(document.querySelectorAll('.tamper-btn')),

        checkInForm: document.getElementById('checkInForm'),
        employeeNameInput: document.getElementById('employeeNameInput'),
        nameValidationError: document.getElementById('nameValidationError'),
        quotaHintBox: document.getElementById('quotaHintBox'),
        btnCheckIn: document.getElementById('btnCheckIn'),
        btnCheckInLabel: document.getElementById('btnCheckInLabel'),
        btnTestInvalidCoords: document.getElementById('btnTestInvalidCoords'),

        officeNameHeading: document.getElementById('officeNameHeading'),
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
        btnFocusUser: document.getElementById('btnFocusUser'),
        btnFitVector: document.getElementById('btnFitVector'),

        teleDistance: document.getElementById('teleDistance'),
        teleDelta: document.getElementById('teleDelta'),
        telePrediction: document.getElementById('telePrediction'),

        hrdVaultBar: document.getElementById('hrdVaultBar'),
        hrdRoleBadge: document.getElementById('hrdRoleBadge'),
        hrdVaultText: document.getElementById('hrdVaultText'),
        hrdUnlockForm: document.getElementById('hrdUnlockForm'),
        hrdPinInput: document.getElementById('hrdPinInput'),
        btnUnlockHrd: document.getElementById('btnUnlockHrd'),
        hrdUnlockedControls: document.getElementById('hrdUnlockedControls'),
        btnLockHrd: document.getElementById('btnLockHrd'),

        filterTabs: Array.from(document.querySelectorAll('.filter-tab')),
        auditTableBody: document.getElementById('auditTableBody'),
        auditEmptyState: document.getElementById('auditEmptyState'),

        vaultModal: document.getElementById('vaultModal'),
        vaultModalBackdrop: document.getElementById('vaultModalBackdrop'),
        vaultModalTitle: document.getElementById('vaultModalTitle'),
        vaultModalBody: document.getElementById('vaultModalBody'),
        btnCloseVaultModal: document.getElementById('btnCloseVaultModal'),

        resultModal: document.getElementById('resultModal'),
        resultModalBackdrop: document.getElementById('resultModalBackdrop'),
        resultModalCard: document.getElementById('resultModalCard'),
        resultModalIcon: document.getElementById('resultModalIcon'),
        resultModalBadge: document.getElementById('resultModalBadge'),
        resultModalTitle: document.getElementById('resultModalTitle'),
        resultModalMsg: document.getElementById('resultModalMsg'),
        resultModalMeta: document.getElementById('resultModalMeta'),
        btnResultScrollAudit: document.getElementById('btnResultScrollAudit'),
        btnCloseResultModal: document.getElementById('btnCloseResultModal'),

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
        userMarker: null,
        vectorLine: null,
    };

    /* ======================================================================
       UTILITIES & GEODESY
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
        if (meters >= 1000) return `${(meters / 1000).toFixed(2)} ${t('unit_km')}`;
        return `${Math.round(meters)} ${t('unit_meter')}`;
    }

    function formatExactDistance(meters) {
        if (meters >= 1000) return `${(meters / 1000).toFixed(2)} ${t('unit_km')}`;
        return `${meters.toFixed(1)} ${t('unit_meter')}`;
    }

    function formatCountdown(seconds) {
        const s = Math.max(0, Math.floor(seconds));
        const mins = Math.floor(s / 60);
        const rem = s % 60;
        return `${String(mins).padStart(2, '0')}:${String(rem).padStart(2, '0')}`;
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

    function formatClockDate(dateObj, timeZone) {
        try {
            return new Intl.DateTimeFormat(t('date_locale'), {
                day: '2-digit',
                month: 'short',
                year: 'numeric',
                timeZone,
            }).format(dateObj);
        } catch {
            return dateObj.toDateString();
        }
    }

    function getAuthoritativeServerDate() {
        return new Date(Date.now() + appState.serverOffsetMs);
    }

    function getSimulatedClientDate() {
        return new Date(Date.now() + appState.simulatedOffsetMinutes * 60 * 1000);
    }

    function bytesToBase64(bytes) {
        let binary = '';
        const chunk = 0x8000;
        for (let i = 0; i < bytes.length; i += chunk) {
            binary += String.fromCharCode(...bytes.subarray(i, i + chunk));
        }
        return btoa(binary);
    }

    function base64ToBytes(b64) {
        const binary = atob(b64);
        const bytes = new Uint8Array(binary.length);
        for (let i = 0; i < binary.length; i++) {
            bytes[i] = binary.charCodeAt(i);
        }
        return bytes;
    }

    async function sha256Hex(textOrBytes) {
        const bytes = typeof textOrBytes === 'string' ? new TextEncoder().encode(textOrBytes) : textOrBytes;
        const hashBuffer = await window.crypto.subtle.digest('SHA-256', bytes);
        return Array.from(new Uint8Array(hashBuffer))
            .map((b) => b.toString(16).padStart(2, '0'))
            .join('');
    }

    /* ======================================================================
       ZERO-KNOWLEDGE E2EE (RSA-OAEP 2048 + AES-256-GCM IN BROWSER ONLY)
       ====================================================================== */
    async function initE2eeKeypair() {
        if (!appState.e2eeSupported) {
            appendSysLog({
                step: 'E2EE_UNAVAILABLE',
                status: 'WARN',
                detail: t('e2ee_unavailable'),
            });
            return;
        }

        try {
            const cachedPub = sessionStorage.getItem(`${KEY_STORAGE_PREFIX}_pub`);
            const cachedPriv = sessionStorage.getItem(`${KEY_STORAGE_PREFIX}_priv`);

            if (cachedPub && cachedPriv) {
                appState.hrdPublicKey = await window.crypto.subtle.importKey(
                    'jwk',
                    JSON.parse(cachedPub),
                    { name: 'RSA-OAEP', hash: 'SHA-256' },
                    true,
                    ['encrypt']
                );
                appState.hrdPrivateKey = await window.crypto.subtle.importKey(
                    'jwk',
                    JSON.parse(cachedPriv),
                    { name: 'RSA-OAEP', hash: 'SHA-256' },
                    true,
                    ['decrypt']
                );
            } else {
                const pair = await window.crypto.subtle.generateKey(
                    {
                        name: 'RSA-OAEP',
                        modulusLength: 2048,
                        publicExponent: new Uint8Array([1, 0, 1]),
                        hash: 'SHA-256',
                    },
                    true,
                    ['encrypt', 'decrypt']
                );
                appState.hrdPublicKey = pair.publicKey;
                appState.hrdPrivateKey = pair.privateKey;

                const pubJwk = await window.crypto.subtle.exportKey('jwk', pair.publicKey);
                const privJwk = await window.crypto.subtle.exportKey('jwk', pair.privateKey);
                sessionStorage.setItem(`${KEY_STORAGE_PREFIX}_pub`, JSON.stringify(pubJwk));
                sessionStorage.setItem(`${KEY_STORAGE_PREFIX}_priv`, JSON.stringify(privJwk));
            }

            appendSysLog({
                step: 'E2EE_KEYPAIR_READY',
                status: 'OK',
                detail: t('e2ee_ready'),
            });
        } catch (err) {
            appendSysLog({
                step: 'E2EE_INIT_ERROR',
                status: 'FAIL',
                detail: t('e2ee_init_error', { err: err.message }),
            });
        }
    }

    async function encryptTimemarkEnvelope(photoDataUrl) {
        if (!appState.e2eeSupported || !appState.hrdPublicKey) {
            return null;
        }

        const payloadObj = {
            photo_data_url: photoDataUrl,
            employee_name: (dom.employeeNameInput.value || '').trim(),
            captured_server_time: dom.serverClockDisplay.textContent,
            gps_source: appState.gpsSource,
            user_coords: `${appState.userLat.toFixed(7)}, ${appState.userLng.toFixed(7)}`,
        };

        const plaintextBytes = new TextEncoder().encode(JSON.stringify(payloadObj));
        const photoSha256 = await sha256Hex(photoDataUrl);

        // 1. Fresh one-time AES-256-GCM symmetric key + 12-byte IV
        const aesKey = await window.crypto.subtle.generateKey(
            { name: 'AES-GCM', length: 256 },
            true,
            ['encrypt', 'decrypt']
        );
        const iv = window.crypto.getRandomValues(new Uint8Array(12));

        // 2. Encrypt payload with AES-256-GCM
        const cipherBuffer = await window.crypto.subtle.encrypt(
            { name: 'AES-GCM', iv },
            aesKey,
            plaintextBytes
        );

        // 3. Wrap raw AES key with HRD RSA-OAEP Public Key
        const rawAesKey = await window.crypto.subtle.exportKey('raw', aesKey);
        const wrappedKeyBuffer = await window.crypto.subtle.encrypt(
            { name: 'RSA-OAEP' },
            appState.hrdPublicKey,
            rawAesKey
        );

        return {
            encrypted_payload_b64: bytesToBase64(new Uint8Array(cipherBuffer)),
            wrapped_key_b64: bytesToBase64(new Uint8Array(wrappedKeyBuffer)),
            encryption_iv_b64: bytesToBase64(iv),
            encryption_alg: 'RSA-OAEP-2048+AES-256-GCM',
            photo_sha256: photoSha256,
        };
    }

    async function decryptTimemarkEnvelope(blobPayload) {
        if (!appState.hrdUnlocked || !appState.hrdPrivateKey) {
            throw new Error(t('hrd_not_unlocked'));
        }

        const wrappedKeyBytes = base64ToBytes(blobPayload.wrapped_key);
        const ivBytes = base64ToBytes(blobPayload.encryption_iv);
        const cipherBytes = base64ToBytes(blobPayload.ciphertext_b64);

        const rawAesKey = await window.crypto.subtle.decrypt(
            { name: 'RSA-OAEP' },
            appState.hrdPrivateKey,
            wrappedKeyBytes
        );

        const aesKey = await window.crypto.subtle.importKey(
            'raw',
            rawAesKey,
            { name: 'AES-GCM' },
            false,
            ['decrypt']
        );

        const plainBuffer = await window.crypto.subtle.decrypt(
            { name: 'AES-GCM', iv: ivBytes },
            aesKey,
            cipherBytes
        );

        const decoded = JSON.parse(new TextDecoder().decode(plainBuffer));
        const recomputedSha = await sha256Hex(decoded.photo_data_url || '');

        return {
            ...decoded,
            sha256_verified: Boolean(blobPayload.photo_sha256 && recomputedSha === blobPayload.photo_sha256),
            recomputed_sha256: recomputedSha,
        };
    }

    /* ======================================================================
       REAL-TIME GPS DETECTION + SIMULATED OFFICE DISTANCE SYNC
       ====================================================================== */
    function setGpsUi(mode, title, coordsText) {
        dom.gpsStatusBox.classList.toggle('is-live', mode === 'REALTIME_GPS');
        dom.gpsStatusBox.classList.toggle('is-fallback', mode !== 'REALTIME_GPS');
        dom.gpsStatusTitle.textContent = title;
        dom.gpsStatusCoords.textContent = coordsText;
    }

    function requestRealTimeGps() {
        if (!navigator.geolocation) {
            useFallbackLocation(t('gps_unsupported'));
            return;
        }

        setGpsUi('LOADING', t('gps_searching_title'), t('gps_searching_sub'));

        navigator.geolocation.getCurrentPosition(
            (pos) => {
                appState.userLat = Number(pos.coords.latitude.toFixed(7));
                appState.userLng = Number(pos.coords.longitude.toFixed(7));
                appState.gpsAccuracy = Math.round(pos.coords.accuracy || 0);
                appState.gpsSource = 'REALTIME_GPS';

                setGpsUi(
                    'REALTIME_GPS',
                    t('gps_live_title', { acc: appState.gpsAccuracy }),
                    `${appState.userLat.toFixed(6)}, ${appState.userLng.toFixed(6)}`
                );

                appendSysLog({
                    step: 'REALTIME_GPS_LOCK',
                    status: 'OK',
                    detail: t('gps_live_log', {
                        lat: appState.userLat.toFixed(7),
                        lng: appState.userLng.toFixed(7),
                        acc: appState.gpsAccuracy,
                    }),
                });

                syncSimulatedOffice(appState.activePresetKey, true);
            },
            (err) => {
                const reason =
                    err.code === 1
                        ? t('gps_denied')
                        : t('gps_inactive');
                useFallbackLocation(reason);
            },
            {
                enableHighAccuracy: true,
                timeout: 8000,
                maximumAge: 15000,
            }
        );
    }

    function useFallbackLocation(reasonText) {
        appState.userLat = -5.1476650;
        appState.userLng = 119.4327310;
        appState.gpsAccuracy = null;
        appState.gpsSource = 'FALLBACK_DEFAULT';

        setGpsUi(
            'FALLBACK_DEFAULT',
            reasonText,
            `${appState.userLat.toFixed(6)}, ${appState.userLng.toFixed(6)} · ${t('gps_click_map')}`
        );

        appendSysLog({
            step: 'GPS_FALLBACK_ACTIVE',
            status: 'WARN',
            detail: t('gps_fallback_log', { reason: reasonText }),
        });

        syncSimulatedOffice(appState.activePresetKey, true);
    }

    async function syncSimulatedOffice(presetKey, shouldAnimate = true) {
        appState.activePresetKey = presetKey;
        const preset = appState.data.presets.find((p) => p.key === presetKey);
        if (preset) {
            appState.activeLocationLabel = preset.short_label;
        }

        try {
            const res = await fetch(appState.endpoints.syncOffice, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                },
                body: JSON.stringify({
                    anchor_lat: appState.userLat,
                    anchor_lng: appState.userLng,
                    preset_key: presetKey,
                }),
            });

            const json = await res.json();
            if (res.ok && json.office) {
                appState.data.office = {
                    ...appState.data.office,
                    ...json.office,
                };
                if (Array.isArray(json.trace)) {
                    json.trace.forEach((entry) => appendSysLog(entry, json.latency_ms));
                }
            }
        } catch (err) {
            appendSysLog({
                step: 'OFFICE_SYNC_ERROR',
                status: 'FAIL',
                detail: t('office_sync_error', { err: err.message }),
            });
        }

        syncActiveUi(shouldAnimate);
    }

    /* ======================================================================
       VALIDASI NAMA SEBELUM FOTO & ABSEN
       ====================================================================== */
    function clearNameValidationError() {
        dom.employeeNameInput.classList.remove('is-invalid');
        dom.employeeNameInput.removeAttribute('aria-invalid');
        if (dom.nameValidationError) {
            dom.nameValidationError.hidden = true;
        }
    }

    function validateEmployeeName(contextAction = t('name_action_photo')) {
        const name = (dom.employeeNameInput.value || '').trim();
        if (name.length >= 2) {
            clearNameValidationError();
            return true;
        }

        const msg =
            name.length === 0
                ? t('name_required_empty', { action: contextAction })
                : t('name_required_min', { action: contextAction });

        dom.employeeNameInput.classList.add('is-invalid');
        dom.employeeNameInput.setAttribute('aria-invalid', 'true');
        if (dom.nameValidationError) {
            dom.nameValidationError.textContent = msg;
            dom.nameValidationError.hidden = false;
        }
        dom.employeeNameInput.scrollIntoView({ behavior: 'smooth', block: 'center' });
        dom.employeeNameInput.focus();

        appendSysLog({
            step: 'NAME_REQUIRED_GUARD',
            status: 'WARN',
            detail: msg,
        });

        return false;
    }

    /* ======================================================================
       TIMEMARK CAMERA & WATERMARK RENDERER (AUTO-STRIP EXIF VIA CANVAS)
       ====================================================================== */
    function stopCameraStream() {
        if (appState.mediaStream) {
            appState.mediaStream.getTracks().forEach((track) => track.stop());
            appState.mediaStream = null;
        }
        dom.cameraVideo.srcObject = null;
        dom.cameraVideo.hidden = true;
        dom.btnCaptureLive.hidden = true;
        dom.btnToggleCamera.hidden = false;
        dom.btnToggleCamera.textContent = t('btn_open_camera');
    }

    async function openLiveCamera() {
        if (!validateEmployeeName(t('name_action_camera'))) {
            return;
        }

        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
            showVerdict({
                isValid: false,
                headline: t('cam_unavailable_headline'),
                detail: t('cam_unavailable_detail'),
            });
            return;
        }

        try {
            stopCameraStream();
            const stream = await navigator.mediaDevices.getUserMedia({
                video: { facingMode: 'user', width: { ideal: 960 }, height: { ideal: 720 } },
                audio: false,
            });
            appState.mediaStream = stream;
            dom.cameraVideo.srcObject = stream;
            dom.cameraVideo.hidden = false;
            dom.photoPreviewImg.hidden = true;
            dom.cameraPlaceholder.hidden = true;
            dom.cameraStage.classList.add('has-media');
            dom.btnToggleCamera.hidden = true;
            dom.btnCaptureLive.hidden = false;

            appendSysLog({
                step: 'LIVE_CAMERA_READY',
                status: 'OK',
                detail: t('cam_ready_log'),
            });
        } catch (err) {
            showVerdict({
                isValid: false,
                headline: t('cam_denied_headline'),
                detail: t('cam_denied_detail'),
            });
        }
    }

    function drawTimemarkWatermark(ctx, width, height, sourceLabel) {
        const office = appState.data.office;
        const distance = haversineMeters(office.latitude, office.longitude, appState.userLat, appState.userLng);
        const isInside = distance <= office.radius_meters;
        const tz = appState.data.clock.timezone || 'Asia/Makassar';
        const tzLabel = appState.data.clock.timezone_label || 'WITA';
        const serverNow = getAuthoritativeServerDate();
        const serverTimeStr = formatClockTime(serverNow, tz);
        const serverDateStr = formatClockDate(serverNow, tz);
        const empName = (dom.employeeNameInput.value || appState.data.default_employee_name).trim();
        const ttl = appState.data.photo_ttl_minutes || 10;

        // Top Timemark Strip
        ctx.fillStyle = 'rgba(15, 23, 42, 0.84)';
        ctx.fillRect(0, 0, width, 46);

        ctx.fillStyle = isInside ? '#0F766E' : '#EA580C';
        ctx.fillRect(width - 178, 8, 166, 30);

        ctx.fillStyle = '#FFFFFF';
        ctx.font = '700 15px "JetBrains Mono", monospace';
        ctx.fillText(t('wm_header_left'), 16, 28);

        ctx.font = '700 14px "JetBrains Mono", monospace';
        ctx.fillText(isInside ? t('wm_in_zone') : t('wm_out_zone'), width - 160, 28);

        // Bottom Timemark Detail Bar (like Timemark Field Camera)
        const barH = appState.simulatedOffsetMinutes !== 0 ? 154 : 128;
        const barY = height - barH;
        ctx.fillStyle = 'rgba(15, 23, 42, 0.88)';
        ctx.fillRect(0, barY, width, barH);

        // Orange/Green accent left vertical rule
        ctx.fillStyle = isInside ? '#14B8A6' : '#EA580C';
        ctx.fillRect(0, barY, 8, barH);

        // Large Authoritative Server Time (Anti-Tamper!)
        ctx.fillStyle = '#5EEAD4';
        ctx.font = '700 32px "JetBrains Mono", monospace';
        ctx.fillText(`${serverTimeStr}`, 22, barY + 42);

        ctx.fillStyle = '#F8FAFC';
        ctx.font = '600 16px "Space Grotesk", sans-serif';
        ctx.fillText(`${serverDateStr} · ${tzLabel} (${t('wm_official_clock')})`, 196, barY + 38);

        // Employee & Distance
        ctx.fillStyle = '#FFFFFF';
        ctx.font = '700 18px "Space Grotesk", sans-serif';
        ctx.fillText(`${t('wm_name_prefix')} ${empName}`, 22, barY + 74);

        ctx.fillStyle = isInside ? '#99F6E4' : '#FDBA74';
        ctx.font = '700 17px "JetBrains Mono", monospace';
        ctx.fillText(
            t('wm_distance_line', { dist: formatExactDistance(distance), radius: office.radius_meters }),
            22,
            barY + 100
        );

        // Coordinates + Source
        ctx.fillStyle = '#CBD5E1';
        ctx.font = '500 13px "JetBrains Mono", monospace';
        ctx.fillText(
            `GPS: ${appState.userLat.toFixed(7)}, ${appState.userLng.toFixed(7)} · ${sourceLabel} · ${t('wm_auto_purge', { ttl })}`,
            22,
            barY + 120
        );

        // If user simulated browser clock tamper, stamp proof right onto the photo!
        if (appState.simulatedOffsetMinutes !== 0) {
            const hrs = appState.simulatedOffsetMinutes / 60;
            const hrsSigned = `${hrs > 0 ? '+' : ''}${hrs}`;
            ctx.fillStyle = '#EA580C';
            ctx.fillRect(22, barY + 128, width - 44, 20);
            ctx.fillStyle = '#FFFFFF';
            ctx.font = '700 12px "JetBrains Mono", monospace';
            ctx.fillText(
                t('wm_tamper_banner', { hours: hrsSigned }),
                30,
                barY + 142
            );
        }
    }

    function finalizeTimemarkCapture(sourceType) {
        const canvas = dom.timemarkCanvas;
        const dataUrl = canvas.toDataURL('image/jpeg', 0.78);
        appState.capturedPhotoDataUrl = dataUrl;
        appState.capturedPhotoSource = sourceType;

        stopCameraStream();
        dom.photoPreviewImg.src = dataUrl;
        dom.photoPreviewImg.hidden = false;
        dom.cameraPlaceholder.hidden = true;
        dom.cameraStage.classList.add('has-media');
        dom.photoReadyBar.hidden = false;

        const kb = Math.round((dataUrl.length * 3) / 4 / 1024);
        dom.photoReadyMeta.textContent = t('photo_ready_meta', { kb });

        appendSysLog({
            step: 'TIMEMARK_RENDERED',
            status: 'OK',
            detail: t('timemark_rendered_log', { source: sourceType, kb }),
        });
    }

    function captureFromLiveVideo() {
        if (!validateEmployeeName(t('name_action_capture'))) {
            return;
        }

        const video = dom.cameraVideo;
        const canvas = dom.timemarkCanvas;
        const ctx = canvas.getContext('2d');
        const w = canvas.width;
        const h = canvas.height;

        ctx.fillStyle = '#0F172A';
        ctx.fillRect(0, 0, w, h);

        if (video.videoWidth > 0 && video.videoHeight > 0) {
            const scale = Math.max(w / video.videoWidth, h / video.videoHeight);
            const dw = video.videoWidth * scale;
            const dh = video.videoHeight * scale;
            ctx.drawImage(video, (w - dw) / 2, (h - dh) / 2, dw, dh);
        }

        drawTimemarkWatermark(ctx, w, h, t('wm_source_live'));
        finalizeTimemarkCapture('LIVE_CAMERA');
    }

    function generateSampleTimemarkPhoto() {
        if (!validateEmployeeName(t('name_action_sample'))) {
            return;
        }

        stopCameraStream();
        const canvas = dom.timemarkCanvas;
        const ctx = canvas.getContext('2d');
        const w = canvas.width;
        const h = canvas.height;

        // Topographic Field Survey styled sample photo background
        const grad = ctx.createLinearGradient(0, 0, w, h);
        grad.addColorStop(0, '#263449');
        grad.addColorStop(1, '#1E293B');
        ctx.fillStyle = grad;
        ctx.fillRect(0, 0, w, h);

        // Topographic rings motif
        ctx.strokeStyle = 'rgba(20, 184, 166, 0.22)';
        ctx.lineWidth = 2;
        for (let r = 55; r <= 240; r += 42) {
            ctx.beginPath();
            ctx.arc(w / 2, h / 2 - 42, r, 0, Math.PI * 2);
            ctx.stroke();
        }

        // Crosshair
        ctx.strokeStyle = 'rgba(234, 88, 12, 0.55)';
        ctx.setLineDash([7, 5]);
        ctx.beginPath();
        ctx.moveTo(w / 2, 66);
        ctx.lineTo(w / 2, h - 165);
        ctx.moveTo(140, h / 2 - 42);
        ctx.lineTo(w - 140, h / 2 - 42);
        ctx.stroke();
        ctx.setLineDash([]);

        // Center silhouette badge
        ctx.fillStyle = '#0F172A';
        ctx.beginPath();
        ctx.arc(w / 2, h / 2 - 42, 54, 0, Math.PI * 2);
        ctx.fill();
        ctx.strokeStyle = '#5EEAD4';
        ctx.lineWidth = 3;
        ctx.stroke();

        ctx.fillStyle = '#FFFFFF';
        ctx.font = '700 26px "Space Grotesk", sans-serif';
        ctx.textAlign = 'center';
        const initials = ((dom.employeeNameInput.value || 'RM').trim().match(/\b\w/g) || ['R', 'M'])
            .slice(0, 2)
            .join('')
            .toUpperCase();
        ctx.fillText(initials, w / 2, h / 2 - 33);

        ctx.fillStyle = '#CBD5E1';
        ctx.font = '600 15px "Space Grotesk", sans-serif';
        ctx.fillText(t('wm_sample_banner'), w / 2, h / 2 + 42);
        ctx.textAlign = 'left';

        drawTimemarkWatermark(ctx, w, h, t('wm_source_sample'));
        finalizeTimemarkCapture('SIMULATED_SAMPLE');
    }

    function clearCapturedPhoto() {
        stopCameraStream();
        appState.capturedPhotoDataUrl = null;
        appState.capturedPhotoSource = 'NONE';
        dom.photoPreviewImg.hidden = true;
        dom.photoPreviewImg.src = '';
        dom.cameraPlaceholder.hidden = false;
        dom.cameraStage.classList.remove('has-media');
        dom.photoReadyBar.hidden = true;
    }

    /* ======================================================================
       CLOCKS & LIVE 10-MINUTE EXPIRY COUNTDOWNS
       ====================================================================== */
    function updateClocksAndTimers() {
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
            const hours = `${sign}${offset / 60}`;
            dom.clientClockCard.classList.add('is-tampered');
            dom.clientClockLabel.textContent = t('client_clock_tampered_label');
            dom.clientClockSub.textContent = t('client_clock_shifted_sub', { hours });
            dom.tamperWarningBanner.hidden = false;
            dom.tamperWarningText.textContent = t('tamper_warning_text', {
                hours,
                client: dom.clientClockDisplay.textContent,
                server: dom.serverClockDisplay.textContent,
            });
        } else {
            dom.clientClockCard.classList.remove('is-tampered');
            dom.clientClockLabel.textContent = t('client_clock_label');
            dom.clientClockSub.textContent = t('client_clock_normal_sub');
            dom.tamperWarningBanner.hidden = true;
        }

        // Update all visible 10-minute photo TTL countdown chips
        const serverNowMs = serverDate.getTime();
        document.querySelectorAll('[data-expires-epoch]').forEach((el) => {
            const expMs = Number(el.dataset.expiresEpoch);
            const remSec = Math.max(0, Math.floor((expMs - serverNowMs) / 1000));
            if (remSec <= 0) {
                el.textContent = t('ttl_expired');
                el.classList.add('ttl-chip--purged');
            } else {
                el.textContent = t('ttl_countdown', { time: formatCountdown(remSec) });
            }
        });
    }

    function setSimulatedOffset(minutes) {
        appState.simulatedOffsetMinutes = minutes;
        dom.tamperBtns.forEach((btn) => {
            btn.classList.toggle('is-active', Number(btn.dataset.offset) === minutes);
        });
        updateClocksAndTimers();
    }

    async function resyncServerClock() {
        try {
            dom.btnSyncClock.disabled = true;
            const res = await fetch(appState.endpoints.serverTime, { headers: { Accept: 'application/json' } });
            const json = await res.json();
            if (json.clock?.server_epoch_ms) {
                appState.serverOffsetMs = json.clock.server_epoch_ms - Date.now();
                appState.data.clock = json.clock;
                updateClocksAndTimers();
                if (Array.isArray(json.trace)) {
                    json.trace.forEach((e) => appendSysLog(e, json.latency_ms));
                }
            }
        } finally {
            dom.btnSyncClock.disabled = false;
        }
    }

    /* ======================================================================
       INTERACTIVE LEAFLET MAP (USER REAL-TIME PIN + MOVING SIMULATED OFFICE)
       ====================================================================== */
    function createOfficeIcon() {
        return window.L.divIcon({
            className: 'geofield-office-marker',
            html: `<div style="width:32px;height:32px;border-radius:8px;background:#1E293B;border:2.5px solid #EA580C;display:grid;place-items:center;color:#FFFFFF;font-family:JetBrains Mono,monospace;font-size:11px;font-weight:700;box-shadow:0 4px 12px rgba(15,23,42,0.45);">${escapeHtml(t('map_office_badge'))}</div>`,
            iconSize: [32, 32],
            iconAnchor: [16, 16],
        });
    }

    function createUserIcon(isInside) {
        const bg = isInside ? '#0F766E' : '#EA580C';
        const ring = isInside ? 'rgba(15, 118, 110, 0.32)' : 'rgba(234, 88, 12, 0.34)';
        return window.L.divIcon({
            className: 'geofield-user-marker',
            html: `<div style="width:28px;height:28px;border-radius:50%;background:${bg};border:3px solid #FFFFFF;box-shadow:0 0 0 6px ${ring}, 0 4px 12px rgba(15,23,42,0.38);display:grid;place-items:center;">
                <div style="width:7px;height:7px;border-radius:50%;background:#FFFFFF;"></div>
            </div>`,
            iconSize: [28, 28],
            iconAnchor: [14, 14],
        });
    }

    function buildTooltipText(distance, radius) {
        return distance <= radius
            ? t('map_tooltip_valid', { dist: formatHumanDistance(distance) })
            : t('map_tooltip_outside', { dist: formatHumanDistance(distance) });
    }

    function initMap() {
        if (!dom.perimeterMap || typeof window.L === 'undefined') {
            if (dom.perimeterMap) {
                dom.perimeterMap.innerHTML =
                    `<div style="height:100%;display:grid;place-items:center;padding:24px;text-align:center;">${escapeHtml(t('map_offline'))}</div>`;
            }
            return;
        }

        const office = appState.data.office;
        const officePos = [office.latitude, office.longitude];
        const userPos = [appState.userLat, appState.userLng];
        const dist = haversineMeters(office.latitude, office.longitude, appState.userLat, appState.userLng);
        const isInside = dist <= office.radius_meters;

        const map = window.L.map(dom.perimeterMap, {
            center: userPos,
            zoom: 17,
            zoomControl: true,
            scrollWheelZoom: false,
        });

        window.L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '&copy; OpenStreetMap',
        }).addTo(map);

        const radiusCircle = window.L.circle(officePos, {
            radius: office.radius_meters,
            color: '#EA580C',
            weight: 3,
            dashArray: '8, 6',
            fillColor: '#EA580C',
            fillOpacity: 0.12,
        }).addTo(map);

        const officeMarker = window.L.marker(officePos, {
            icon: createOfficeIcon(),
            title: t('map_office_title'),
        })
            .addTo(map)
            .bindPopup(t('map_office_popup', { radius: office.radius_meters }));

        const vectorLine = window.L.polyline([officePos, userPos], {
            color: isInside ? '#0F766E' : '#EA580C',
            weight: 3,
            dashArray: '6, 6',
            opacity: 0.9,
        }).addTo(map);

        const userMarker = window.L.marker(userPos, {
            icon: createUserIcon(isInside),
            draggable: true,
            title: t('map_user_title'),
        }).addTo(map);

        userMarker.bindTooltip(buildTooltipText(dist, office.radius_meters), {
            permanent: true,
            direction: 'top',
            offset: [0, -16],
            className: `distance-vector-tooltip ${isInside ? 'is-valid' : ''}`,
        });

        userMarker.on('dragend', () => {
            const pos = userMarker.getLatLng();
            setManualUserPosition(pos.lat, pos.lng);
        });

        map.on('click', (evt) => {
            setManualUserPosition(evt.latlng.lat, evt.latlng.lng);
        });

        mapCtx.map = map;
        mapCtx.officeMarker = officeMarker;
        mapCtx.radiusCircle = radiusCircle;
        mapCtx.userMarker = userMarker;
        mapCtx.vectorLine = vectorLine;

        let resizeTimer = null;
        window.addEventListener('resize', () => {
            clearTimeout(resizeTimer);
            resizeTimer = setTimeout(() => {
                if (mapCtx.map) mapCtx.map.invalidateSize();
            }, 150);
        });
    }

    function setManualUserPosition(lat, lng) {
        appState.userLat = Number(lat.toFixed(7));
        appState.userLng = Number(lng.toFixed(7));
        appState.gpsSource = 'MAP_MANUAL';
        setGpsUi(
            'MAP_MANUAL',
            t('gps_manual_title'),
            `${appState.userLat.toFixed(6)}, ${appState.userLng.toFixed(6)}`
        );
        syncActiveUi(false);
    }

    function updateMapVisuals(shouldAnimate = true) {
        if (!mapCtx.map || !mapCtx.officeMarker || !mapCtx.radiusCircle || !mapCtx.userMarker) {
            return;
        }

        const office = appState.data.office;
        const officeLatLng = [office.latitude, office.longitude];
        const userLatLng = [appState.userLat, appState.userLng];
        const distance = haversineMeters(office.latitude, office.longitude, appState.userLat, appState.userLng);
        const isInside = distance <= office.radius_meters;

        mapCtx.officeMarker.setLatLng(officeLatLng);
        mapCtx.radiusCircle.setLatLng(officeLatLng);
        mapCtx.userMarker.setLatLng(userLatLng);
        mapCtx.userMarker.setIcon(createUserIcon(isInside));

        mapCtx.vectorLine.setLatLngs([officeLatLng, userLatLng]);
        mapCtx.vectorLine.setStyle({ color: isInside ? '#0F766E' : '#EA580C' });

        mapCtx.userMarker.unbindTooltip();
        mapCtx.userMarker.bindTooltip(buildTooltipText(distance, office.radius_meters), {
            permanent: true,
            direction: 'top',
            offset: [0, -16],
            className: `distance-vector-tooltip ${isInside ? 'is-valid' : ''}`,
        });

        if (shouldAnimate) {
            if (distance <= 260) {
                mapCtx.map.flyTo(userLatLng, 17, { duration: 0.65 });
            } else {
                const bounds = window.L.latLngBounds([officeLatLng, userLatLng]).pad(0.28);
                mapCtx.map.flyToBounds(bounds, { duration: 0.75, maxZoom: 15 });
            }
        }
    }

    function syncActiveUi(shouldAnimateMap = true) {
        const office = appState.data.office;
        const distance = haversineMeters(office.latitude, office.longitude, appState.userLat, appState.userLng);
        const radius = office.radius_meters;
        const isInside = distance <= radius;
        const excess = Math.max(0, distance - radius);

        if (dom.presetRack) {
            dom.presetRack.querySelectorAll('.location-btn').forEach((btn) => {
                const active = btn.dataset.presetKey === appState.activePresetKey;
                btn.classList.toggle('is-active', active);
                btn.setAttribute('aria-checked', active ? 'true' : 'false');
            });
        }

        if (dom.officeNameHeading) dom.officeNameHeading.textContent = office.name;
        if (dom.activeLatReadout) dom.activeLatReadout.textContent = appState.userLat.toFixed(7);
        if (dom.activeLngReadout) dom.activeLngReadout.textContent = appState.userLng.toFixed(7);
        dom.activeLocationTag.textContent = appState.activeLocationLabel;

        dom.btnCheckIn.classList.toggle('is-outside', !isInside);
        dom.btnCheckInLabel.textContent = isInside
            ? t('btn_checkin_valid')
            : t('btn_checkin_outside');

        dom.teleDistance.textContent = formatExactDistance(distance);
        dom.teleDelta.textContent = isInside
            ? t('delta_inside')
            : t('delta_outside', { excess: formatExactDistance(excess), radius });
        dom.telePrediction.textContent = isInside ? t('prediction_valid') : t('prediction_rejected');
        dom.telePrediction.className = `status-pill ${isInside ? 'status-pill--valid' : 'status-pill--rejected'}`;

        dom.mobileDockPreset.textContent = appState.activeLocationLabel;
        dom.mobileDockDist.textContent = `${formatHumanDistance(distance)} · ${isInside ? t('dock_valid') : t('dock_outside')}`;
        dom.mobileDockDist.classList.toggle('is-outside', !isInside);
        dom.btnMobileCheckIn.classList.toggle('is-outside', !isInside);

        updateMapVisuals(shouldAnimateMap);
    }

    /* ======================================================================
       HRD / KEPEGAWAIAN MODE & VAULT MODAL
       ====================================================================== */
    function updateHrdModeUi() {
        const unlocked = appState.hrdUnlocked;
        dom.hrdVaultBar.classList.toggle('is-unlocked', unlocked);
        dom.hrdRoleBadge.textContent = unlocked
            ? t('hrd_badge_unlocked')
            : t('hrd_badge_locked');
        dom.hrdVaultText.innerHTML = unlocked
            ? t('hrd_text_unlocked_html')
            : t('hrd_text_locked_html');

        dom.hrdUnlockForm.hidden = unlocked;
        dom.hrdUnlockedControls.hidden = !unlocked;
        renderAuditTable();
    }

    function openVaultModal(title, htmlContent) {
        dom.vaultModalTitle.textContent = title;
        dom.vaultModalBody.innerHTML = htmlContent;
        dom.vaultModal.hidden = false;
    }

    function closeVaultModal() {
        dom.vaultModal.hidden = true;
        dom.vaultModalBody.innerHTML = '';
    }

    async function inspectEncryptedRecord(attendanceId, wantDecrypt) {
        const ttl = appState.data.photo_ttl_minutes || 10;
        openVaultModal(
            wantDecrypt ? t('vault_loading_hrd') : t('vault_loading_dev'),
            `<p style="margin:0;">${escapeHtml(t('vault_fetching'))}</p>`
        );

        try {
            const url = `${appState.endpoints.encryptedBlobBase}/${attendanceId}/encrypted-blob`;
            const res = await fetch(url, { headers: { Accept: 'application/json' } });
            const json = await res.json();

            if (Array.isArray(json.trace)) {
                json.trace.forEach((step) => appendSysLog(step, json.latency_ms ?? null));
            }

            if (res.status === 410) {
                openVaultModal(
                    t('vault_410_title'),
                    `<div class="verify-ok-box" style="border-color:var(--orange);background:var(--orange-soft);">
                        <strong>${escapeHtml(t('vault_410_heading', { ttl }))}</strong><br>${escapeHtml(json.message)}
                    </div>`
                );
                return;
            }

            if (!res.ok) {
                openVaultModal(t('vault_unavailable_title'), `<p>${escapeHtml(json.message || t('vault_unavailable_fallback'))}</p>`);
                return;
            }

            if (!wantDecrypt) {
                openVaultModal(
                    t('vault_dev_title', { id: attendanceId }),
                    `<p style="margin:0;">${t('vault_dev_desc_html')}</p>
                    <div class="cipher-box">${escapeHtml(json.ciphertext_preview)}</div>
                    <div style="font-size:0.84rem;color:var(--ink-muted);">
                        <div><strong>${escapeHtml(t('vault_meta_alg'))}</strong> <code>${escapeHtml(json.encryption_alg)}</code></div>
                        <div><strong>${escapeHtml(t('vault_meta_size'))}</strong> <code>${(json.photo_size_bytes / 1024).toFixed(1)} KB</code></div>
                        <div><strong>${escapeHtml(t('vault_meta_can_decrypt'))}</strong> <code>${escapeHtml(t('vault_meta_can_decrypt_val'))}</code></div>
                        <div><strong>${escapeHtml(t('vault_meta_ttl'))}</strong> <code>${formatCountdown(json.expires_in_seconds)}</code></div>
                    </div>`
                );
                return;
            }

            // HRD Mode: Decrypt strictly inside the browser using local Private Key
            const decrypted = await decryptTimemarkEnvelope(json);
            appendSysLog({
                step: 'HRD_CLIENT_DECRYPT_OK',
                status: 'OK',
                detail: t('hrd_decrypt_log', {
                    id: attendanceId,
                    sha: decrypted.sha256_verified ? t('sha_match') : t('sha_check'),
                }),
            });

            openVaultModal(
                t('vault_hrd_title', { id: attendanceId }),
                `<img src="${decrypted.photo_data_url}" alt="${escapeHtml(t('vault_hrd_img_alt'))}" class="decrypted-photo">
                <div class="verify-ok-box">
                    <strong>${escapeHtml(t('vault_hrd_verified'))}</strong><br>
                    ${escapeHtml(t('vault_hrd_employee'))} <strong>${escapeHtml(decrypted.employee_name)}</strong> &middot;
                    SHA-256: <code>${decrypted.sha256_verified ? escapeHtml(t('sha_match')) : escapeHtml(t('sha_mismatch'))}</code> &middot;
                    ${escapeHtml(t('vault_hrd_autopurge'))} <code>${formatCountdown(json.expires_in_seconds)}</code>
                </div>
                <a href="${decrypted.photo_data_url}" download="timemark-absensi-${attendanceId}.jpg" class="btn-outline-ink" style="text-align:center;text-decoration:none;">
                    ${escapeHtml(t('vault_hrd_download'))}
                </a>`
            );
        } catch (err) {
            openVaultModal(
                t('vault_decrypt_fail_title'),
                `<p style="margin:0;color:var(--orange-dark);"><strong>${escapeHtml(t('vault_decrypt_fail_prefix'))}</strong> ${escapeHtml(err.message)}</p>
                <p style="margin:0;font-size:0.85rem;color:var(--ink-muted);">${escapeHtml(t('vault_decrypt_fail_note'))}</p>`
            );
        }
    }

    /* ======================================================================
       RENDER AUDIT LOG TABLE
       ====================================================================== */
    function getEmployeeDailyQuota(nameRaw) {
        const normalized = (nameRaw || '').trim().toLowerCase();
        if (normalized.length < 2) {
            return { validToday: 0, rejectedToday: 0 };
        }
        const todayStr = appState.data.clock?.server_date || '';
        const rows = appState.data.attendances || [];
        let validToday = 0;
        let rejectedToday = 0;

        rows.forEach((row) => {
            if ((row.employee_name || '').trim().toLowerCase() !== normalized) return;
            if (todayStr && row.server_date_short && row.server_date_short !== todayStr) return;
            if (row.status === 'VALID') validToday++;
            if (row.status === 'REJECTED') rejectedToday++;
        });

        return { validToday, rejectedToday };
    }

    function updateQuotaHintUi() {
        if (!dom.quotaHintBox) return;
        const name = (dom.employeeNameInput.value || '').trim();
        const { validToday, rejectedToday } = getEmployeeDailyQuota(name);
        const radius = appState.data.office?.radius_meters || 100;

        dom.quotaHintBox.classList.remove('is-done', 'is-warn');

        if (validToday >= 1) {
            dom.quotaHintBox.classList.add('is-done');
            dom.quotaHintBox.innerHTML = t('quota_done_html', { name: escapeHtml(name) });
        } else if (rejectedToday >= 2) {
            dom.quotaHintBox.classList.add('is-warn');
            dom.quotaHintBox.innerHTML = t('quota_limit_html', { radius });
        } else if (rejectedToday === 1) {
            dom.quotaHintBox.classList.add('is-warn');
            dom.quotaHintBox.innerHTML = t('quota_one_left_html', { radius });
        } else {
            dom.quotaHintBox.innerHTML = t('quota_default_html');
        }
    }

    function renderState() {
        const { summary, sandbox_token } = appState.data;
        dom.sandboxTokenCode.textContent = sandbox_token;
        dom.kpiTotal.textContent = summary.total_attempts;
        dom.kpiValid.textContent = summary.valid_count;
        dom.kpiRejected.textContent = summary.rejected_count;
        updateQuotaHintUi();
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
                const skewSigned = `${skewMinutes > 0 ? '+' : ''}${skewMinutes}`;
                const skewBadge = row.clock_tamper_detected
                    ? `<span class="skew-pill">${escapeHtml(t('audit_skew_pill', { mins: skewSigned }))}</span>`
                    : '';

                const gpsBadge =
                    row.gps_source === 'REALTIME_GPS'
                        ? t('gps_badge_realtime')
                        : row.gps_source === 'MAP_MANUAL'
                        ? t('gps_badge_manual')
                        : t('gps_badge_fallback');

                const distSub = isValid
                    ? t('audit_dist_valid', { radius: row.allowed_radius_meters })
                    : t('audit_dist_over', { excess: formatExactDistance(row.excess_meters) });

                const ttl = appState.data.photo_ttl_minutes || 10;

                let vaultHtml = '';
                if (row.has_encrypted_photo) {
                    const actionBtns = appState.hrdUnlocked
                        ? `<button type="button" class="btn-vault-action btn-vault-action--decrypt" data-decrypt-id="${row.id}">${escapeHtml(t('audit_btn_decrypt'))}</button>
                           <button type="button" class="btn-vault-action" data-raw-id="${row.id}">${escapeHtml(t('audit_btn_raw'))}</button>`
                        : `<button type="button" class="btn-vault-action" data-raw-id="${row.id}">${escapeHtml(t('audit_btn_locked_dev'))}</button>`;

                    vaultHtml = `
                        <div class="vault-row-box">
                            <span class="ttl-chip" data-expires-epoch="${row.photo_expires_at_epoch_ms}">
                                ${escapeHtml(t('ttl_countdown', { time: formatCountdown(row.photo_expires_in_seconds) }))}
                            </span>
                            ${actionBtns}
                        </div>
                    `;
                } else if (row.photo_purged) {
                    vaultHtml = `
                        <div class="vault-row-box">
                            <span class="ttl-chip ttl-chip--purged">${escapeHtml(t('audit_photo_purged', { ttl }))}</span>
                        </div>
                    `;
                }

                return `
                    <tr class="${highlightClass}">
                        <td data-label="${escapeHtml(t('audit_col_server_time'))}">
                            <div class="audit-time-main">${escapeHtml(row.server_time_short)}</div>
                            <div class="audit-time-sub">${escapeHtml(row.server_date_short)} &middot; ${escapeHtml(row.timezone_label)}</div>
                            ${skewBadge}
                        </td>
                        <td data-label="${escapeHtml(t('audit_col_name_location'))}">
                            <div class="audit-emp-name">${escapeHtml(row.employee_name)}</div>
                            <div class="audit-loc-label">${escapeHtml(row.location_label || '-')} &middot; ${escapeHtml(gpsBadge)}</div>
                            <div class="audit-coord-sub">${escapeHtml(row.submitted_lat_formatted)}, ${escapeHtml(row.submitted_lng_formatted)}</div>
                        </td>
                        <td data-label="${escapeHtml(t('audit_col_distance_photo'))}">
                            <div class="audit-dist-main ${isValid ? 'audit-dist-main--valid' : 'audit-dist-main--rejected'}">
                                ${escapeHtml(formatExactDistance(row.distance_meters))}
                            </div>
                            <div class="audit-dist-sub">${escapeHtml(distSub)}</div>
                            ${vaultHtml}
                        </td>
                        <td data-label="${escapeHtml(t('audit_col_status'))}">
                            <span class="status-pill ${isValid ? 'status-pill--valid' : 'status-pill--rejected'}">
                                ${escapeHtml(isValid ? t('status_valid') : t('status_rejected'))}
                            </span>
                        </td>
                    </tr>
                `;
            })
            .join('');
    }

    /* ======================================================================
       VERDICT BANNER & SYSTEM LOG
       ====================================================================== */
    function closeResultModal() {
        if (dom.resultModal) {
            dom.resultModal.hidden = true;
        }
    }

    function openResultPopup({ isValid, badgeText, title, message, metaRows = [], showAuditButton = false }) {
        if (!dom.resultModal) return;

        dom.resultModalCard.classList.toggle('is-rejected', !isValid);
        dom.resultModalIcon.innerHTML = isValid
            ? '<svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>'
            : '<svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10" stroke="none"/><line x1="12" y1="7" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>';

        dom.resultModalBadge.textContent = badgeText || (isValid ? t('popup_badge_valid') : t('popup_badge_rejected'));
        dom.resultModalTitle.textContent = title;
        dom.resultModalMsg.textContent = message;

        if (metaRows.length > 0) {
            dom.resultModalMeta.innerHTML = metaRows
                .map(
                    ([label, value]) =>
                        `<div class="result-meta-row"><span>${escapeHtml(label)}</span><strong>${escapeHtml(value)}</strong></div>`
                )
                .join('');
            dom.resultModalMeta.hidden = false;
        } else {
            dom.resultModalMeta.innerHTML = '';
            dom.resultModalMeta.hidden = true;
        }

        dom.btnResultScrollAudit.hidden = !showAuditButton;
        dom.resultModal.hidden = false;
        dom.btnCloseResultModal.focus();
    }

    function showVerdict({ isValid, headline, detail, rawPayload = null }) {
        dom.verdictBanner.hidden = false;
        dom.verdictBanner.classList.toggle('is-rejected', !isValid);
        dom.verdictStamp.textContent = isValid ? t('status_valid') : t('status_rejected');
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
        if (appState.sysLogs.length > 50) appState.sysLogs.length = 50;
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
       API ACTIONS: CHECK-IN (WITH E2EE), PURGE NOW, RESET
       ====================================================================== */
    async function submitCheckIn(overridePayload = null) {
        if (appState.isSubmitting) return;

        const employeeName = (dom.employeeNameInput.value || '').trim();
        if (!overridePayload && !validateEmployeeName(t('name_action_checkin'))) {
            const msg = t('name_missing_msg');
            showVerdict({
                isValid: false,
                headline: t('name_missing_headline'),
                detail: msg,
            });
            openResultPopup({
                isValid: false,
                badgeText: t('name_missing_badge'),
                title: t('name_missing_popup_title'),
                message: msg,
            });
            return;
        }

        appState.isSubmitting = true;
        const prevBtnLabel = dom.btnCheckInLabel.textContent;
        const prevMobileLabel = dom.btnMobileCheckIn.textContent;
        dom.btnCheckIn.disabled = true;
        dom.btnMobileCheckIn.disabled = true;
        dom.btnCheckInLabel.textContent = t('submitting_label');
        dom.btnMobileCheckIn.textContent = t('submitting_mobile');
        if (dom.btnTestInvalidCoords) dom.btnTestInvalidCoords.disabled = true;

        try {
            let body = overridePayload;
            if (!body) {
                // If user hasn't taken a photo yet, smoothly allow check-in OR encrypt captured photo if present
                let e2eeEnvelope = null;
                if (appState.capturedPhotoDataUrl) {
                    const t0 = performance.now();
                    e2eeEnvelope = await encryptTimemarkEnvelope(appState.capturedPhotoDataUrl);
                    const encMs = Math.round(performance.now() - t0);
                    if (e2eeEnvelope) {
                        appendSysLog({
                            step: 'CLIENT_E2EE_ENCRYPT',
                            status: 'OK',
                            detail: t('client_e2ee_log', { ms: encMs }),
                        });
                    }
                }

                body = {
                    employee_name: employeeName,
                    latitude: appState.userLat,
                    longitude: appState.userLng,
                    location_label: appState.activeLocationLabel,
                    gps_source: appState.gpsSource,
                    photo_source: e2eeEnvelope ? appState.capturedPhotoSource : 'NONE',
                    client_reported_time: getSimulatedClientDate().toISOString(),
                    client_clock_offset_minutes: appState.simulatedOffsetMinutes,
                    ...(e2eeEnvelope || {}),
                };
            }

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
                updateClocksAndTimers();
            }

            if (Array.isArray(json.trace)) {
                json.trace.forEach((step) => appendSysLog(step, json.latency_ms ?? null));
            }

            const isValid = res.status === 201 && json.accepted === true;
            if (isValid) {
                clearCapturedPhoto();
            }

            let headline = t('checkin_headline_rejected');
            let badgeText = t('checkin_badge_rejected');
            if (isValid) {
                headline = t('checkin_headline_valid');
                badgeText = t('checkin_badge_valid');
            } else if (res.status === 409 || json.code === 'ALREADY_CHECKED_IN_TODAY') {
                headline = t('checkin_headline_duplicate');
                badgeText = t('checkin_badge_duplicate');
            } else if (res.status === 429 || json.code === 'REJECTED_LIMIT_REACHED') {
                headline = t('checkin_headline_limit');
                badgeText = t('checkin_badge_limit');
            } else if (json.code === 'VALIDATION_REJECTED') {
                headline = t('checkin_headline_validation');
                badgeText = t('checkin_badge_validation');
            }

            const detailMsg = json.message || t('request_done_fallback');
            showVerdict({
                isValid,
                headline,
                detail: detailMsg,
                rawPayload: json,
            });

            const ttl = appState.data.photo_ttl_minutes || 10;
            const metaRows = [];
            if (json.evaluation?.server_time) {
                metaRows.push([t('meta_server_time'), `${json.evaluation.server_time} ${json.evaluation.timezone_label || ''}`.trim()]);
            }
            if (typeof json.evaluation?.distance_meters === 'number' && json.evaluation.distance_meters > 0) {
                metaRows.push([t('meta_distance'), formatExactDistance(json.evaluation.distance_meters)]);
            }
            if (json.evaluation?.photo_encrypted_e2ee) {
                metaRows.push([t('meta_timemark'), t('meta_timemark_val', { ttl })]);
            }

            openResultPopup({
                isValid,
                badgeText,
                title: headline,
                message: detailMsg,
                metaRows,
                showAuditButton: Boolean(json.attendance?.id),
            });
        } catch (err) {
            appendSysLog({
                step: 'NETWORK_ERROR',
                status: 'FAIL',
                detail: t('network_err_log', { err: err.message }),
            });
            showVerdict({
                isValid: false,
                headline: t('network_err_headline'),
                detail: err.message,
            });
            openResultPopup({
                isValid: false,
                badgeText: t('network_err_badge'),
                title: t('network_err_headline'),
                message: t('network_err_msg', { err: err.message }),
            });
        } finally {
            appState.isSubmitting = false;
            dom.btnCheckIn.disabled = false;
            dom.btnMobileCheckIn.disabled = false;
            dom.btnCheckInLabel.textContent = prevBtnLabel;
            dom.btnMobileCheckIn.textContent = prevMobileLabel;
            if (dom.btnTestInvalidCoords) dom.btnTestInvalidCoords.disabled = false;
            syncActiveUi(false);
        }
    }

    async function purgeDataNow() {
        if (appState.isSubmitting) return;
        dom.btnPurgeNow.disabled = true;

        try {
            const res = await fetch(appState.endpoints.purgeNow, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                },
            });
            const json = await res.json();

            clearCapturedPhoto();
            if (json.state) {
                appState.data = json.state;
                appState.lastHighlightId = null;
                renderState();
            }

            if (Array.isArray(json.trace)) {
                json.trace.forEach((step) => appendSysLog(step, json.latency_ms ?? null));
            }

            showVerdict({
                isValid: true,
                headline: t('purge_headline'),
                detail: json.message || t('purge_fallback_detail'),
            });
        } catch (err) {
            appendSysLog({
                step: 'PURGE_ERROR',
                status: 'FAIL',
                detail: t('purge_err_log', { err: err.message }),
            });
        } finally {
            dom.btnPurgeNow.disabled = false;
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

            clearCapturedPhoto();
            if (json.state) {
                appState.data = json.state;
                appState.lastHighlightId = null;
                appState.auditFilter = 'ALL';
                dom.filterTabs.forEach((tab) => {
                    const active = tab.dataset.filter === 'ALL';
                    tab.classList.toggle('is-active', active);
                    tab.setAttribute('aria-selected', active ? 'true' : 'false');
                });
                dom.employeeNameInput.value = '';
                clearNameValidationError();
                setSimulatedOffset(0);
                renderState();
                await syncSimulatedOffice('in_office', true);
            }

            if (Array.isArray(json.trace)) {
                json.trace.forEach((step) => appendSysLog(step, json.latency_ms ?? null));
            }

            showVerdict({
                isValid: true,
                headline: t('reset_headline'),
                detail: json.message || t('reset_fallback_detail'),
            });
        } catch (err) {
            appendSysLog({
                step: 'RESET_ERROR',
                status: 'FAIL',
                detail: t('reset_err_log', { err: err.message }),
            });
        } finally {
            dom.btnResetDemo.disabled = false;
        }
    }

    /* ======================================================================
       EVENTS & BOOT
       ====================================================================== */
    function bindEvents() {
        dom.btnRequestGps.addEventListener('click', requestRealTimeGps);

        if (dom.presetRack) {
            dom.presetRack.addEventListener('click', (evt) => {
                const btn = evt.target.closest('.location-btn');
                if (!btn) return;
                syncSimulatedOffice(btn.dataset.presetKey, true);
            });
        }

        // Timemark camera buttons & live name error clearing + quota hint refresh
        dom.employeeNameInput.addEventListener('input', () => {
            if ((dom.employeeNameInput.value || '').trim().length >= 2) {
                clearNameValidationError();
            }
            updateQuotaHintUi();
        });
        dom.btnToggleCamera.addEventListener('click', openLiveCamera);
        dom.btnCaptureLive.addEventListener('click', captureFromLiveVideo);
        dom.btnSamplePhoto.addEventListener('click', generateSampleTimemarkPhoto);
        dom.btnRetakePhoto.addEventListener('click', clearCapturedPhoto);

        // Tamper clock simulation
        dom.tamperBtns.forEach((btn) => {
            btn.addEventListener('click', () => setSimulatedOffset(Number(btn.dataset.offset)));
        });
        dom.btnSyncClock.addEventListener('click', resyncServerClock);

        // Submit Check-In
        dom.checkInForm.addEventListener('submit', (evt) => {
            evt.preventDefault();
            submitCheckIn();
        });
        dom.btnMobileCheckIn.addEventListener('click', () => submitCheckIn());

        if (dom.btnTestInvalidCoords) {
            dom.btnTestInvalidCoords.addEventListener('click', () => {
                appendSysLog({
                    step: 'EDGE_CASE_DISPATCH',
                    status: 'WARN',
                    detail: t('edge_dispatch_log'),
                });

                submitCheckIn({
                    employee_name: (dom.employeeNameInput.value || t('edge_default_name')).trim() || t('edge_default_name'),
                    latitude: 95.1234567,
                    longitude: 210.5000000,
                    location_label: t('edge_location_label'),
                    client_reported_time: getSimulatedClientDate().toISOString(),
                    client_clock_offset_minutes: appState.simulatedOffsetMinutes,
                });
            });
        }

        // Purge Now & Reset
        dom.btnPurgeNow.addEventListener('click', purgeDataNow);
        dom.btnResetDemo.addEventListener('click', resetDemo);

        // Map tools
        dom.btnFocusUser.addEventListener('click', () => {
            if (!mapCtx.map) return;
            mapCtx.map.flyTo([appState.userLat, appState.userLng], 17, { duration: 0.6 });
        });

        dom.btnFitVector.addEventListener('click', () => {
            if (!mapCtx.map) return;
            const o = appState.data.office;
            const bounds = window.L.latLngBounds([
                [o.latitude, o.longitude],
                [appState.userLat, appState.userLng],
            ]).pad(0.32);
            mapCtx.map.flyToBounds(bounds, { duration: 0.65, maxZoom: 17 });
        });

        // HRD Mode Unlock / Lock
        dom.btnUnlockHrd.addEventListener('click', () => {
            const entered = (dom.hrdPinInput.value || '').trim();
            const expected = appState.data.hrd_demo_pin || 'HRD-2026';
            if (entered !== expected) {
                showVerdict({
                    isValid: false,
                    headline: t('hrd_wrong_pin_headline'),
                    detail: t('hrd_wrong_pin_detail', { pin: expected }),
                });
                return;
            }
            appState.hrdUnlocked = true;
            updateHrdModeUi();
            appendSysLog({
                step: 'HRD_MODE_UNLOCKED',
                status: 'OK',
                detail: t('hrd_unlocked_log'),
            });
        });

        dom.btnLockHrd.addEventListener('click', () => {
            appState.hrdUnlocked = false;
            updateHrdModeUi();
            appendSysLog({
                step: 'HRD_MODE_LOCKED',
                status: 'OK',
                detail: t('hrd_locked_log'),
            });
        });

        // Delegate audit table vault inspection clicks
        dom.auditTableBody.addEventListener('click', (evt) => {
            const rawBtn = evt.target.closest('[data-raw-id]');
            if (rawBtn) {
                inspectEncryptedRecord(Number(rawBtn.dataset.rawId), false);
                return;
            }
            const decBtn = evt.target.closest('[data-decrypt-id]');
            if (decBtn) {
                inspectEncryptedRecord(Number(decBtn.dataset.decryptId), true);
            }
        });

        // Modal close (Vault & Result Pop-Up)
        dom.btnCloseVaultModal.addEventListener('click', closeVaultModal);
        dom.vaultModalBackdrop.addEventListener('click', closeVaultModal);
        dom.btnCloseResultModal.addEventListener('click', closeResultModal);
        dom.resultModalBackdrop.addEventListener('click', closeResultModal);
        dom.btnResultScrollAudit.addEventListener('click', () => {
            closeResultModal();
            const auditEl = document.getElementById('auditTable');
            if (auditEl) {
                auditEl.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
        });
        window.addEventListener('keydown', (evt) => {
            if (evt.key === 'Escape') {
                if (!dom.vaultModal.hidden) closeVaultModal();
                if (dom.resultModal && !dom.resultModal.hidden) closeResultModal();
            }
        });

        // Verdict & JSON toggle
        dom.btnCloseVerdict.addEventListener('click', () => {
            dom.verdictBanner.hidden = true;
            dom.inspectorRawJson.hidden = true;
        });

        dom.btnToggleRawJson.addEventListener('click', () => {
            const willOpen = dom.inspectorRawJson.hidden;
            dom.inspectorRawJson.hidden = !willOpen;
            dom.btnToggleRawJson.setAttribute('aria-expanded', String(willOpen));
            dom.rawJsonBtnLabel.textContent = willOpen ? t('raw_json_close') : t('raw_json_open');
        });

        // Filter tabs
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

        // System Log drawer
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

    async function boot() {
        bindEvents();
        updateClocksAndTimers();
        setInterval(updateClocksAndTimers, 1000);

        initMap();
        renderState();
        updateHrdModeUi();

        const seedTraces = bootstrap.seedMeta?.trace || [];
        seedTraces.forEach((item) => appendSysLog(item));

        await initE2eeKeypair();
        requestRealTimeGps();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
