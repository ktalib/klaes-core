<?php

namespace App\Services\Survey;

use App\Models\Survey\SurveyPlanUpload as Plan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Access road on a survey plan (Kunle, 2026-11-22): every plot has one, on one, two or three of its sides. The sides
 * are kept in the plan's plot_data as road_sides (side i runs from beacon i to the next, the last back to the first),
 * set by the road drawn on the Digital Plotting map or ticked on the Plan pop-up. On the prints the road is drawn as
 * double lines outside those sides with ACCESS ROAD written between them (Ministry samples), and the corner lines
 * stop at the plot there instead of running on into the road.
 */
class PlanAccessRoad
{
    public const LABEL = 'ACCESS ROAD';

    /** On the sheet (mm): from the plot side to the road's near line (clear of the bearings), and the road's width. */
    public const GAP = 4.5;
    public const WIDTH = 6.0;

    /** How far the road runs on past the plot's corners (mm). */
    public const RUN_ON = 10.0;

    /**
     * The road's own settings (Kunle, 2026-11-23: the label between the two lines, or moved above / below the road an
     * offset from it): its label (blank = none), width on the ground (metres; none = the sheet's 6 mm), where the label
     * goes, how far from the road's edge (metres) and the text size (pt on the map; 11 = the print's own size). Set on
     * the Digital Plotting map (Road properties) or on the Plan pop-up; kept in plot_data.road_style.
     */
    public const STYLE = ['label' => self::LABEL, 'width_m' => null, 'pos' => 'centre', 'offset_m' => 0, 'size' => 11];

    public const POSITIONS = ['centre' => 'Between the two lines', 'above' => 'Above the road', 'below' => 'Below the road'];

    public static function style(Plan $plan): array
    {
        return self::cleanStyle(((array) $plan->plot_data)['road_style'] ?? []);
    }

    /** Settings checked: anything missing or out of range takes the default. */
    public static function cleanStyle($in): array
    {
        $in = (array) $in;
        $num = fn ($v, $lo, $hi) => is_numeric($v) && (float) $v >= $lo && (float) $v <= $hi ? round((float) $v, 2) : null;
        $label = array_key_exists('label', $in) && $in['label'] !== null ? mb_substr(trim(preg_replace('/\s+/u', ' ', (string) $in['label'])), 0, 60) : self::LABEL;

        return [
            'label' => $label,
            'width_m' => $num($in['width_m'] ?? null, 2, 100),
            'pos' => array_key_exists((string) ($in['pos'] ?? ''), self::POSITIONS) ? (string) $in['pos'] : 'centre',
            'offset_m' => $num($in['offset_m'] ?? null, 0, 200) ?? 0,
            'size' => $num($in['size'] ?? null, 6, 40) ?? 11,
        ];
    }

    /** The Plan pop-up's road settings (road_label, road_width, road_pos, road_offset, road_size) kept on the plan. */
    public static function saveStyleFromForm(Plan $plan, array $in): void
    {
        if (! array_key_exists('road_pos', $in)) return;   // a form without them
        $style = self::cleanStyle(['label' => $in['road_label'] ?? '', 'width_m' => $in['road_width'] ?? null, 'pos' => $in['road_pos'] ?? null,
            'offset_m' => $in['road_offset'] ?? null, 'size' => $in['road_size'] ?? null]);
        $pd = (array) $plan->plot_data;
        if (self::cleanStyle($pd['road_style'] ?? []) === $style) return;
        $before = $pd['road_style'] ?? null;
        $pd['road_style'] = $style;
        $plan->plot_data = $pd;
        $plan->timestamps = false;
        $plan->saveQuietly();
        Log::info('Survey plan access road settings saved', ['plan' => $plan->upload_ref, 'by' => Auth::id(), 'before' => $before, 'after' => $style]);
    }

    /** The plan's beacons that have X / Y, in order, a closing repeat of the first dropped. */
    public static function beacons(Plan $plan): array
    {
        $b = $plan->referenceBeacons->filter(fn ($x) => is_numeric($x->coord_x) && is_numeric($x->coord_y))->values()->all();
        $n = count($b);
        if ($n > 2 && abs($b[0]->coord_x - $b[$n - 1]->coord_x) < 0.001 && abs($b[0]->coord_y - $b[$n - 1]->coord_y) < 0.001) array_pop($b);

        return $b;
    }

    /** The plot's sides for the pop-up (from, to, metres); none until three beacons are plotted. */
    public static function sides(Plan $plan): array
    {
        $b = self::beacons($plan);
        $n = count($b);
        if ($n < 3) return [];
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $a = $b[$i];
            $c = $b[($i + 1) % $n];
            $out[] = [
                'from' => (string) $a->beacon_no !== '' ? (string) $a->beacon_no : 'X' . ($i + 1),
                'to' => (string) $c->beacon_no !== '' ? (string) $c->beacon_no : 'X' . (($i + 1) % $n + 1),
                'm' => round(hypot($c->coord_x - $a->coord_x, $c->coord_y - $a->coord_y), 2),
            ];
        }

        return $out;
    }

    /** The road sides saved on the plan. */
    public static function selected(Plan $plan): array
    {
        return self::cleanSides(((array) $plan->plot_data)['road_sides'] ?? [], count(self::sides($plan)));
    }

    /** Side numbers from a list or a comma list: whole numbers below $n, each once, in order. */
    public static function cleanSides($in, int $n): array
    {
        if (is_string($in)) $in = trim($in) === '' ? [] : explode(',', $in);
        $out = [];
        foreach (array_slice((array) $in, 0, 200) as $i) {
            if (is_numeric($i) && (float) $i === (float) (int) $i && (int) $i >= 0 && (int) $i < $n) $out[] = (int) $i;
        }
        $out = array_values(array_unique($out));
        sort($out);

        return $out;
    }

    /**
     * The sides ticked on a Plan pop-up (a comma list), checked and kept on the plan. A plotted plot needs at least
     * one: there is no plot without an access road (Kunle). Call before saving the pop-up's other entries.
     */
    public static function saveFromForm(Plan $plan, $input): void
    {
        $n = count(self::sides($plan));
        if ($n === 0) return;
        $sides = self::cleanSides($input ?? '', $n);
        if (! $sides) {
            throw ValidationException::withMessages(['road_sides' => 'Tick the side(s) the access road runs along: every plot has at least one.']);
        }
        $pd = (array) $plan->plot_data;
        if (($pd['road_sides'] ?? null) === $sides) return;
        $before = $pd['road_sides'] ?? null;
        $pd['road_sides'] = $sides;
        $plan->plot_data = $pd;
        $plan->timestamps = false;
        $plan->saveQuietly();
        Log::info('Survey plan access road sides saved', ['plan' => $plan->upload_ref, 'by' => Auth::id(), 'before' => $before, 'after' => $sides]);
    }

    /**
     * The road on a print. $pts: the plot's corners on the sheet (mm, y down), in order; $sides: the print's sides,
     * each with its corner lines extA / extB, which are taken out at the road (the road side's own and the
     * neighbours' that would run on into it). Returns the road's lines (lists of points; the near and far line of
     * each stretch of road), its labels (x, y, rotation, side) and where the road's beacons' numbers go inside the
     * plot (by beacon: x, y, anchor).
     */
    public static function drawing(array $pts, array &$sides, array $roadSides, array $style = [], int $scale = 0, float $font = 2.4): array
    {
        // The road's settings on the sheet (mm): its width at the print's scale (never narrower than its label when
        // the label is between the lines), the label's text and size, and where it goes.
        $st = self::cleanStyle($style);
        $font = round($font * $st['size'] / 11, 2);
        $mmPerM = $scale > 0 ? 1000 / $scale : self::WIDTH / 10;
        $W = $st['width_m'] ? $st['width_m'] * $mmPerM : self::WIDTH;
        $W = min(40, max($st['pos'] === 'centre' && $st['label'] !== '' ? $font * 1.6 : 1.5, $W));
        $off = $st['offset_m'] * $mmPerM;
        $none = ['lines' => [], 'labels' => [], 'inside' => []];
        $n = count($pts);
        if ($n > 2 && abs($pts[0][0] - $pts[$n - 1][0]) < 1e-6 && abs($pts[0][1] - $pts[$n - 1][1]) < 1e-6) $n--;
        $roadSides = array_values(array_filter($roadSides, fn ($i) => $i < $n));
        if ($n < 3 || ! $roadSides) return $none;

        $P = array_slice($pts, 0, $n);
        $A = 0;
        for ($i = 0; $i < $n; $i++) $A += $P[$i][0] * $P[($i + 1) % $n][1] - $P[($i + 1) % $n][0] * $P[$i][1];
        $U = [];
        $N = [];
        for ($i = 0; $i < $n; $i++) {
            $a = $P[$i];
            $b = $P[($i + 1) % $n];
            $len = hypot($b[0] - $a[0], $b[1] - $a[1]) ?: 1;
            $U[$i] = [($b[0] - $a[0]) / $len, ($b[1] - $a[1]) / $len];
            // Outward: on the right of the side when the corners go round anticlockwise (in the sheet's own axes).
            $N[$i] = $A > 0 ? [$U[$i][1], -$U[$i][0]] : [-$U[$i][1], $U[$i][0]];
        }

        $on = array_flip($roadSides);
        foreach ($roadSides as $j) {
            unset($sides[$j]['extA'], $sides[$j]['extB'], $sides[($j - 1 + $n) % $n]['extB'], $sides[($j + 1) % $n]['extA']);
        }

        // Stretches of road: consecutive road sides together, the whole way round when every side is on a road.
        $all = count($roadSides) === $n;
        $runs = [];
        if ($all) {
            $runs[] = range(0, $n - 1);
        } else {
            foreach ($roadSides as $j) {
                if (isset($on[($j - 1 + $n) % $n])) continue;
                $run = [$j];
                for ($k = ($j + 1) % $n; isset($on[$k]); $k = ($k + 1) % $n) $run[] = $k;
                $runs[] = $run;
            }
        }

        $at = fn (array $p, array $v, float $d, array $u = [0, 0], float $e = 0) => [round($p[0] + $v[0] * $d + $u[0] * $e, 2), round($p[1] + $v[1] * $d + $u[1] * $e, 2)];
        $lines = [];
        foreach ([self::GAP, self::GAP + $W] as $d) {
            foreach ($runs as $run) {
                $first = $run[0];
                $last = end($run);
                $line = $all ? [] : [$at($P[$first], $N[$first], $d, $U[$first], -self::RUN_ON)];
                // Where two road sides meet, the lines meet at a mitre (cut back at a very sharp corner).
                foreach ($all ? $run : array_slice($run, 1) as $b) {
                    $a = ($b - 1 + $n) % $n;
                    $den = 1 + $N[$a][0] * $N[$b][0] + $N[$a][1] * $N[$b][1];
                    if ($den < 0.3) {
                        $line[] = $at($P[$b], $N[$a], $d);
                        $line[] = $at($P[$b], $N[$b], $d);
                    } else {
                        $line[] = $at($P[$b], [($N[$a][0] + $N[$b][0]) / $den, ($N[$a][1] + $N[$b][1]) / $den], $d);
                    }
                }
                $line[] = $all ? $line[0] : $at($P[($last + 1) % $n], $N[$last], $d, $U[$last], self::RUN_ON);
                $lines[] = $line;
            }
        }

        $labels = [];
        foreach ($st['label'] === '' ? [] : $roadSides as $i) {
            $mid = [($P[$i][0] + $P[($i + 1) % $n][0]) / 2, ($P[$i][1] + $P[($i + 1) % $n][1]) / 2];
            $rot = rad2deg(atan2($U[$i][1], $U[$i][0]));
            if ($rot > 90) $rot -= 180; elseif ($rot < -90) $rot += 180;
            $d = self::GAP + $W / 2;
            if ($st['pos'] !== 'centre') {
                // Above / below as the label reads: the text's "up" on the sheet (y down) against the road's outward side.
                $r = deg2rad($rot);
                $upOut = (sin($r) * $N[$i][0] - cos($r) * $N[$i][1]) > 0;
                $far = ($st['pos'] === 'above') === $upOut;   // the label goes on the road's far side (away from the plot)
                $d = $far ? self::GAP + $W + $off + $font * 0.75 : self::GAP - $off - $font * 0.75;
            }
            [$x, $y] = $at($mid, $N[$i], $d);
            $labels[] = ['x' => $x, 'y' => $y, 'rot' => round($rot, 2), 'side' => $i, 'text' => $st['label'], 'font' => $font];
        }

        // The beacons at the road: their numbers go inside the plot, just in from the corner along the line that halves
        // it, off the road's lines. By beacon: x, y (baseline) and the text's anchor.
        $inside = [];
        foreach ($roadSides as $i) {
            foreach ([$i, ($i + 1) % $n] as $v) {
                if (isset($inside[$v])) continue;
                $prev = ($v - 1 + $n) % $n;
                $bx = -($N[$prev][0] + $N[$v][0]);
                $by = -($N[$prev][1] + $N[$v][1]);
                $bl = hypot($bx, $by);
                [$bx, $by] = $bl > 0.2 ? [$bx / $bl, $by / $bl] : [-$N[$v][0], -$N[$v][1]];
                $inside[$v] = [
                    'x' => round($P[$v][0] + $bx * 2.4, 2),
                    'y' => round($P[$v][1] + $by * 2.4 + ($by > 0 ? 2.2 : -0.4), 2),
                    'anchor' => $bx >= 0 ? 'start' : 'end',
                ];
            }
        }

        return ['lines' => $lines, 'labels' => $labels, 'inside' => $inside];
    }
}
