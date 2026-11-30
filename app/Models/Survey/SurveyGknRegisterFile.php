<?php

namespace App\Models\Survey;

/**
 * GKN > Register File (user, 2026-11-21): a file accepted into the department at GKN and sent on to a unit.
 * `moves` = every send, [{to, at, by}], oldest first; `sent_to` is the unit it was last sent to.
 */
class SurveyGknRegisterFile extends SurveyModel
{
    protected $table = 'survey_gkn_register_files';

    protected $casts = ['moves' => 'array', 'received_at' => 'date', 'sent_at' => 'datetime'];

    /** Where a registered file goes (user, 2026-11-21; SG and DSG added 2026-11-25, Kunle). */
    public const UNITS = [
        'gkn'          => 'GKN (remains here)',
        'compensation' => 'Compensation',
        'ev'           => 'Examination/Verification',
        'gis'          => 'Geo-informatics',
        'sg'           => 'SG',
        'dsg'          => 'DSG',
    ];

    public const UNIT_COLOURS = ['gkn' => 'blue', 'compensation' => 'amber', 'ev' => 'purple', 'gis' => 'green', 'sg' => 'red', 'dsg' => 'pink'];

    public const OTHER = 'Other';

    public static function installed(): bool
    {
        static $has;

        return $has ??= \Illuminate\Support\Facades\Schema::connection('sqlsrv')->hasTable('survey_gkn_register_files');
    }

    /** "Received from": the departments of the offices (as File Movement uses them), or Other + specify. */
    public static function sourceChoices(): array
    {
        return \Illuminate\Support\Facades\Cache::remember('survey.gkn_register.sources', 600, fn () => \Illuminate\Support\Facades\DB::connection('sqlsrv')
            ->table('offices')->where('is_external', 0)->whereNotNull('department')->distinct()->orderBy('department')->pluck('department')
            ->map(fn ($d) => trim((string) $d))->filter()->unique(fn ($d) => mb_strtolower($d))->values()->all());
    }

    public function unitLabel(): string
    {
        return self::UNITS[$this->sent_to] ?? (string) $this->sent_to;
    }
}
