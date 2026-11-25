<?php

return [
    /*
    | Master switch for the Survey field mobile web apps.
    |
    | Disabled by default. Set SURVEY_MOBILE_APPS_ENABLED=true in .env, then
    | run php artisan config:clear to restore access.
    */
    'enabled' => (bool) env('SURVEY_MOBILE_APPS_ENABLED', false),
];
