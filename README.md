# GeoField Perimeter — Anti-Fraud GPS & E2EE Timemark Attendance

[![CI](https://github.com/mukrim0804/projectabsensi/actions/workflows/ci.yml/badge.svg)](https://github.com/mukrim0804/projectabsensi/actions/workflows/ci.yml)

**Live Demo:** [https://absen.mukrim.my.id/?lang=en](https://absen.mukrim.my.id/?lang=en)

GeoField Perimeter is a **Laravel 13 + Vanilla JS** Zero-Auth attendance verification sandbox demonstrating anti-fraud geofencing, server-authoritative clock enforcement, and zero-knowledge client-side photo encryption (`RSA-OAEP 2048 + AES-256-GCM`) with a strict 10-minute ephemeral storage policy.

## Core Features

- **Backend Haversine Geofencing (`100 m` perimeter):** Validates WGS84 coordinates (`DECIMAL(10,7)`) server-side and supports relative office placement presets (`~15 m` valid, `~150 m` outside radius, `~5 km` out of town) anchored to the visitor's real-time GPS.
- **Server Authority Clock:** Ignores client-supplied timestamps and injected `server_timestamp` fields while logging `clock_skew_seconds` for clock-tampering audit trails.
- **Zero-Knowledge E2EE Timemark Photo Vault:** Captures live camera frames (or sample mode), stamps server time and distance on `<canvas>` (stripping EXIF), encrypts client-side before upload, and stores only opaque `.enc` ciphertext on disk. Only HR Verification Mode (`PIN: HRD-2026`) decrypts locally in the browser.
- **10-Minute Auto-Purge & Instant Wipe:** Expired `.enc` files are permanently unlinked and return `HTTP 410 Gone`; `POST /api/attendance/purge-now` destroys all session ciphertext and records immediately.
- **Daily Anti-Spam Quotas:** Enforces `1` `VALID` check-in (`HTTP 409 Conflict` on duplicates) and at most `2` `REJECTED` attempts (`HTTP 429 Too Many Requests` on the 3rd) per employee per server day.
- **Production Readiness:** Stateless `GET /api/health` database probe (`200`/`503`), PII-redacted structured JSON security logging (`attendance_json` Monolog channel), bilingual EN/ID cross-subdomain cookie sync (`mukrim_lang`), and verified **PostgreSQL 16**, **MySQL 8**, and **SQLite** compatibility.

---

## Architecture & Trade-offs

GeoField Perimeter separates untrusted client telemetry from authoritative backend enforcement while keeping zero-knowledge custody over employee photos. On every check-in, the browser captures live GPS coordinates and camera frames via `getUserMedia`, draws a Timemark watermark onto an HTML5 `<canvas>` (stripping original EXIF metadata), and encrypts the image client-side with a fresh `AES-256-GCM` key wrapped under the HR public key (`RSA-OAEP 2048`). The Laravel backend never receives plaintext photos or private keys; it persists only opaque `.enc` ciphertext blobs in an ephemeral 10-minute vault enforced lazily on read, via scheduled `attendance:purge-expired`, and through one-click instant deletion (`/api/attendance/purge-now`).

All security decisions remain strictly server-side: coordinates are validated against WGS84 bounds and evaluated using a great-circle Haversine formula against the sandbox office radius (`100 m`), while `server_timestamp` completely ignores client clocks and records skew for audit visibility. Daily quotas (`1` valid, at most `2` rejected per employee per server day) prevent database flooding without blocking recovery once an employee enters the perimeter.

**Key trade-offs:** Using a Zero-Auth session sandbox lets reviewers test anti-fraud flows immediately without registration, trading multi-tenant RBAC for frictionless evaluation. Storing `.enc` blobs on local filesystem storage avoids object-storage dependencies on shared hosting and PHP `fileinfo` constraints, trading horizontal disk sharing for cPanel portability alongside PostgreSQL 16 and MySQL 8 compatibility.

```mermaid
flowchart TD
    A["Browser Client (GPS + Live Camera)"] --> B["HTML5 Canvas Timemark (Strip EXIF + Stamp Server Clock)"]
    B --> C["WebCrypto E2EE (AES-256-GCM + RSA-OAEP 2048 Key Wrap)"]
    C --> D["POST /api/attendance/check-in (Coords + Opaque Ciphertext)"]
    D --> E["Input Guard + Daily Quota Check (409 Dup / 429 Spam)"]
    E --> F["Server Authority Clock + Backend Haversine (R = 6,371,000 m)"]
    F -->|"<= 100m (VALID / 201)"| G["Persist Audit Row (PG16/MySQL8) + JSON Security Log"]
    F -->|"> 100m (REJECTED / 422)"| G
    G --> H["Ephemeral Vault (.enc, TTL 10 min)"]
    H -->|"Before TTL"| I["GET /encrypted-blob -> Browser HR Decrypt"]
    H -->|"TTL Expired / Purge Now"| J["Physical Unlink -> HTTP 410 Gone"]
```

---

## 1-Command Docker Setup (PostgreSQL 16 Default)

Starts non-root PHP 8.3-FPM (`appuser`, UID 1000), Nginx (`http://localhost:8080`), and PostgreSQL 16 with automatic migrations:

```bash
docker compose up -d --build
```

Check container readiness:

```bash
curl http://localhost:8080/api/health
```

Optional MySQL 8.4 profile (copy `.env.docker.example` to `.env.docker` and switch `DB_CONNECTION=mysql` / `DB_HOST=mysql` / `DB_PORT=3306`):

```bash
docker compose --profile mysql up -d --build
```

---

## Local Development & Verification

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
php artisan serve --port=8004
```

Run the full test suite, syntax checks, and manual ephemeral vault purge:

```bash
# PHPUnit feature & unit suite (SQLite in-memory by default; PostgreSQL 16 in CI)
php artisan test

# Vanilla JS syntax check
node --check public/js/attendance.js

# Manual 10-minute expired ciphertext purge
php artisan attendance:purge-expired
```

### Database Schema & Indexing

- **`office_locations`**: `id`, `sandbox_token`, `name`, `latitude DECIMAL(10,7)`, `longitude DECIMAL(10,7)`, `radius_meters` (default `100`).
- **`attendances`**: `id`, `sandbox_token`, `office_id` (FK -> `office_locations`), `employee_name`, `submitted_lat DECIMAL(10,7)`, `submitted_lng DECIMAL(10,7)`, `distance_meters DECIMAL(10,2)`, `server_timestamp`, `status` (`VALID` / `REJECTED`), `gps_source`, `photo_source`, `encrypted_photo_path`, `encryption_alg`, `encryption_iv`, `wrapped_key`, `photo_sha256`, `photo_size_bytes`, `photo_expires_at`, `photo_purged_at`, `clock_skew_seconds`.
- **Composite B-Tree Indexes:** `attendances_sandbox_ts_id_idx (sandbox_token, server_timestamp, id)` (verified via PostgreSQL 16 `EXPLAIN (ANALYZE, BUFFERS)` in CI for backward index scans with zero sort) and `attendances_vault_purge_idx (photo_purged_at, photo_expires_at)`.
