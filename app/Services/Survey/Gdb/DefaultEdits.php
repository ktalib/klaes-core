<?php

namespace App\Services\Survey\Gdb;

use App\Models\Survey\SurveyLayerFeature as Feature;
use Illuminate\Support\Facades\DB;

/**
 * A Super Admin edits DEFAULT itself (user, 2026-11-30: "super admin [should] be able to work on the default layer").
 * A layer registered as versioned is otherwise edited only in a version. The edit is written to the layer's rows as an
 * unversioned edit is, and kept in DEFAULT's history as a Post keeps it (gdb_edits rows of DEFAULT with each feature as
 * it was before, one new DEFAULT state). So the versions still read DEFAULT as at their base, must Reconcile before they
 * Post, and a feature changed both here and in a version is a conflict.
 *
 * While run() is going, every insert, change and delete of a survey_layer_features row is noted (SurveyLayerFeature's
 * model events call note()); rows of layers not registered as versioned are left out of the history.
 */
class DefaultEdits
{
    /** @var array<int, array{layer:int, id:int, op:string, before:?array, after:?array}>|null */
    private static ?array $rows = null;

    /** KLAES Super Admins only (never a portal surveyor), and only once versioning is installed. */
    public static function allowed($user, bool $portal = false): bool
    {
        return ! $portal && $user && Versions::installed() && app(Versions::class)->isSuperAdmin($user);
    }

    public static function recording(): bool
    {
        return self::$rows !== null;
    }

    /** Called by SurveyLayerFeature's model events. */
    public static function note(string $op, Feature $f, ?array $before, ?array $after): void
    {
        if (self::$rows === null || ! $f->id) {
            return;
        }
        self::$rows[] = ['layer' => (int) $f->survey_feature_layer_id, 'id' => (int) $f->id, 'op' => $op, 'before' => $before, 'after' => $after];
    }

    /**
     * Runs the edit and writes it into DEFAULT's history; nothing is kept if either fails. $system: KLAES's own change
     * (no person; e.g. the nightly allottee refresh), recorded as "KLAES".
     */
    public function run($user, string $note, callable $fn, bool $system = false)
    {
        if (self::$rows !== null) {
            return $fn();                                   // already inside one (a nested write)
        }

        return DB::connection('sqlsrv')->transaction(function () use ($user, $note, $fn, $system) {
            self::$rows = [];
            try {
                $out = $fn();
                app(Versions::class)->logDefaultEdit($user, $note, self::$rows, $system);

                return $out;
            } finally {
                self::$rows = null;
            }
        });
    }
}
