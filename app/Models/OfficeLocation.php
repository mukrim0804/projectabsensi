<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OfficeLocation extends Model
{
    protected $table = 'office_locations';

    protected $fillable = [
        'sandbox_token',
        'name',
        'latitude',
        'longitude',
        'radius_meters',
    ];

    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
            'radius_meters' => 'integer',
        ];
    }

    /**
     * One office location has many attendance audit records.
     */
    public function attendances(): HasMany
    {
        return $this->hasMany(Attendance::class, 'office_id');
    }
}
