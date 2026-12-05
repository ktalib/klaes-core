<?php

namespace App\Services\Survey;

use App\Models\Survey\SurveyPlanLayout;
use App\Models\Survey\SurveyPlanUpload;
use Illuminate\Validation\ValidationException;

/**
 * The map's Layout View saved per plan (user, 2026-11-25). The JSON, in millimetres on the page:
 *   {paper: A4|A3|A2|Letter, orient: portrait|landscape, frame: {x, y, w, h},
 *    view: {center: [lng, lat], scale, bearing}?, seq, els: [{id, type, x, y, ...}]}
 * Element types (as ArcMap's Insert menu): title, text, stext (Scale Text), legend, north, sbar (Scale Bar),
 * neat (Neatline), pic (Picture, a data: image). Anything else is dropped; numbers are kept in range.
 * Since 2026-11-25 also frame.name / lw / color (Data Frame Properties) and ddp (Data Driven Pages: the index layer's
 * key in the map's Layers panel, its Name / Sort / optional fields, the extent and the page last shown).
 */
class PlanLayouts
{
    public const PAPERS = ['A4', 'A3', 'A2', 'Letter'];

    public const TYPES = ['title', 'text', 'stext', 'legend', 'north', 'sbar', 'neat', 'pic'];

    /** Largest saved layout (pictures included), in bytes of JSON. */
    public const MAX_BYTES = 8 * 1024 * 1024;

    public const MAX_PICTURE = 3 * 1024 * 1024;

    /** The saved layout of a plan, or null. */
    public function get(SurveyPlanUpload $plan): ?array
    {
        if (! SurveyPlanLayout::installed()) {
            return null;
        }
        $row = SurveyPlanLayout::query()->where('survey_plan_upload_id', $plan->id)->latest('id')->first();
        if (! $row || ! is_array($row->layout)) {
            return null;
        }

        return ['layout' => $row->layout, 'updated_at' => optional($row->updated_at)->toIso8601String(), 'updated_by' => $row->updated_by, 'source' => $row->source];
    }

    /** Save (replace) a plan's layout. $raw: the JSON string or the decoded array. */
    public function save(SurveyPlanUpload $plan, $raw, ?int $userId, string $source = 'web'): array
    {
        abort_unless(SurveyPlanLayout::installed(), 404);
        $layout = $this->clean($raw);
        $row = SurveyPlanLayout::query()->where('survey_plan_upload_id', $plan->id)->latest('id')->first()
            ?? new SurveyPlanLayout(['survey_plan_upload_id' => $plan->id, 'created_by' => $userId]);
        $row->layout = $layout;
        $row->source = $source;
        $row->updated_by = $userId;
        $row->save();

        return ['layout' => $layout, 'updated_at' => optional($row->updated_at)->toIso8601String(), 'updated_by' => $userId, 'source' => $source];
    }

    /** Digital Plotting: the layout made before the plan existed goes in with it; never stops the plan being saved. */
    public function saveWithNewPlan(SurveyPlanUpload $plan, $raw, ?int $userId, string $source): void
    {
        if (! SurveyPlanLayout::installed() || $raw === null || $raw === '' || $raw === []) {
            return;
        }
        try {
            $this->save($plan, $raw, $userId, $source);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Plan layout not saved with the new plan', ['plan' => $plan->id, 'error' => $e->getMessage()]);
        }
    }

    /** The layout checked and tidied. */
    public function clean($raw): array
    {
        if (is_string($raw)) {
            if (strlen($raw) > self::MAX_BYTES) {
                $this->fail('The layout is too big to save (over 8 MB): use smaller pictures.');
            }
            $raw = json_decode($raw, true);
        }
        if (! is_array($raw)) {
            $this->fail('The layout could not be read.');
        }
        $num = fn ($v, $lo, $hi, $def) => is_numeric($v) ? round(max($lo, min($hi, (float) $v)), 3) : $def;
        $paper = in_array($raw['paper'] ?? '', self::PAPERS, true) ? $raw['paper'] : 'A4';
        $orient = ($raw['orient'] ?? '') === 'landscape' ? 'landscape' : 'portrait';
        $f = (array) ($raw['frame'] ?? []);
        $out = [
            'paper'  => $paper,
            'orient' => $orient,
            'frame'  => ['x' => $num($f['x'] ?? null, -100, 700, 20), 'y' => $num($f['y'] ?? null, -100, 700, 20), 'w' => $num($f['w'] ?? null, 5, 700, 170), 'h' => $num($f['h'] ?? null, 5, 700, 257)],
            'seq'    => (int) $num($raw['seq'] ?? 0, 0, 1000000, 0),
            'els'    => [],
        ];
        $v = $raw['view'] ?? null;
        if (is_array($v) && is_array($v['center'] ?? null) && count($v['center']) === 2 && is_numeric($v['center'][0]) && is_numeric($v['center'][1]) && is_numeric($v['scale'] ?? null)) {
            $out['view'] = ['center' => [$num($v['center'][0], -180, 180, 8.52), $num($v['center'][1], -85, 85, 12)], 'scale' => $num($v['scale'], 1, 100000000, 2500), 'bearing' => $num($v['bearing'] ?? 0, -360, 360, 0)];
        }
        $els = array_values(array_filter((array) ($raw['els'] ?? []), 'is_array'));
        if (count($els) > 100) {
            $this->fail('A layout holds at most 100 elements.');
        }
        $ids = [];
        foreach ($els as $e) {
            $type = $e['type'] ?? '';
            $id = (string) ($e['id'] ?? '');
            if (! in_array($type, self::TYPES, true) || ! preg_match('/^e\d{1,7}$/', $id) || isset($ids[$id])) {
                continue;
            }
            $ids[$id] = true;
            $c = ['id' => $id, 'type' => $type, 'x' => $num($e['x'] ?? 0, -100, 700, 0), 'y' => $num($e['y'] ?? 0, -100, 700, 0)];
            $colour = fn ($k) => preg_match('/^#[0-9a-fA-F]{6}$/', (string) ($e[$k] ?? '')) ? strtolower($e[$k]) : '#000000';
            $text = fn ($s, $max) => mb_substr(trim(preg_replace('/[^\P{C}\n]/u', '', str_replace("\r\n", "\n", (string) $s))), 0, $max);
            if (in_array($type, ['title', 'text'], true)) {
                $c['text'] = $text($e['text'] ?? '', 500) ?: ($type === 'title' ? 'Title' : 'Text');
            }
            if (in_array($type, ['title', 'text', 'stext', 'legend'], true)) {
                $c['size'] = $num($e['size'] ?? 10, 2, 200, 10);
            }
            if (in_array($type, ['title', 'text', 'stext'], true)) {
                $c['bold'] = (bool) ($e['bold'] ?? false);
                $c['color'] = $colour('color');
            }
            if (in_array($type, ['title', 'text'], true)) {
                $c['italic'] = (bool) ($e['italic'] ?? false);
            }
            if (in_array($type, ['title', 'text', 'stext', 'legend', 'sbar'], true)) {
                $c['bg'] = (bool) ($e['bg'] ?? false);
            }
            if ($type === 'legend') {
                $c['title'] = $text($e['title'] ?? 'Legend', 60);
            }
            if (in_array($type, ['neat', 'pic', 'sbar'], true)) {
                $c['w'] = $num($e['w'] ?? 40, 5, 700, 40);
            }
            if (in_array($type, ['neat', 'pic', 'north'], true)) {
                $c['h'] = $num($e['h'] ?? 20, 5, 700, 20);
            }
            if ($type === 'neat') {
                $c['lw'] = $num($e['lw'] ?? 0.5, 0.05, 10, 0.5);
                $c['color'] = $colour('color');
            }
            if ($type === 'pic') {
                $href = (string) ($e['href'] ?? '');
                if (! preg_match('#^data:image/(png|jpeg|gif|webp);base64,[A-Za-z0-9+/=]+$#', $href)) {
                    continue;
                }
                if (strlen($href) > self::MAX_PICTURE * 4 / 3 + 100) {
                    $this->fail('A picture on the layout is over 3 MB: use a smaller one.');
                }
                $c['href'] = $href;
            }
            $out['els'][] = $c;
        }

        // Data Frame Properties (2026-11-25): its name and border.
        $frameName = mb_substr(trim(preg_replace('/\p{C}/u', '', (string) ($f['name'] ?? ''))), 0, 60);
        if ($frameName !== '') {
            $out['frame']['name'] = $frameName;
        }
        if (isset($f['lw'])) {
            $out['frame']['lw'] = $num($f['lw'], 0, 10, 0.35);
        }
        if (preg_match('/^#[0-9a-fA-F]{6}$/', (string) ($f['color'] ?? ''))) {
            $out['frame']['color'] = strtolower($f['color']);
        }

        // Data Driven Pages (2026-11-25): the index layer (a key of the map's Layers panel), its fields and the extent.
        $d = $raw['ddp'] ?? null;
        if (is_array($d)) {
            $field = fn ($k) => mb_substr(trim(preg_replace('/\p{C}/u', '', (string) ($d[$k] ?? ''))), 0, 64);
            $out['ddp'] = [
                'on'     => (bool) ($d['on'] ?? false),
                'layer'  => preg_match('/^[A-Za-z0-9_.:-]{1,120}$/', (string) ($d['layer'] ?? '')) ? (string) $d['layer'] : '',
                'name'   => $field('name'),
                'sort'   => $field('sort'),
                'asc'    => (bool) ($d['asc'] ?? true),
                'rot'    => $field('rot'),
                'sr'     => $field('sr'),
                'pnum'   => $field('pnum'),
                'start'  => (int) $num($d['start'] ?? 1, 0, 1000000, 1),
                'ext'    => in_array($d['ext'] ?? '', ['fit', 'center', 'field'], true) ? $d['ext'] : 'fit',
                'margin' => $num($d['margin'] ?? 125, 0, 100000, 125),
                'munit'  => in_array($d['munit'] ?? '', ['pct', 'map', 'page'], true) ? $d['munit'] : 'pct',
                'round'  => $num($d['round'] ?? 10, 0, 1000000, 10),
                'sfield' => $field('sfield'),
                'show'   => ($d['show'] ?? '') === 'page' ? 'page' : 'name',
                'cur'    => (int) $num($d['cur'] ?? 0, 0, 10000000, 0),
            ];
        }

        return $out;
    }

    private function fail(string $message): void
    {
        throw ValidationException::withMessages(['layout' => $message]);
    }
}
