<?php

namespace App\Console\Commands;

use App\Models\Survey\SurveyLayerFeature as Feature;
use App\Services\Survey\PlotAllottees;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Keeps the e-Charting plots' Original / Current Allottee in step with their MLS file (Change Request 02122026 item 3,
 * Kunle: "if it changes, automatically"): a later dealing (assignment, sale...) changes the file's Current Holder, and
 * this carries it onto the plot. Only plots (and Preliminary points) that hold an MLS file number; only values that
 * changed are written, each its own short save (klas has no snapshot isolation). Nightly from the scheduler.
 */
class RefreshEchartingAllottees extends Command
{
    protected $signature = 'echarting:refresh-allottees {--dry-run : List what would change, write nothing}';

    protected $description = 'Refresh Original / Current Allottee on e-Charting plots from their MLS files';

    public function handle(PlotAllottees $allottees): int
    {
        $dry = (bool) $this->option('dry-run');
        $layers = PlotAllottees::layerIds();
        $seen = $changed = 0;
        Feature::query()->whereIn('survey_feature_layer_id', $layers)->orderBy('id')->chunkById(200, function ($rows) use ($allottees, $dry, &$seen, &$changed) {
            foreach ($rows as $f) {
                if (! PlotAllottees::fileOf((array) $f->attribute_values)) continue;
                $seen++;
                // Each change kept in DEFAULT's history as KLAES's own edit (user, 2026-12-03): before / after, so the
                // versions see it and "why did this plot's allottee change" has an answer.
                $a = $dry || ! \App\Services\Survey\Gdb\Versions::installed()
                    ? $allottees->refresh($f, ! $dry)
                    : app(\App\Services\Survey\Gdb\DefaultEdits::class)->run(null, 'Allottees refreshed from ' . PlotAllottees::fileOf((array) $f->attribute_values) . ' (nightly)',
                        fn () => $allottees->refresh($f, true), true);
                if ($a === null) continue;
                $changed++;
                $this->line(sprintf('#%d %s: %s / %s', $f->id, PlotAllottees::fileOf((array) $f->attribute_values), $a['original'] ?? '—', $a['current'] ?? '—'));
            }
        });
        $this->info(($dry ? '[dry run] ' : '') . "{$seen} plot(s) with an MLS file; {$changed} " . ($dry ? 'would change' : 'changed') . '.');
        if (! $dry && $changed) Log::info('e-Charting allottees refreshed', ['changed' => $changed, 'checked' => $seen]);

        return self::SUCCESS;
    }
}
