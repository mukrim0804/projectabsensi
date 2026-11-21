<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Server Authority Timezone
    |--------------------------------------------------------------------------
    */
    'timezone' => env('ATTENDANCE_TIMEZONE', 'Asia/Makassar'),
    'timezone_label' => env('ATTENDANCE_TIMEZONE_LABEL', 'WITA (UTC+8)'),

    /*
    |--------------------------------------------------------------------------
    | Ephemeral E2EE Photo Vault Policy (Max 10 Minutes on Server)
    |--------------------------------------------------------------------------
    | Foto Timemark dienkripsi End-to-End di browser (RSA-OAEP + AES-256-GCM)
    | sebelum dikirim ke server, sehingga developer/server hanya melihat data
    | biner acak (.enc). File otomatis dimusnahkan setelah 10 menit atau instan
    | ketika pengguna menekan tombol "Hapus Data Sekarang".
    */
    'photo_ttl_minutes' => (int) env('ATTENDANCE_PHOTO_TTL_MINUTES', 10),
    'max_encrypted_payload_bytes' => 650000,
    'ephemeral_vault_dir' => storage_path('app/ephemeral_vault'),
    'hrd_demo_pin' => 'HRD-2026',

    /*
    |--------------------------------------------------------------------------
    | Default Fallback Anchor & Office Radius
    |--------------------------------------------------------------------------
    | Digunakan otomatis hanya jika GPS browser tidak tersedia / izin ditolak.
    */
    'office' => [
        'name' => 'Kantor GeoField (Simulasi Jarak)',
        'code' => 'STN-GF-01',
        'address' => 'Titik kantor ditempatkan relatif terhadap lokasi GPS Anda',
        'latitude' => -5.1476650,
        'longitude' => 119.4327310,
        'radius_meters' => 100,
    ],

    /*
    |--------------------------------------------------------------------------
    | Simulated Office Distance Presets (Relative to Real-Time User GPS)
    |--------------------------------------------------------------------------
    */
    'presets' => [
        [
            'key' => 'in_office',
            'label' => 'Dalam Kantor',
            'short_label' => 'Kantor Dekat (~15m)',
            'badge' => '~15 m',
            'distance_meters' => 15.0,
            'bearing_deg' => 45.0,
            'expected_status' => 'VALID',
            'description' => 'Kantor diletakkan 15 meter dari posisi GPS Anda (di dalam radius 100m).',
            'latitude' => -5.1475696,
            'longitude' => 119.4328267,
        ],
        [
            'key' => 'outside_radius',
            'label' => 'Luar Radius',
            'short_label' => 'Kantor Agak Jauh (~150m)',
            'badge' => '~150 m',
            'distance_meters' => 150.0,
            'bearing_deg' => 45.0,
            'expected_status' => 'REJECTED',
            'description' => 'Kantor digeser 150 meter dari GPS Anda (+50m melewati batas 100m).',
            'latitude' => -5.1467108,
            'longitude' => 119.4336890,
        ],
        [
            'key' => 'out_of_town',
            'label' => 'Luar Kota',
            'short_label' => 'Kantor Luar Kota (~5km)',
            'badge' => '~5.0 km',
            'distance_meters' => 5000.0,
            'bearing_deg' => 45.0,
            'expected_status' => 'REJECTED',
            'description' => 'Kantor digeser 5 km dari posisi GPS Anda (jauh di luar batas).',
            'latitude' => -5.1158695,
            'longitude' => 119.4646553,
        ],
    ],

    'default_employee_name' => 'Raka Mahendra',
    'clock_skew_warning_seconds' => 30,
    'max_valid_per_day' => 1,
    'max_rejected_per_day' => 2,
];
