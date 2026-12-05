<?php

namespace App\Services\Survey\Gdb;

use InvalidArgumentException;

/**
 * OGC Well-Known Binary (what SQL Server's geometry.STAsBinary() returns, always 2D) to a GeoJSON geometry
 * array. Coordinates stay in the class's own system; the map reprojects them (survey-plan-check.js toLatLon).
 */
class Wkb
{
    private string $b;
    private int $p = 0;
    private bool $le = true;

    public static function toGeoJson(?string $wkb): ?array
    {
        if ($wkb === null || $wkb === '') {
            return null;
        }
        $r = new self();
        $r->b = $wkb;

        return $r->geometry();
    }

    private function geometry(): array
    {
        $this->le = ord($this->b[$this->p]) === 1;
        $this->p++;
        $type = $this->uint() % 1000;   // ISO Z/M codes (1001…) are read as 2D; STAsBinary never sends them

        switch ($type) {
            case 1: return ['type' => 'Point', 'coordinates' => $this->point()];
            case 2: return ['type' => 'LineString', 'coordinates' => $this->points()];
            case 3: return ['type' => 'Polygon', 'coordinates' => $this->rings()];
            case 4: return ['type' => 'MultiPoint', 'coordinates' => array_map(fn ($g) => $g['coordinates'], $this->parts())];
            case 5: return ['type' => 'MultiLineString', 'coordinates' => array_map(fn ($g) => $g['coordinates'], $this->parts())];
            case 6: return ['type' => 'MultiPolygon', 'coordinates' => array_map(fn ($g) => $g['coordinates'], $this->parts())];
            case 7: return ['type' => 'GeometryCollection', 'geometries' => $this->parts()];
        }

        throw new InvalidArgumentException("WKB geometry type {$type} is not supported");
    }

    private function uint(): int
    {
        $v = unpack($this->le ? 'V' : 'N', substr($this->b, $this->p, 4))[1];
        $this->p += 4;

        return $v;
    }

    private function double(): float
    {
        $raw = substr($this->b, $this->p, 8);
        $this->p += 8;

        return unpack($this->le ? 'e' : 'E', $raw)[1];
    }

    private function point(): array
    {
        return [$this->double(), $this->double()];
    }

    private function points(): array
    {
        $n = $this->uint();
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $out[] = $this->point();
        }

        return $out;
    }

    private function rings(): array
    {
        $n = $this->uint();
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $out[] = $this->points();
        }

        return $out;
    }

    private function parts(): array
    {
        $n = $this->uint();
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $out[] = $this->geometry();
        }

        return $out;
    }

    /**
     * GeoJSON geometry to WKT, for writing a shape into SQL Server (geometry::STGeomFromText). Coordinates are written
     * as given (the class's own coordinate system); polygon rings are closed if they are not.
     */
    public static function geoJsonToWkt(array $g): string
    {
        $num = function ($c): string {
            if (! is_array($c) || count($c) < 2 || ! is_numeric($c[0]) || ! is_numeric($c[1])) {
                throw new \InvalidArgumentException('A coordinate is not a pair of numbers.');
            }

            return sprintf('%.4F %.4F', $c[0], $c[1]);
        };
        $line = fn (array $cs) => '(' . implode(', ', array_map($num, $cs)) . ')';
        $ring = function (array $cs) use ($line) {
            if (count($cs) < 3) {
                throw new \InvalidArgumentException('A polygon needs at least three corners.');
            }
            if ($cs[0] !== end($cs)) {
                $cs[] = $cs[0];
            }

            return $line($cs);
        };
        $poly = fn (array $rings) => '(' . implode(', ', array_map($ring, $rings)) . ')';
        $c = $g['coordinates'] ?? null;

        return match ($g['type'] ?? '') {
            'Point' => 'POINT (' . $num($c) . ')',
            'MultiPoint' => 'MULTIPOINT (' . implode(', ', array_map(fn ($p) => '(' . $num($p) . ')', $c)) . ')',
            'LineString' => 'LINESTRING ' . $line($c),
            'MultiLineString' => 'MULTILINESTRING (' . implode(', ', array_map($line, $c)) . ')',
            'Polygon' => 'POLYGON ' . $poly($c),
            'MultiPolygon' => 'MULTIPOLYGON (' . implode(', ', array_map($poly, $c)) . ')',
            default => throw new \InvalidArgumentException('Unknown shape type.'),
        };
    }
}
