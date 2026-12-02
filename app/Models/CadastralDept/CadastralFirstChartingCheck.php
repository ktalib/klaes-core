<?php

namespace App\Models\CadastralDept;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** 1st Charting Check (user, 2026-12-01): one entry per file for a plot already charted. */
class CadastralFirstChartingCheck extends Model
{
    use SoftDeletes;

    /**
     * Direct Allocation (the Composite Plan) takes the TP No.; Conversion the UTM / Topo sheet. Two types only
     * (user, 2026-12-01: "Composite Plan" in the note names the Direct Allocation plan; a Composite tab was removed).
     * prefixes: the files Conversion's drop-down lists (and a hint on the card); a file number is never refused for
     * its prefix (user, 2026-12-01). modes: starts with NEW CHECKING (On / Out of Design) or CAPTURE EXISTING.
     */
    public const TYPES = [
        'direct' => ['label' => 'Direct Allocation (Composite Plan)', 'sheet' => false, 'modes' => true, 'prefixes' => ['RES-', 'COM-', 'IND-', 'AG-']],
        'conversion' => ['label' => 'Conversion', 'sheet' => true, 'prefixes' => ['CON-', 'SLTR-']],
    ];

    protected $connection = 'sqlsrv';
    protected $table = 'cadastral_first_charting_checks';

    protected $guarded = ['id'];

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public const ENTRY_MODES = ['new' => 'New Checking', 'existing' => 'Capture Existing'];
    public const DESIGN = ['on' => 'On the Design', 'out' => 'Out of Design'];

    /** The file number, or what to call an Out of Design entry saved without one. */
    public function fileLabel(): string
    {
        return $this->file_number ?: 'an Out of Design entry (no file no.)';
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->check_type]['label'] ?? (string) $this->check_type;
    }
}
