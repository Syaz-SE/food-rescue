<?php

namespace App\Support;

class GeoDistance
{
    private const EARTH_RADIUS_KM = 6371.0;

    public static function validCoordinates(mixed $lat, mixed $lng): bool
    {
        if ($lat === null || $lng === null || $lat === '' || $lng === '') {
            return false;
        }
        if (!is_numeric($lat) || !is_numeric($lng)) {
            return false;
        }
        $latF = (float) $lat;
        $lngF = (float) $lng;

        return is_finite($latF) && is_finite($lngF)
            && $latF >= -90.0 && $latF <= 90.0
            && $lngF >= -180.0 && $lngF <= 180.0;
    }

    /**
     * Great-circle distance in kilometers using the Haversine formula.
     */
    public static function km(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);

        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
        $c = 2 * atan2(sqrt($a), sqrt(max(0.0, 1.0 - $a)));

        return round(self::EARTH_RADIUS_KM * $c, 2);
    }
}
