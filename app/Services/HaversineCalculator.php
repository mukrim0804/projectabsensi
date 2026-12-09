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

        $a = max(0.0, min(1.0, $a));
        $c = 2.0 * atan2(sqrt($a), sqrt(1.0 - $a));

        return round(self::EARTH_RADIUS_METERS * $c, 2);
    }

    /**
     * Compute destination coordinate at exact distance & bearing from an anchor point.
     * Used to place the simulated office relative to the user's real-time GPS.
     *
     * @return array{latitude: float, longitude: float}
     */
    public function destinationPoint(
        float $originLat,
        float $originLng,
        float $distanceMeters,
        float $bearingDegrees = 45.0
    ): array {
        $angularDistance = $distanceMeters / self::EARTH_RADIUS_METERS;
        $bearing = deg2rad($bearingDegrees);
        $phi1 = deg2rad($originLat);
        $lambda1 = deg2rad($originLng);

        $sinPhi2 = sin($phi1) * cos($angularDistance)
            + cos($phi1) * sin($angularDistance) * cos($bearing);
        $sinPhi2 = max(-1.0, min(1.0, $sinPhi2));
        $phi2 = asin($sinPhi2);

        $y = sin($bearing) * sin($angularDistance) * cos($phi1);
        $x = cos($angularDistance) - sin($phi1) * sin($phi2);
        $lambda2 = $lambda1 + atan2($y, $x);

        // Normalize longitude into [-180, 180]
        $destLng = fmod(rad2deg($lambda2) + 540.0, 360.0) - 180.0;
        $destLat = max(-90.0, min(90.0, rad2deg($phi2)));

        return [
            'latitude' => round($destLat, 7),
            'longitude' => round($destLng, 7),
        ];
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
