<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

/**
 * A paper file request made before KLAES (KLAES File Request Sheet or File Issuance / Exit
 * Slip), captured into KLAES (user, 2026-12-03). Deleting keeps the row (soft delete).
 */
class PreKlaesFileRequest extends Model
{
    use SoftDeletes;

    protected $connection = 'sqlsrv';
    protected $table = 'pre_klaes_file_requests';

    public const PRIORITIES = ['HIGH' => 'High', 'MEDIUM' => 'Medium', 'LOW' => 'Low'];

    protected $fillable = [
        'reference', 'request_date',
        'file_number', 'file_title', 'file_in_klaes', 'other_file_numbers',
        'request_purpose_id', 'request_purpose_name', 'request_purpose_other', 'request_timeline', 'priority',
        'origin_registry_id', 'origin_registry_name',
        'requested_by', 'requester_rank', 'requester_department',
        'destination_department', 'receiving_office_id', 'receiving_office_name', 'receiving_officer', 'receiving_officer_rank',
        'requester_signed', 'requester_signed_date', 'requester_director_signed', 'requester_director_signed_date',
        'director_land_signed', 'director_land_signed_date',
        'remarks', 'created_by', 'updated_by', 'deleted_by',
    ];

    protected $casts = [
        'request_date' => 'date',
        'requester_signed_date' => 'date',
        'requester_director_signed_date' => 'date',
        'director_land_signed_date' => 'date',
        'file_in_klaes' => 'boolean',
        'requester_signed' => 'boolean',
        'requester_director_signed' => 'boolean',
        'director_land_signed' => 'boolean',
    ];

    /** Other file numbers (from the global selector): a JSON list kept with plain slashes, so a search finds any number that has them. */
    public function getOtherFileNumbersAttribute($value): array
    {
        $v = $value ? json_decode((string) $value, true) : [];

        return is_array($v) ? array_values(array_filter($v, 'is_string')) : [];
    }

    public function setOtherFileNumbersAttribute($value): void
    {
        $list = array_values(array_filter((array) $value, fn ($x) => is_string($x) && trim($x) !== ''));
        $this->attributes['other_file_numbers'] = $list ? json_encode($list, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null;
    }

    /** The purpose as shown: the typed value for Other. */
    public function getPurposeLabelAttribute(): string
    {
        return $this->request_purpose_id ? (string) $this->request_purpose_name : (string) ($this->request_purpose_other ?? '');
    }

    /** Next reference PKFR-<year>-<5 digits>, counted over every row of the year (deleted ones too). */
    public static function nextReference(?int $year = null): string
    {
        $year = $year ?: (int) date('Y');
        $prefix = "PKFR-{$year}-";
        $last = DB::connection('sqlsrv')->table('pre_klaes_file_requests')
            ->where('reference', 'like', $prefix . '%')
            ->orderByDesc('reference')
            ->value('reference');
        $n = $last ? ((int) substr($last, strlen($prefix))) + 1 : 1;

        return $prefix . str_pad((string) $n, 5, '0', STR_PAD_LEFT);
    }
}
