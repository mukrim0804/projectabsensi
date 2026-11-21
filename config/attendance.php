<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Server Authority Timezone
    |--------------------------------------------------------------------------
    |
    | Seluruh stempel waktu absensi (server_timestamp) selalu diterbitkan oleh
    | server menggunakan zona waktu ini. Parameter waktu dari browser/klien
    | diabaikan sepenuhnya untuk mencegah manipulasi jam perangkat.
    |
    */
    'timezone' => env('ATTENDANCE_TIMEZONE', 'Asia/Makassar'),
    'timezone_label' => env('ATTENDANCE_TIMEZONE_LABEL', 'WITA (UTC+8)'),

    /*
    |--------------------------------------------------------------------------
    | Default Pre-Seeded Office Perimeter
    |--------------------------------------------------------------------------
    */
    'office' => [
        'name' => 'Stasiun Kantor Pusat GeoField — Makassar',
        'code' => 'STN-MKS-01',
        'address' => 'Jl. Jend. Sudirman, Kec. Ujung Pandang, Makassar',
        'latitude' => -5.1476650,
        'longitude' => 119.4327310,
        'radius_meters' => 100,
    ],

    /*
    |--------------------------------------------------------------------------
    | Field Survey Simulation Presets (HR 40-Second Test)
    |--------------------------------------------------------------------------
    | Koordinat dirancang presisi menggunakan proyeksi geodesi dari pusat
    | kantor (-5.1476650, 119.4327310) dengan radius perimeter 100 meter.
    */
    'presets' => [
        [
            'key' => 'in_office',
            'label' => 'Dalam Kantor',
            'short_label' => 'Dalam Kantor (15m)',
            'badge' => '~15 m',
            'expected_status' => 'VALID',
            'description' => 'Area lobi & ruang kerja lantai 1, aman di dalam radius 100m.',
            'latitude' => -5.1475696,
            'longitude' => 119.4328267,
        ],
        [
            'key' => 'outside_radius',
            'label' => 'Luar Radius',
            'short_label' => 'Luar Radius (150m)',
            'badge' => '~150 m',
            'expected_status' => 'REJECTED',
            'description' => 'Di seberang blok jalan (+50m melewati batas geofence 100m).',
            'latitude' => -5.1467108,
            'longitude' => 119.4336890,
        ],
        [
            'key' => 'out_of_town',
            'label' => 'Luar Kota',
            'short_label' => 'Luar Kota (5km)',
            'badge' => '~5.0 km',
            'expected_status' => 'REJECTED',
            'description' => 'Jauh di luar zona operasional kantor (~5.000m dari titik pusat).',
            'latitude' => -5.1158695,
            'longitude' => 119.4646553,
        ],
    ],

    'default_employee_name' => 'Raka Mahendra',
    'clock_skew_warning_seconds' => 30,
];
