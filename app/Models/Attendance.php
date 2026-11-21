<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Attendance extends Model
{
    public const STATUS_VALID = 'VALID';
    public const STATUS_REJECTED = 'REJECTED';

    protected $table = 'attendances';

    protected $fillable = [
        'sandbox_token',
        'office_id',
        'employee_name',
        'submitted_lat',
        'submitted_lng',
        'distance_meters',
        'server_timestamp',
        'status',
        'location_label',
        'gps_source',
        'photo_source',
        'encrypted_photo_path',
        'encryption_alg',
        'encryption_iv',
        'wrapped_key',
        'photo_sha256',
        'photo_size_bytes',
        'photo_expires_at',
        'photo_purged_at',
        'rejection_reason',
        'client_reported_time',
        'clock_skew_seconds',
    ];

    protected function casts(): array
    {
        return [
            'submitted_lat' => 'float',
            'submitted_lng' => 'float',
            'distance_meters' => 'float',
            'server_timestamp' => 'datetime',
            'photo_expires_at' => 'datetime',
            'photo_purged_at' => 'datetime',
            'photo_size_bytes' => 'integer',
            'clock_skew_seconds' => 'integer',
        ];
    }

    /**
     * Each attendance record belongs to an office location perimeter.
     */
    public function office(): BelongsTo
    {
        return $this->belongsTo(OfficeLocation::class, 'office_id');
    }
}
