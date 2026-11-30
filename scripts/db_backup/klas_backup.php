<?php
/*
 * Full backups of the SQL Server databases `klas`, `KLAES_GDB` and `SectionalTitlingDB` (10.50.1.1), run by the
 * "KLAES SQL Backup" scheduled task at 06:00 and 18:00 (see setup_db_backup_task.ps1).
 * KLAES_GDB is the survey geodatabase (versioning; docs/plans/SURVEY_SDE_VERSIONING_PLAN.md),
 * added 2026-11-27. SectionalTitlingDB is the ArcGIS 10.7 geodatabase on the same instance, which
 * KLAES now writes to (versions and edits); it had never been backed up. Added 2026-11-27.
 *
 * The BACKUP statement runs on the DB server, so the .bak lands on the DB
 * server's own disk: F:\KlaesBackups\Scheduled (C: there holds the live DB
 * files and must not be filled again - that is what stopped the old job).
 * Pages are checked WITH CHECKSUM and the result confirmed in msdb. Nothing is deleted.
 * Each database is backed up on its own: one failing never skips the others.
 *
 * Usage: php klas_backup.php              (every database below)
 *        php klas_backup.php KLAES_GDB    (only the named ones)
 * Exit code 0 = every backup written and checksummed.
 */

const BACKUP_DIR = 'F:\\KlaesBackups\\Scheduled';
const DATABASES  = ['klas', 'KLAES_GDB', 'SectionalTitlingDB'];
const ENV_FILE   = __DIR__ . '/../../.env';
const LOG_FILE   = __DIR__ . '/../../storage/logs/db-backup.log';

date_default_timezone_set('Africa/Lagos');

function logLine(string $msg): void
{
    $line = '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL;
    file_put_contents(LOG_FILE, $line, FILE_APPEND);
    echo $line;
}

function runStatement(PDO $pdo, string $sql): void
{
    $stmt = $pdo->query($sql);
    // BACKUP/RESTORE return informational messages as result sets; drain them all
    // so errors raised late in the batch are surfaced.
    while ($stmt->nextRowset()) {
    }
}

function backupDatabase(PDO $pdo, string $database): void
{
    $file = BACKUP_DIR . '\\' . $database . '_' . date('Y_m_d_Hi') . '.bak';
    $started = microtime(true);
    logLine("START backup of [$database] to $file");

    runStatement($pdo, "BACKUP DATABASE [$database] TO DISK = N'$file' "
        . "WITH INIT, CHECKSUM, COMPRESSION, NAME = N'Full Backup of $database'");
    // RESTORE VERIFYONLY needs CREATE DATABASE, which this login lacks; CHECKSUM
    // already validated every page while writing, so confirm via msdb history.
    $row = $pdo->query("SELECT TOP 1 CAST(compressed_backup_size/1048576 AS int) mb, has_backup_checksums, is_damaged
        FROM msdb.dbo.backupset b JOIN msdb.dbo.backupmediafamily m ON m.media_set_id = b.media_set_id
        WHERE m.physical_device_name = N'$file' ORDER BY b.backup_finish_date DESC")->fetch(PDO::FETCH_ASSOC);

    if (!$row || !$row['has_backup_checksums'] || $row['is_damaged']) {
        throw new RuntimeException("backup of $file not recorded as complete and checksummed in msdb");
    }

    logLine(sprintf('OK   %s checksummed, %s MB, %.0f s', $file, $row['mb'], microtime(true) - $started));
}

$wanted = array_slice($argv, 1);
$databases = $wanted ? array_values(array_intersect(DATABASES, $wanted)) : DATABASES;
if (!$databases) {
    logLine('FAIL no known database named: ' . implode(', ', $wanted) . ' (known: ' . implode(', ', DATABASES) . ')');
    exit(1);
}

try {
    $env = [];
    foreach (file(ENV_FILE, FILE_IGNORE_NEW_LINES) as $l) {
        if (preg_match('/^(DB_SQLSRV_\w+)=(.*)$/', trim($l), $m)) {
            $env[$m[1]] = trim($m[2], "\"'");
        }
    }

    $pdo = new PDO(
        "sqlsrv:Server={$env['DB_SQLSRV_HOST']},{$env['DB_SQLSRV_PORT']};Database=master;TrustServerCertificate=1",
        $env['DB_SQLSRV_USERNAME'],
        $env['DB_SQLSRV_PASSWORD'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::SQLSRV_ATTR_QUERY_TIMEOUT => 0]
    );
} catch (Throwable $e) {
    logLine('FAIL ' . $e->getMessage());
    exit(1);
}

$failed = 0;
foreach ($databases as $database) {
    try {
        backupDatabase($pdo, $database);
    } catch (Throwable $e) {
        logLine("FAIL [$database] " . $e->getMessage());
        $failed++;
    }
}

exit($failed ? 1 : 0);
