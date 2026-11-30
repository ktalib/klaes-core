<?php

/*
 * Survey geodatabase: Data Catalog > Database Connections (docs/plans/SURVEY_SDE_VERSIONING_PLAN.md, 2026-11-27).
 */
return [
    // SQL Server hosts a connection may point at. The KLAES server itself is always allowed; add others (e.g.
    // GISMAC once it is reachable) here, comma-separated in SURVEY_GDB_HOSTS. Anything else is refused, so the
    // web server is never used to reach arbitrary machines.
    'allowed_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('SURVEY_GDB_HOSTS', ''))))),

    // Names the KLAES server answers to (an instance typed as DC-01\SQLEXPRESS goes to DB_SQLSRV_HOST:PORT).
    'klaes_server_names' => ['DC-01', 'DC-01\\SQLEXPRESS', 'DC-01.KLAES.LOCAL'],

    // Databases that may be opened with "Use the KLAES server login" (no SQL password typed): read-only
    // geodatabases only. Never klas, KLAES_GDB or a system database.
    'klaes_login_databases' => ['SectionalTitlingDB'],

    // Logins refused for a saved connection (the whole SQL Server is theirs).
    'refused_logins' => ['sa'],

    // Features sent for one feature class (Preview / Add to map); more are counted, not sent.
    'max_features' => 20000,

    // Seconds to wait for a SQL Server to answer when connecting.
    'login_timeout' => 6,
];
