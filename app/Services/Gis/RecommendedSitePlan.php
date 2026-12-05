<?php

namespace App\Services\Gis;

/**
 * Recommended Site Plan (Physical Planning; user, 2026-12-03: "let's do the template first", from the KNUPDA
 * sketch of LKN/RES/RC/82/1504). Builds the drawing of one plot and the parts it is recommended to be split
 * into, in millimetres on the sheet, from beacon coordinates in metres (Minna / UTM Zone 32N).
 *
 * Input (all coordinates in metres):
 *   beacons   [['no' => 'K9645', 'e' => .., 'n' => ..], ...] round the plot
 *   parts     [['label' => 'A', 'ring' => [[e, n], ...]], ...] the recommended plots (optional)
 *   neighbours [side index => 'RES-RC-1982-272']   side i runs beacon i -> i+1
 *   features  [['side' => 0, 'type' => 'road'|'railway', 'name' => 'BARGERY ROAD', 'offset' => 10]]
 *   scale     0 = the largest usual scale that fits the frame
 *
 * The bearing labels follow the TDP / ArcMap rule used on the Application Plan print: distance inside along
 * the side, degrees outside where the upright text starts, minutes where it ends; bearing first beacon -> next.
 */
class RecommendedSitePlan
{
    public const FRAME_W = 170;   // mm
    public const FRAME_H = 150;
    public const PAD = 22;
    public const SCALES = [250, 500, 1000, 1250, 2000, 2500, 5000];

    public static function build(array $plan): array
    {
        $beacons = array_values(array_filter($plan['beacons'] ?? [], fn ($b) => is_numeric($b['e'] ?? null) && is_numeric($b['n'] ?? null)));
        $n = count($beacons);
        $fw = self::FRAME_W; $fh = self::FRAME_H;
        if ($n < 3) {
            return ['ok' => false, 'fw' => $fw, 'fh' => $fh, 'scale' => (int) ($plan['scale'] ?? 1000)];
        }

        $es = array_column($beacons, 'e'); $ns = array_column($beacons, 'n');
        $ce = (min($es) + max($es)) / 2; $cn = (min($ns) + max($ns)) / 2;
        $spanE = max($es) - min($es); $spanN = max($ns) - min($ns);
        $scale = (int) ($plan['scale'] ?? 0);
        if ($scale <= 0) {
            $scale = 5000;
            foreach (self::SCALES as $s) {
                if ($spanE * 1000 / $s <= $fw - 2 * self::PAD * 2.2 && $spanN * 1000 / $s <= $fh - 2 * self::PAD * 1.4) { $scale = $s; break; }
            }
        }
        $mm = fn ($e, $nn) => [round($fw / 2 + ($e - $ce) * 1000 / $scale, 2), round($fh / 2 - ($nn - $cn) * 1000 / $scale, 2)];
        $pts = array_map(fn ($b) => $mm($b['e'], $b['n']), $beacons);
        $gx = array_sum(array_column($pts, 0)) / $n; $gy = array_sum(array_column($pts, 1)) / $n;

        $sides = [];
        for ($i = 0; $i < $n; $i++) {
            $sides[] = self::side($beacons[$i], $beacons[($i + 1) % $n], $pts[$i], $pts[($i + 1) % $n], $gx, $gy, 2.4, true);
        }

        // Recommended parts: outline, letter + area in the middle, and each part side's length inside it.
        $parts = [];
        foreach ($plan['parts'] ?? [] as $p) {
            $ring = array_values(array_filter($p['ring'] ?? [], fn ($c) => is_numeric($c[0] ?? null) && is_numeric($c[1] ?? null)));
            if (count($ring) < 3) {
                continue;
            }
            $pp = array_map(fn ($c) => $mm($c[0], $c[1]), $ring);
            $cx = array_sum(array_column($pp, 0)) / count($pp); $cy = array_sum(array_column($pp, 1)) / count($pp);
            $labels = [];
            for ($i = 0, $m = count($ring); $i < $m; $i++) {
                $a = $ring[$i]; $b = $ring[($i + 1) % $m];
                $s = self::side(['e' => $a[0], 'n' => $a[1]], ['e' => $b[0], 'n' => $b[1]], $pp[$i], $pp[($i + 1) % $m], $cx, $cy, 2.6, false);
                $labels[] = ['d' => $s['d'], 'at' => $s['partDist'], 'rot' => $s['rot']];
            }
            $parts[] = ['label' => (string) ($p['label'] ?? ''), 'pts' => $pp, 'cx' => $cx, 'cy' => $cy, 'area' => self::area($ring), 'sides' => $labels];
        }

        // What lies beyond each side: the neighbouring file, set off outside the side's middle.
        $neighbours = [];
        foreach ($plan['neighbours'] ?? [] as $i => $label) {
            if (!isset($sides[$i]) || trim((string) $label) === '') {
                continue;
            }
            $s = $sides[$i];
            $neighbours[] = ['text' => (string) $label, 'at' => [$s['mid'][0] + $s['nx'] * 11, $s['mid'][1] + $s['ny'] * 11], 'rot' => $s['rot']];
        }

        // Roads and the railway: drawn parallel to a side, a set distance outside it, longer than the side.
        $features = [];
        foreach ($plan['features'] ?? [] as $f) {
            $i = (int) ($f['side'] ?? -1);
            if (!isset($sides[$i])) {
                continue;
            }
            $s = $sides[$i];
            $off = (float) ($f['offset'] ?? 12) * 1000 / $scale;
            $ext = 0.45;
            $p0 = $pts[$i]; $p1 = $pts[($i + 1) % $n];
            $line = fn ($o) => [
                $p0[0] - ($p1[0] - $p0[0]) * $ext + $s['nx'] * $o, $p0[1] - ($p1[1] - $p0[1]) * $ext + $s['ny'] * $o,
                $p1[0] + ($p1[0] - $p0[0]) * $ext + $s['nx'] * $o, $p1[1] + ($p1[1] - $p0[1]) * $ext + $s['ny'] * $o,
            ];
            $type = ($f['type'] ?? 'road') === 'railway' ? 'railway' : 'road';
            $width = $type === 'road' ? (float) ($f['width'] ?? 8) * 1000 / $scale : 0;
            $features[] = [
                'type' => $type,
                'name' => (string) ($f['name'] ?? ''),
                'lines' => $type === 'road' ? [$line($off), $line($off + $width)] : [$line($off)],
                // a road's name sits between its two lines; the railway's beside the track, outside it
                'label' => [$s['mid'][0] + $s['nx'] * ($type === 'road' ? $off + $width / 2 : $off + 4), $s['mid'][1] + $s['ny'] * ($type === 'road' ? $off + $width / 2 : $off + 4)],
                'rot' => $s['rot'],
            ];
        }

        $barM = 0; $barMm = 0;
        foreach ([5, 10, 20, 25, 50, 100, 200, 250, 500] as $m) {
            if ($m * 1000 / $scale <= 60) { $barM = $m; $barMm = round($m * 1000 / $scale, 2); }
        }

        return [
            'ok' => true, 'fw' => $fw, 'fh' => $fh, 'scale' => $scale, 'ce' => $ce, 'cn' => $cn,
            'pts' => $pts, 'gx' => $gx, 'gy' => $gy, 'beacons' => $beacons, 'sides' => $sides,
            'area' => self::area(array_map(fn ($b) => [$b['e'], $b['n']], $beacons)),
            'parts' => $parts, 'neighbours' => $neighbours, 'features' => $features,
            'barM' => $barM, 'barMm' => $barMm,
            'cmText' => '1cm to ' . rtrim(rtrim(number_format($scale / 100, 2), '0'), '.') . ' metres',
        ];
    }

    /** One side: length, upright rotation, outward normal, and the TDP label points. */
    private static function side(array $g0, array $g1, array $p0, array $p1, float $gx, float $gy, float $off, bool $bearing): array
    {
        $lx = $p1[0] - $p0[0]; $ly = $p1[1] - $p0[1]; $len = hypot($lx, $ly) ?: 1;
        $ux = $lx / $len; $uy = $ly / $len;
        $mid = [($p0[0] + $p1[0]) / 2, ($p0[1] + $p1[1]) / 2];
        $nx = -$uy; $ny = $ux;
        if (($mid[0] - $gx) * $nx + ($mid[1] - $gy) * $ny < 0) { $nx = -$nx; $ny = -$ny; }
        $rot = rad2deg(atan2($ly, $lx));
        if ($rot > 90) $rot -= 180; elseif ($rot < -90) $rot += 180;
        $fromA = cos(deg2rad($rot)) * $lx + sin(deg2rad($rot)) * $ly >= 0;
        $at = fn (float $t, float $o) => [$p0[0] + $lx * $t + $nx * $o, $p0[1] + $ly * $t + $ny * $o];
        $wcb = fmod(rad2deg(atan2($g1['e'] - $g0['e'], $g1['n'] - $g0['n'])) + 360, 360);
        $mins = (int) round($wcb * 60);
        $ext = 7;
        $out = [
            'd' => hypot($g1['e'] - $g0['e'], $g1['n'] - $g0['n']),
            'mid' => $mid, 'nx' => $nx, 'ny' => $ny, 'rot' => $rot,
            'dist' => $at(0.5, -$off),
            'partDist' => $at(0.5, -3.2),
            'extA' => [$p0[0] - $ux * $ext, $p0[1] - $uy * $ext, $p0[0], $p0[1]],
            'extB' => [$p1[0], $p1[1], $p1[0] + $ux * $ext, $p1[1] + $uy * $ext],
        ];
        if ($bearing) {
            $out += [
                'deg' => $at($fromA ? 0.12 : 0.88, 2.2), 'min' => $at($fromA ? 0.88 : 0.12, 2.2),
                'degText' => sprintf('%02d°', intdiv($mins, 60) % 360), 'minText' => sprintf("%02d'", $mins % 60),
            ];
        }

        return $out;
    }

    private static function area(array $ring): float
    {
        $a = 0; $m = count($ring);
        for ($i = 0; $i < $m; $i++) {
            $a += $ring[$i][0] * $ring[($i + 1) % $m][1] - $ring[($i + 1) % $m][0] * $ring[$i][1];
        }

        return abs($a) / 2;
    }

    /**
     * The template's sample: the KNUPDA sketch of LKN/RES/RC/82/1504 rebuilt from its bearings and lengths
     * (93°16' 47.02 m, 182°47' 57.70 m, 273°15' 47.19 m, back to the start), split into A and B where the
     * sketch splits it (30.06 m down the west side, 31.20 m down the east side).
     */
    public static function sample(): array
    {
        $go = fn ($p, $brg, $d) => [$p[0] + $d * sin(deg2rad($brg)), $p[1] + $d * cos(deg2rad($brg))];
        $k9645 = [441250.00, 1339180.00];
        $k9433 = $go($k9645, 93 + 16 / 60, 47.02);
        $k9434 = $go($k9433, 182 + 47 / 60, 57.70);
        $k9644 = $go($k9434, 273 + 15 / 60, 47.19);
        $along = function ($a, $b, $d) { $l = hypot($b[0] - $a[0], $b[1] - $a[1]); return [$a[0] + ($b[0] - $a[0]) * $d / $l, $a[1] + ($b[1] - $a[1]) * $d / $l]; };
        $w = $along($k9645, $k9644, 30.06);
        $e = $along($k9433, $k9434, 31.20);
        $b = fn ($no, $c) => ['no' => $no, 'e' => round($c[0], 3), 'n' => round($c[1], 3)];

        return [
            'details' => [
                'file_number' => 'RES-RC-1982-1504',
                'file_title' => '',
                'plot_no' => '',
                'district' => '',
                'lga' => '',
                'location' => '',
                'utm_sheet' => 'Part of UTM Sheet K-22',
                'layout' => 'Plot No. 3 LPKN 12',
                'purpose' => 'Subdivision into two plots (A and B)',
            ],
            'plan' => [
                'beacons' => [$b('K9645', $k9645), $b('K9433', $k9433), $b('K9434', $k9434), $b('K9644', $k9644)],
                'parts' => [
                    ['label' => 'A', 'ring' => [$k9645, $k9433, $e, $w]],
                    ['label' => 'B', 'ring' => [$w, $e, $k9434, $k9644]],
                ],
                'neighbours' => [0 => 'RES-RC-1982-272', 2 => 'RES-RC-1982-1466'],
                'features' => [
                    ['side' => 3, 'type' => 'road', 'name' => 'BARGERY ROAD', 'offset' => 9, 'width' => 8],
                    ['side' => 1, 'type' => 'railway', 'name' => 'RAILWAY LINE', 'offset' => 16],
                ],
                'scale' => 1000,
            ],
        ];
    }
}
