<?php

namespace App\Http\Controllers\Survey;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Layer Properties kept in KLAES (user, 2026-11-24): each person's settings for the layers of the survey maps (scale
 * range, symbology, transparency, field order and visibility, labels, layer name), so they follow the person to any
 * computer. Keyed by the Layers panel's key. The KN-MLPP-SG portal has its own owner (SurveyorPortal subclass).
 */
class MapLayerSettingsController extends Controller
{
    public const MAX_BYTES = 20000;

    /** Whose settings: ['user', id] for KLAES staff (the portal controller overrides this). */
    protected function owner(): array
    {
        abort_unless(Auth::id(), 401);

        return ['user', (int) Auth::id()];
    }

    private function installed(): bool
    {
        static $has = null;

        return $has ??= Schema::connection('sqlsrv')->hasTable('survey_map_layer_settings');
    }

    /** Every layer's settings of this person: {key: settings}. */
    public function index()
    {
        if (! $this->installed()) return response()->json(['settings' => (object) []]);
        [$t, $id] = $this->owner();
        $rows = DB::connection('sqlsrv')->table('survey_map_layer_settings')->where('owner_type', $t)->where('owner_id', $id)->get(['layer_key', 'settings']);
        $out = [];
        foreach ($rows as $r) {
            $v = json_decode((string) $r->settings, true);
            if (is_array($v)) $out[$r->layer_key] = $v;
        }

        return response()->json(['settings' => (object) $out]);
    }

    /** Save one layer's settings (null / empty removes them). */
    public function update(Request $r, string $key)
    {
        abort_unless($this->installed(), 404);
        abort_unless(preg_match('/^[A-Za-z0-9_.:\-]{1,80}$/', $key), 422, 'Unknown layer.');
        [$t, $id] = $this->owner();
        $settings = $r->input('settings');
        $q = DB::connection('sqlsrv')->table('survey_map_layer_settings')->where('owner_type', $t)->where('owner_id', $id)->where('layer_key', $key);
        if (! is_array($settings) || ! $settings) {
            $q->delete();

            return response()->json(['ok' => true]);
        }
        $json = json_encode($settings, JSON_UNESCAPED_UNICODE);
        abort_if(strlen($json) > self::MAX_BYTES, 422, 'These layer settings are too large to keep.');
        $now = now();
        if ($q->exists()) $q->update(['settings' => $json, 'updated_at' => $now]);
        else DB::connection('sqlsrv')->table('survey_map_layer_settings')->insert(['owner_type' => $t, 'owner_id' => $id, 'layer_key' => $key, 'settings' => $json, 'created_at' => $now, 'updated_at' => $now]);

        return response()->json(['ok' => true]);
    }
}
