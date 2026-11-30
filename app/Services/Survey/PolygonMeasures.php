<?php

namespace App\Services\Survey;

/**
 * Area and perimeter of a polygon given in longitude / latitude, in grid metres (UTM, the zone of the shape), as the
 * survey maps measure a plot (survey-plan-check.js areaOf). Used to fill the read-only Area / Perimeter of a Charting
 * layer (Physical Planning) on save (2026-11-29). The UTM forward is the Krüger series on WGS 84: within a millimetre
 * of proj4 for a plot; the Minna datum shift moves a plot, it does not change its size.
 */
class PolygonMeasures
{
    /** ['area_sqm' => m², 'perimeter_m' => m] (outer ring less any holes; perimeter of the outer ring), or null. */
    public static function of(?array $geometry): ?array
    {
        if (($geometry['type'] ?? null) !== 'Polygon' || empty($geometry['coordinates'][0]) || count($geometry['coordinates'][0]) < 4) return null;
        $outer = $geometry['coordinates'][0];
        $lon = array_sum(array_column($outer, 0)) / count($outer);
        $zone = (int) floor(($lon + 180) / 6) + 1;
        $area = 0.0;
        $perimeter = 0.0;
        foreach (array_values($geometry['coordinates']) as $i => $ring) {
            $p = array_map(fn ($c) => self::utm((float) $c[0], (float) $c[1], $zone), $ring);
            $a = 0.0;
            for ($k = 0, $n = count($p); $k < $n - 1; $k++) {
                $a += $p[$k][0] * $p[$k + 1][1] - $p[$k + 1][0] * $p[$k][1];
                if ($i === 0) $perimeter += hypot($p[$k + 1][0] - $p[$k][0], $p[$k + 1][1] - $p[$k][1]);
            }
            $area += ($i === 0 ? 1 : -1) * abs($a) / 2;
        }

        return ['area_sqm' => round(max(0, $area), 2), 'perimeter_m' => round($perimeter, 2)];
    }

    /** WGS 84 longitude / latitude to UTM easting / northing in the given zone (northern hemisphere false northing 0). */
    public static function utm(float $lon, float $lat, int $zone): array
    {
        $a = 6378137.0;
        $f = 1 / 298.257223563;
        $k0 = 0.9996;
        $n = $f / (2 - $f);
        $A = $a / (1 + $n) * (1 + $n * $n / 4 + $n ** 4 / 64);
        $al = [$n / 2 - 2 * $n ** 2 / 3 + 5 * $n ** 3 / 16, 13 * $n ** 2 / 48 - 3 * $n ** 3 / 5, 61 * $n ** 3 / 240];
        $phi = deg2rad($lat);
        $lam = deg2rad($lon - ($zone * 6 - 183));
        $e = 2 * sqrt($n) / (1 + $n);
        $t = sinh(atanh(sin($phi)) - $e * atanh($e * sin($phi)));
        $xi = atan2($t, cos($lam));
        $eta = atanh(sin($lam) / sqrt(1 + $t * $t));
        $x = $eta;
        $y = $xi;
        foreach ($al as $j => $c) {
            $k = 2 * ($j + 1);
            $x += $c * cos($k * $xi) * sinh($k * $eta);
            $y += $c * sin($k * $xi) * cosh($k * $eta);
        }

        return [500000 + $k0 * $A * $x, ($lat < 0 ? 10000000 : 0) + $k0 * $A * $y];
    }
}
