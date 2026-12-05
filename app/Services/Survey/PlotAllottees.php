<?php

namespace App\Services\Survey;

use App\Models\Survey\SurveyFeatureLayer as Layer;
use App\Models\Survey\SurveyLayerFeature as Feature;
use App\Services\Billing\BillPhoneFinder;
use App\Services\TitleHolderResolver;
use Illuminate\Support\Facades\Log;

/**
 * Original Allottee and Current Allottee on an e-Charting plot (Change Request 02122026 item 3; Kunle: "bring the name
 * of the allottee once you add [the file number] ... and if it changes, automatically"). Read from the MLS file's
 * title holders (TitleHolderResolver): the Original Allottee is the holder named on the first Ministry title, the
 * Current Allottee the holder after the latest ownership-changing dealing. With no dealing on record both fall back to
 * the file title, as the resolver does.
 *
 * Phone No. (Kunle, 2026-12-04: "the attribute table needs to contain phone numbers ... backfill with FileNo if
 * available"): filled from the plot's file numbers (MLS, KANGIS, New KANGIS) wherever the records hold one
 * (BillPhoneFinder: File Indexing, earlier bills, the application tables; never a placeholder). Only while blank: a
 * number typed on the plot is kept.
 */
class PlotAllottees
{
    public const PHONE = 'PhoneNo';

    public function __construct(protected TitleHolderResolver $resolver)
    {
    }

    /** The phone the records hold for the plot's file (MLS, then KANGIS, then New KANGIS file number), or null. */
    public function phoneFor(array $values): ?string
    {
        foreach (['mlsfNo', 'kangisFileNo', 'NewKANGISFileno'] as $k) {
            $f = trim((string) ($values[$k] ?? ''));
            if ($f === '') continue;
            try {
                $p = app(BillPhoneFinder::class)->find($f)['phone'] ?? null;
            } catch (\Throwable $e) {
                Log::warning('Plot phone not read', ['file' => $f, 'error' => $e->getMessage()]);
                $p = null;
            }
            if ($p) return mb_substr((string) $p, 0, 40);
        }

        return null;
    }

    private static function hasPhone(Layer $layer): bool
    {
        return collect((array) $layer->fields)->contains(fn ($fd) => ($fd['name'] ?? null) === self::PHONE);
    }

    /** ['original' => ?string, 'current' => ?string] for a land file number. */
    public function forFile(?string $fileNo): array
    {
        $fileNo = trim((string) $fileNo);
        if ($fileNo === '') return ['original' => null, 'current' => null];
        try {
            $r = $this->resolver->resolve($fileNo);
        } catch (\Throwable $e) {
            Log::warning('Plot allottees not read', ['file' => $fileNo, 'error' => $e->getMessage()]);

            return ['original' => null, 'current' => null];
        }
        $name = fn ($h) => ($n = trim((string) ($h['name'] ?? ''))) !== '' ? mb_substr($n, 0, 250) : null;
        $original = $name($r['original_holder'] ?? null) ?? $name($r['root_of_title'] ?? null);
        $current = $name($r['current_holder'] ?? null) ?? $original;

        return ['original' => $original, 'current' => $current];
    }

    /**
     * The values with the allottees filled from their MLS file, when the layer carries the fields (never typed: what
     * was sent for them is replaced). A value set without an MLS file clears them.
     */
    public function withAllottees(Layer $layer, array $values): array
    {
        if (! collect((array) $layer->fields)->contains(fn ($fd) => ($fd['name'] ?? null) === 'CurrentAllottee')) return $values;
        $a = $this->forFile(self::fileOf($values));
        $values['OriginalAllottee'] = $a['original'];
        $values['CurrentAllottee'] = $a['current'];
        if (self::hasPhone($layer) && trim((string) ($values[self::PHONE] ?? '')) === '') $values[self::PHONE] = $this->phoneFor($values);

        return $values;
    }

    /** The MLS file number a plot (or a Preliminary point) carries. */
    public static function fileOf(array $values): ?string
    {
        $f = trim((string) ($values['mlsfNo'] ?? ''));

        return $f !== '' ? $f : null;
    }

    /**
     * Brings one plot's allottees up to date. Returns the new values when they changed (and were saved), else null.
     * Saves quietly (no events): this is KLAES's own data refresh, not an edit of the plot, so it is not versioned.
     */
    public function refresh(Feature $f, bool $save = true): ?array
    {
        $v = (array) $f->attribute_values;
        $file = self::fileOf($v);
        // A blank Phone No. is filled from any of the plot's file numbers, even without an MLS file.
        $phone = trim((string) ($v[self::PHONE] ?? '')) === '' ? $this->phoneFor($v) : null;
        if (! $file && ! $phone) return null;
        $a = $file ? $this->forFile($file) : ['original' => $v['OriginalAllottee'] ?? null, 'current' => $v['CurrentAllottee'] ?? null];
        if (! $phone && ($v['OriginalAllottee'] ?? null) === $a['original'] && ($v['CurrentAllottee'] ?? null) === $a['current']) return null;
        $before = ['g' => $f->geometry, 'v' => (array) ($f->attribute_values ?: [])];
        $v['OriginalAllottee'] = $a['original'];
        $v['CurrentAllottee'] = $a['current'];
        if ($phone) { $v[self::PHONE] = $phone; $a['phone'] = $phone; }
        if ($save) {
            $f->attribute_values = $v;
            $f->saveQuietly();
            // In DEFAULT's history when a recording is running (the nightly refresh, 2026-12-03): saveQuietly skips the
            // model events that note it.
            if (\App\Services\Survey\Gdb\DefaultEdits::recording()) {
                \App\Services\Survey\Gdb\DefaultEdits::note('update', $f, $before, ['g' => $f->geometry, 'v' => $v]);
            }
        }

        return $a;
    }

    /** The e-Charting parts that carry the allottee fields: every Plots part, and Points parts that have the fields. */
    public static function layerIds(): array
    {
        return Layer::query()->whereIn('parent_id', Layer::query()->where('geometry_type', Layer::CHARTING)->pluck('id'))
            ->whereIn('plotting_role', ['polygon', 'points'])->get()
            ->filter(fn (Layer $l) => collect((array) $l->fields)->contains(fn ($fd) => ($fd['name'] ?? null) === 'CurrentAllottee'))
            ->pluck('id')->all();
    }
}
