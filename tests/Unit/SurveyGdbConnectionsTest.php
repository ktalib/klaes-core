<?php

namespace Tests\Unit;

use App\Services\Survey\Gdb\DatabaseConnections;
use App\Services\Survey\Gdb\Wkb;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Data Catalog > Database Connections (2026-11-27): geometry decoding and the rules a saved connection must keep. */
class SurveyGdbConnectionsTest extends TestCase
{
    private function wkbPoint(float $x, float $y): string
    {
        return pack('CVee', 1, 1, $x, $y);
    }

    public function test_wkb_point_polygon_and_multipolygon_decode_to_geojson(): void
    {
        $this->assertSame(['type' => 'Point', 'coordinates' => [448895.5, 1326633.25]], Wkb::toGeoJson($this->wkbPoint(448895.5, 1326633.25)));

        $ring = [[0, 0], [10, 0], [10, 10], [0, 0]];
        $poly = pack('CVVV', 1, 3, 1, count($ring)) . implode('', array_map(fn ($p) => pack('ee', $p[0], $p[1]), $ring));
        $this->assertSame(['type' => 'Polygon', 'coordinates' => [[[0.0, 0.0], [10.0, 0.0], [10.0, 10.0], [0.0, 0.0]]]], Wkb::toGeoJson($poly));

        $multi = pack('CVV', 1, 6, 2) . $poly . $poly;
        $g = Wkb::toGeoJson($multi);
        $this->assertSame('MultiPolygon', $g['type']);
        $this->assertCount(2, $g['coordinates']);

        // Big-endian (XDR) points decode the same.
        $this->assertSame(['type' => 'Point', 'coordinates' => [1.5, -2.0]], Wkb::toGeoJson(pack('CNEE', 0, 1, 1.5, -2.0)));
        $this->assertNull(Wkb::toGeoJson(null));
    }

    private function refused(array $in): array
    {
        try {
            app(DatabaseConnections::class)->validated($in);
        } catch (ValidationException $e) {
            return $e->errors();
        }
        $this->fail('Expected the connection settings to be refused: ' . json_encode($in));
    }

    public function test_sa_and_unknown_servers_are_refused(): void
    {
        $e = $this->refused(['instance' => 'DC-01\\SQLEXPRESS', 'auth' => 'database', 'username' => 'SA', 'password' => 'x']);
        $this->assertArrayHasKey('username', $e);

        $e = $this->refused(['instance' => 'SOMEWHERE\\SQL', 'auth' => 'database', 'username' => 'reader', 'password' => 'x']);
        $this->assertArrayHasKey('instance', $e);

        $e = $this->refused(['instance' => 'SOMEWHERE\\SQL', 'auth' => 'klaes']);
        $this->assertArrayHasKey('auth', $e);
    }

    public function test_klaes_databases_are_never_opened_from_the_catalog(): void
    {
        foreach ([config('database.connections.sqlsrv.database'), config('database.connections.gdb.database'), 'master'] as $db) {
            $e = $this->refused(['instance' => 'DC-01\\SQLEXPRESS', 'auth' => 'klaes', 'database' => $db]);
            $this->assertArrayHasKey('database', $e, "{$db} must be refused");
        }
        $e = $this->refused(['instance' => 'DC-01\\SQLEXPRESS', 'auth' => 'klaes', 'database' => 'ABIALGMODEL']);
        $this->assertArrayHasKey('database', $e, 'the KLAES login opens only the allowed geodatabases');
    }

    public function test_the_klaes_login_may_open_an_allowed_geodatabase(): void
    {
        $clean = app(DatabaseConnections::class)->validated(['instance' => 'dc-01\\sqlexpress', 'auth' => 'klaes', 'database' => 'SectionalTitlingDB']);
        $this->assertSame('klaes', $clean['auth']);
        $this->assertSame('SectionalTitlingDB', $clean['database']);
    }
}
