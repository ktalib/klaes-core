<?php

/*
| GIS bridge (user, 2026-12-03): the KAMMA (KLAES-METRO) and KADCA (KLAES-CONTROL) apps show a copy of the KLAES
| Digital Map; their server forwards the map's requests here, signed with the app's key and acting as the user signed
| in to that app. KLAES answers with its own GIS code and database, limited to the app's map area.
|
| Only requests from this machine are accepted (the apps run on the same server).
*/
return [
    'apps' => [
        'kamma' => ['area' => 'kamma', 'secret' => env('GIS_BRIDGE_KAMMA_SECRET')],
        'kadca' => ['area' => 'kadca', 'secret' => env('GIS_BRIDGE_KADCA_SECRET')],
    ],
    'allowed_ips' => ['127.0.0.1', '::1'],
    // A signed request is good for this many seconds either side of now.
    'max_skew' => 120,
    // The map's own endpoints (paths under survey-module/survey-plans/), cloned under /gis-bridge/.
    'paths' => '#^survey-module/survey-plans/(feature-layers|feature-domains|map-settings|gdb-catalog|gdb|gis-tiles|gis-tables|sheet-tiles|beacons|layer-features|overlap-reports|site-plan)(/|$|\.)#',
];
