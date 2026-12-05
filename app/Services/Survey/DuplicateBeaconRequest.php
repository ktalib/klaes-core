<?php

namespace App\Services\Survey;

use App\Models\Survey\SurveyBeaconRequest;

/** The same portal request arrived again within minutes (a resend after a network error); the first one stands. */
class DuplicateBeaconRequest extends \RuntimeException
{
    public function __construct(public SurveyBeaconRequest $existing)
    {
        parent::__construct("Request {$existing->request_no} was already sent.");
    }
}
