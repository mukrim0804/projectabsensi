<?php

namespace App\Services;

class HaversineCalculator
{
    /**
     * Mean Earth radius in meters (WGS84 approximation).
     */
    public const EARTH_RADIUS_METERS = 6371000.0;

    /**
     * Compute the great-circle distance in meters between two WGS84 coordinates.
     */
    public function distanceMeters(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $phi1 = deg2rad($lat1);
        $phi2 = deg2rad($lat2);
        $deltaPhi = deg2rad($lat2 - $lat1);
        $deltaLambda = deg2rad($lng2 - $lng1);

        $sinHalfLat = sin($deltaPhi / 2.0);
        $sinHalfLng = sin($deltaLambda / 2.0);

        $a = ($sinHalfLat * $sinHalfLat)
            + (cos($phi1) * cos($phi2) * $sinHalfLng * $sinHalfLng);

        // Clamp $a into [0, 1] to prevent floating-point NaN at antipodal points.
        $a = max(0.0, min(1.0, $a));

        $c = 2.0 * atan2(sqrt($a), sqrt(1.0 - $a));

        return round(self::EARTH_RADIUS_METERS * $c, 2);
    }

    /**
     * Validate whether latitude and longitude lie inside legal WGS84 bounds.
     */
    public function isValidCoordinate(float $lat, float $lng): bool
    {
        return is_finite($lat)
            && is_finite($lng)
            && $lat >= -90.0
            && $lat <= 90.0
            && $lng >= -180.0
            && $lng <= 180.0;
    }

    /**
     * Format coordinate to high-precision DECIMAL(10,7) display string.
     */
    public function formatDecimal7(float $value): string
    {
        return number_format($value, 7, '.', '');
    }
}
