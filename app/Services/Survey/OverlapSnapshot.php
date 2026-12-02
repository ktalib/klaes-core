<?php

namespace App\Services\Survey;

/**
 * The snapshot of an overlap for the Overlap Report Sheet (user, 2026-12-01: "Plus a snapshot of the intercalation"):
 * an SVG drawn from the shapes in UTM metres. The plot being charted is shaded red and the existing plots it overlaps
 * blue, each with its number (the S/N on the sheet) (user, 2026-12-01: "the new one will be red and the existing ones
 * will be blue"); the shared area is hatched. North arrow and scale bar. Drawn on the server, so it prints as it shows.
 */
class OverlapSnapshot
{
    private const W = 640;
    private const H = 440;
    private const PAD = 48;
    public const NEW = '#dc2626';
    public const OLD = '#2563eb';
    /** The sheet's swatches for the existing plots: all blue now. */
    public const COLOURS = [self::OLD];

    /**
     * @param  array  $plot  GeoJSON Polygon of the plot being charted
     * @param  array<int, array{geometry: array, label: string, overlap?: string}>  $others  the existing plots, in S/N order
     * @param  string|null  $plotLabel  file no. / plot no. of the plot being charted
     */
    public function svg(array $plot, array $others, ?string $plotLabel = null): ?string
    {
        $outer = $plot['coordinates'][0] ?? null;
        if (($plot['type'] ?? null) !== 'Polygon' || ! is_array($outer) || count($outer) < 4) {
            return null;
        }
        $zone = (int) floor(((array_sum(array_column($outer, 0)) / count($outer)) + 180) / 6) + 1;
        $me = $this->rings($plot, $zone);
        $them = [];
        foreach ($others as $i => $o) {
            if ($r = $this->rings($o['geometry'] ?? [], $zone)) {
                $them[$i] = ['rings' => $r, 'label' => $o['label'], 'overlap' => $o['overlap'] ?? null];
            }
        }

        // The view: the plot being charted and the plots it overlaps, with a margin.
        $pts = array_merge(...array_merge($me, ...array_column($them, 'rings')));
        $xs = array_column($pts, 0);
        $ys = array_column($pts, 1);
        [$minX, $maxX, $minY, $maxY] = [min($xs), max($xs), min($ys), max($ys)];
        $span = max($maxX - $minX, $maxY - $minY, 1.0);
        $s = min((self::W - 2 * self::PAD) / max($maxX - $minX, $span * 0.05), (self::H - 2 * self::PAD) / max($maxY - $minY, $span * 0.05));
        $ox = (self::W - ($maxX - $minX) * $s) / 2;
        $oy = (self::H - ($maxY - $minY) * $s) / 2;
        $p = fn (array $c) => round($ox + ($c[0] - $minX) * $s, 1) . ',' . round(self::H - ($oy + ($c[1] - $minY) * $s), 1);
        $path = fn (array $rings) => implode(' ', array_map(fn ($r) => 'M' . implode(' L', array_map($p, $r)) . ' Z', $rings));

        $mePath = $path($me);
        $out = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . self::W . ' ' . self::H . '" width="100%" role="img" aria-label="Snapshot of the overlap">'
            . '<defs><clipPath id="ovr-me"><path d="' . $mePath . '" clip-rule="evenodd"/></clipPath>'
            . '<pattern id="ovr-hatch" width="6" height="6" patternUnits="userSpaceOnUse" patternTransform="rotate(45)"><line x1="0" y1="0" x2="0" y2="6" stroke="#7f1d1d" stroke-width="1.6"/></pattern></defs>'
            . '<rect width="100%" height="100%" fill="#f8fafc"/>';

        // Existing plots shaded blue, the new plot shaded red over them; the shared area is hatched.
        foreach ($them as $t) {
            $out .= '<path d="' . $path($t['rings']) . '" fill="' . self::OLD . '" fill-opacity="0.35" stroke="' . self::OLD . '" stroke-width="2" fill-rule="evenodd"/>';
        }
        $out .= '<path d="' . $mePath . '" fill="' . self::NEW . '" fill-opacity="0.4" stroke="' . self::NEW . '" stroke-width="2.6" fill-rule="evenodd"/>';
        foreach ($them as $t) {
            $out .= '<path d="' . $path($t['rings']) . '" clip-path="url(#ovr-me)" fill="url(#ovr-hatch)" fill-rule="evenodd"/>';
        }

        // Labels (user, 2026-12-01: "add labels to the snapshot", then "they are touching each other"): one label per
        // plot, its S/N ("NEW" for the plot being charted) beside its file no. / plot no. and, for an existing plot, the
        // area it shares. No label covers another: a crowded one moves aside, with a line back to its plot.
        $blocks = [['at' => $p($this->middle($me[0])), 'badge' => 'NEW', 'colour' => self::NEW, 'lines' => [$plotLabel ?: 'New charting']]];
        foreach ($them as $i => $t) {
            $blocks[] = ['at' => $p($this->middle($t['rings'][0])), 'badge' => (string) ($i + 1), 'colour' => self::OLD,
                'lines' => array_values(array_filter([$t['label'], $t['overlap'] ? 'Overlap ' . $t['overlap'] : null]))];
        }
        $out .= $this->placeLabels($blocks);

        // North arrow (UTM grid north) and a scale bar of a round length.
        $out .= '<g transform="translate(' . (self::W - 30) . ',18)"><path d="M0,0 L7,20 L0,15 L-7,20 Z" fill="#111827"/><text x="0" y="33" text-anchor="middle" font-size="12" font-weight="700" fill="#111827">N</text></g>';
        $metres = $this->roundLength(($span * 0.3));
        $px = round($metres * $s, 1);
        $out .= '<g transform="translate(14,' . (self::H - 16) . ')"><rect x="0" y="-6" width="' . $px . '" height="6" fill="#111827"/><rect x="' . round($px / 2, 1) . '" y="-6" width="' . round($px / 2, 1) . '" height="6" fill="#fff" stroke="#111827"/>'
            . '<text x="0" y="-10" font-size="11" fill="#111827">0</text><text x="' . $px . '" y="-10" font-size="11" text-anchor="end" fill="#111827">' . $metres . ' m</text></g>';

        return $out . '</svg>';
    }

    /** The polygon's rings in UTM metres, or [] if it is not a polygon. */
    private function rings(array $g, int $zone): array
    {
        if (($g['type'] ?? null) !== 'Polygon' || empty($g['coordinates'][0])) {
            return [];
        }
        $out = [];
        foreach ($g['coordinates'] as $ring) {
            if (is_array($ring) && count($ring) >= 4) {
                $out[] = array_map(fn ($c) => PolygonMeasures::utm((float) $c[0], (float) $c[1], $zone), $ring);
            }
        }

        return $out;
    }

    private function middle(array $ring): array
    {
        return [array_sum(array_column($ring, 0)) / count($ring), array_sum(array_column($ring, 1)) / count($ring)];
    }

    /**
     * Draw the labels so none covers another (user, 2026-12-01: "they are touching each other"). Each label is tried on
     * its plot's middle first, then further out in eight directions; a label set aside gets a thin line and a dot back
     * to its plot. NEW first, then the existing plots in S/N order.
     *
     * @param array<int, array{at:string, badge:string, colour:string, lines:array<int,string>}> $blocks
     */
    private function placeLabels(array $blocks): string
    {
        // Kept clear: the north arrow (top right) and the scale bar (bottom left).
        $taken = [[self::W - 44, 0, self::W, 56], [0, self::H - 40, 230, self::H]];
        $anchors = array_map(fn ($b) => array_map('floatval', explode(',', $b['at'])), $blocks);
        // Does box $r come within 4 px of any box in $in (passed in: an arrow fn would keep only the first $taken)?
        $hits = fn (array $r, array $in) => (bool) array_filter($in, fn ($t) => $r[0] < $t[2] + 4 && $r[2] + 4 > $t[0] && $r[1] < $t[3] + 4 && $r[3] + 4 > $t[1]);
        $leaders = $boxes = '';

        foreach ($blocks as $k => $b) {
            [$ax, $ay] = $anchors[$k];
            $bw = 10 + 7.5 * mb_strlen($b['badge']);
            $tw = max(array_map(fn ($l) => 6.6 * mb_strlen($l), $b['lines'] ?: ['']));
            $w = 6 + $bw + ($b['lines'] ? 6 + $tw : 0) + 6;
            $h = max(26, 15 * count($b['lines']) + 10);
            // Other plots' dots stay visible too.
            $dots = array_map(fn ($a) => [$a[0] - 4, $a[1] - 4, $a[0] + 4, $a[1] + 4], array_diff_key($anchors, [$k => 1]));

            $pick = null;
            foreach ([0, 26, 48, 72, 98, 126, 156, 190, 226, 266, 310] as $d) {
                foreach ([0, 180, 90, 270, 45, 135, 225, 315] as $deg) {
                    $cx = $ax + cos(deg2rad($deg)) * $d * 1.5;
                    $cy = $ay + sin(deg2rad($deg)) * $d;
                    $r = [$cx - $w / 2, $cy - $h / 2, $cx + $w / 2, $cy + $h / 2];
                    if ($r[0] < 4 || $r[1] < 4 || $r[2] > self::W - 4 || $r[3] > self::H - 4) continue;
                    if (! $hits($r, array_merge($taken, $dots))) { $pick = [$r, $d]; break 2; }
                    if ($d === 0) break;   // the middle is one spot, not eight
                }
            }
            if (! $pick) {   // nowhere free: keep it on its plot, inside the picture
                $cx = min(max($ax, $w / 2 + 4), self::W - $w / 2 - 4);
                $cy = min(max($ay, $h / 2 + 4), self::H - $h / 2 - 4);
                $pick = [[$cx - $w / 2, $cy - $h / 2, $cx + $w / 2, $cy + $h / 2], 0];
            }
            [$r, $d] = $pick;
            $taken[] = $r;

            if ($d > 0) {
                $ex = min(max($ax, $r[0]), $r[2]);
                $ey = min(max($ay, $r[1]), $r[3]);
                $leaders .= '<line x1="' . round($ax, 1) . '" y1="' . round($ay, 1) . '" x2="' . round($ex, 1) . '" y2="' . round($ey, 1) . '" stroke="' . $b['colour'] . '" stroke-width="1.2"/>';
            }
            $leaders .= '<circle cx="' . round($ax, 1) . '" cy="' . round($ay, 1) . '" r="3" fill="' . $b['colour'] . '" stroke="#fff" stroke-width="1"/>';

            $g = '<g transform="translate(' . round($r[0], 1) . ',' . round($r[1], 1) . ')">'
                . '<rect width="' . round($w, 1) . '" height="' . $h . '" rx="4" fill="#fff" fill-opacity="0.95" stroke="' . $b['colour'] . '" stroke-width="1.3"/>'
                . '<rect x="6" y="' . round(($h - 18) / 2, 1) . '" width="' . round($bw, 1) . '" height="18" rx="9" fill="' . $b['colour'] . '"/>'
                . '<text x="' . round(6 + $bw / 2, 1) . '" y="' . round($h / 2 + 4.3, 1) . '" text-anchor="middle" font-size="12" font-weight="700" fill="#fff">' . e($b['badge']) . '</text>';
            $top = $h / 2 - (count($b['lines']) - 1) * 7.5;
            foreach ($b['lines'] as $n => $line) {
                $g .= '<text x="' . round(12 + $bw, 1) . '" y="' . round($top + $n * 15 + 4, 1) . '" font-size="11.5" font-weight="700" fill="'
                    . (str_starts_with($line, 'Overlap ') ? '#b91c1c' : $b['colour']) . '">' . e($line) . '</text>';
            }
            $boxes .= $g . '</g>';
        }

        return $leaders . $boxes;
    }

    /** 1, 2, 5, 10, 20, 50 … metres: the round length nearest below. */
    private function roundLength(float $m): int
    {
        $m = max($m, 1);
        $base = 10 ** floor(log10($m));
        foreach ([5, 2, 1] as $k) {
            if ($k * $base <= $m) {
                return (int) ($k * $base);
            }
        }

        return (int) $base;
    }
}
