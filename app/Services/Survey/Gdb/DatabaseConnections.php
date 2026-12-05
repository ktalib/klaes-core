<?php

namespace App\Services\Survey\Gdb;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PDO;
use PDOException;

/**
 * Data Catalog > Database Connections (Kunle, 2026-11-27; docs/plans/SURVEY_SDE_VERSIONING_PLAN.md): the
 * Add Database Connection window's saved connections (KLAES_GDB.gdb_connections, one list per user) and the
 * SQL Server sessions they open. Read-only by design: nothing here writes to the database connected to.
 */
class DatabaseConnections
{
    public const AUTH_DATABASE = 'database';
    public const AUTH_KLAES = 'klaes';

    private const SYSTEM_DATABASES = ['master', 'model', 'msdb', 'tempdb'];
    private const SESSION_KEY = 'survey-gdb-passwords';

    public function table()
    {
        return DB::connection('gdb')->table('gdb_connections');
    }

    /** The user's connections, without passwords. */
    public function forUser(int $userId): array
    {
        return $this->table()->where('user_id', $userId)->whereNull('deleted_at')->orderBy('name')->get()
            ->map(fn ($c) => $this->present($c))->all();
    }

    public function find(int $userId, int $id): ?object
    {
        return $this->table()->where('user_id', $userId)->whereNull('deleted_at')->where('id', $id)->first();
    }

    public function present(object $c): array
    {
        return [
            'id' => (int) $c->id,
            'name' => $c->name,
            'platform' => $c->platform,
            'instance' => $c->instance,
            'database' => $c->database_name,
            'auth' => $c->auth,
            'username' => $c->auth === self::AUTH_DATABASE ? $c->username : null,
            'save_credentials' => (bool) $c->save_credentials,
            'kind' => $c->kind,
            'version' => $c->version_name ?: 'DEFAULT',
            'last_connected_at' => $c->last_connected_at,
        ];
    }

    /**
     * Check a connection's settings (Add Database Connection / Connection Properties) and return them clean.
     * $existing keeps the saved password when the form leaves the box empty.
     */
    public function validated(array $in, ?object $existing = null): array
    {
        $instance = trim((string) ($in['instance'] ?? ''));
        $auth = ($in['auth'] ?? self::AUTH_DATABASE) === self::AUTH_KLAES ? self::AUTH_KLAES : self::AUTH_DATABASE;
        $database = trim((string) ($in['database'] ?? ''));
        $username = trim((string) ($in['username'] ?? ''));
        $password = (string) ($in['password'] ?? '');
        $errors = [];

        if (($in['platform'] ?? 'sqlserver') !== 'sqlserver') {
            $errors['platform'] = 'Only SQL Server is available for now.';
        }
        if ($instance === '') {
            $errors['instance'] = 'Type the instance, e.g. DC-01\\SQLEXPRESS.';
        } elseif (! $this->hostAllowed($instance)) {
            $errors['instance'] = "{$instance} is not one of the SQL Servers KLAES may connect to. Ask the administrator to add it (config/survey_gdb.php).";
        }
        if ($auth === self::AUTH_KLAES && $instance !== '' && ! $this->isKlaesServer($instance)) {
            $errors['auth'] = 'The KLAES server login works only for the KLAES server.';
        }
        if ($auth === self::AUTH_DATABASE) {
            if ($username === '') {
                $errors['username'] = 'Type the SQL Server user name.';
            } elseif (in_array(strtolower($username), array_map('strtolower', config('survey_gdb.refused_logins', [])), true)) {
                $errors['username'] = "Use a read-only login for this database, not {$username}: {$username} controls the whole SQL Server.";
            }
            if ($password === '' && ! ($existing && $this->passwordFor($existing) !== null)) {
                $errors['password'] = 'Type the password.';
            }
        }
        if ($database !== '' && in_array(strtolower($database), array_merge(self::SYSTEM_DATABASES, $this->klaesDatabases()), true)) {
            $errors['database'] = "{$database} cannot be opened from the Data Catalog.";
        }
        if ($database !== '' && $auth === self::AUTH_KLAES && ! $this->klaesLoginAllows($database)) {
            $errors['database'] = "{$database} cannot be opened with the KLAES server login.";
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return compact('instance', 'auth', 'database', 'username', 'password');
    }

    /** Databases the login may open on that instance (Add Database Connection's Database list). */
    public function databases(array $clean): array
    {
        if ($clean['auth'] === self::AUTH_KLAES) {
            $pdo = $this->open($clean, 'master');
            $names = $pdo->query("SELECT name FROM sys.databases WHERE state = 0 AND HAS_DBACCESS(name) = 1")->fetchAll(PDO::FETCH_COLUMN);

            return array_values(array_filter($names, fn ($n) => $this->klaesLoginAllows($n)));
        }

        $pdo = $this->open($clean, 'master');
        $names = $pdo->query("SELECT name FROM sys.databases WHERE database_id > 4 AND state = 0 AND HAS_DBACCESS(name) = 1 ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);

        return array_values(array_filter($names, fn ($n) => ! in_array(strtolower($n), array_merge(self::SYSTEM_DATABASES, $this->klaesDatabases()), true)));
    }

    public function save(int $userId, array $in, ?object $existing = null): object
    {
        $clean = $this->validated($in, $existing);
        if ($clean['database'] === '') {
            throw ValidationException::withMessages(['database' => 'Choose the database.']);
        }
        $name = trim((string) ($in['name'] ?? '')) ?: $clean['database'] . '.sde';
        $save = ! array_key_exists('save_credentials', $in) || filter_var($in['save_credentials'], FILTER_VALIDATE_BOOLEAN);

        // Connect before saving, as ArcGIS does: a wrong instance, login or database is never kept.
        $probe = $clean;
        if ($probe['auth'] === self::AUTH_DATABASE && $probe['password'] === '' && $existing) {
            $probe['password'] = (string) $this->passwordFor($existing);
        }
        $this->open($probe, $clean['database']);

        $row = [
            'user_id' => $userId,
            'name' => mb_substr($name, 0, 120),
            'platform' => 'sqlserver',
            'instance' => $clean['instance'],
            'database_name' => $clean['database'],
            'auth' => $clean['auth'],
            'username' => $clean['auth'] === self::AUTH_DATABASE ? $clean['username'] : null,
            'save_credentials' => $save,
            'updated_at' => now(),
        ];
        if ($clean['auth'] === self::AUTH_KLAES) {
            $row['password_enc'] = null;
        } elseif ($clean['password'] !== '') {
            $row['password_enc'] = $save ? Crypt::encryptString($clean['password']) : null;
        } elseif ($existing && ! $save) {
            $row['password_enc'] = null;
        }

        if ($existing) {
            $this->table()->where('id', $existing->id)->update($row);
            $id = (int) $existing->id;
        } else {
            $row['created_at'] = now();
            $id = (int) $this->table()->insertGetId($row);
        }
        // Not saved: kept for this sign-in only (the session), as ArcGIS asks again next time.
        if ($clean['auth'] === self::AUTH_DATABASE && ! $save && $clean['password'] !== '') {
            $this->session()?->put(self::SESSION_KEY . '.' . $id, Crypt::encryptString($clean['password']));
        }
        if ($save || $clean['auth'] === self::AUTH_KLAES) {
            $this->session()?->forget(self::SESSION_KEY . '.' . $id);
        }

        return $this->table()->where('id', $id)->first();
    }

    public function delete(object $c): void
    {
        $this->table()->where('id', $c->id)->update(['deleted_at' => now(), 'password_enc' => null]);
        $this->session()?->forget(self::SESSION_KEY . '.' . $c->id);
    }

    public function rename(object $c, string $name): void
    {
        $this->table()->where('id', $c->id)->update(['name' => mb_substr(trim($name), 0, 120), 'updated_at' => now()]);
    }

    public function setVersion(object $c, string $version): void
    {
        $this->table()->where('id', $c->id)->update(['version_name' => mb_substr($version, 0, 128), 'updated_at' => now()]);
    }

    public function touch(object $c, ?string $kind): void
    {
        $this->table()->where('id', $c->id)->update(['last_connected_at' => now(), 'kind' => $kind]);
    }

    /**
     * A session on a saved connection's database. $password is the one typed for this sign-in when it is not saved
     * (the desktop app sends it in the X-GDB-Password header; the web keeps it in the session).
     */
    public function connect(object $c, ?string $password = null): PDO
    {
        $clean = [
            'instance' => $c->instance,
            'auth' => $c->auth,
            'username' => (string) $c->username,
            'password' => (string) ($this->passwordFor($c) ?? $password ?? ''),
        ];
        if ($c->auth === self::AUTH_DATABASE && $clean['password'] === '') {
            throw ValidationException::withMessages(['password' => 'The password is not saved for this connection: open Connection Properties and type it.']);
        }

        return $this->open($clean, $c->database_name);
    }

    /** The web session, or none (the desktop API is stateless). */
    private function session()
    {
        $r = request();

        return $r && $r->hasSession() ? $r->session() : null;
    }

    public function passwordFor(object $c): ?string
    {
        try {
            if ($c->password_enc) {
                return Crypt::decryptString($c->password_enc);
            }
            $s = $this->session()?->get(self::SESSION_KEY . '.' . $c->id);

            return $s ? Crypt::decryptString($s) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Opens a read session; a clear message (not a stack trace) when the server does not answer or refuses. */
    public function open(array $clean, string $database): PDO
    {
        [$server, $user, $password] = $this->target($clean);
        $timeout = (int) config('survey_gdb.login_timeout', 6);
        try {
            return new PDO(
                "sqlsrv:Server={$server};Database={$database};LoginTimeout={$timeout};TrustServerCertificate=1;ApplicationIntent=ReadOnly",
                $user,
                $password,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::SQLSRV_ATTR_QUERY_TIMEOUT => 120]
            );
        } catch (PDOException $e) {
            $msg = $e->getMessage();
            $why = str_contains($msg, 'Login failed') ? 'the user name or password was refused'
                : (str_contains($msg, 'Cannot open database') ? "the login cannot open {$database}"
                : (preg_match('/timeout|network-related|not found|not accessible|TCP Provider/i', $msg) ? 'the server did not answer (check the instance name, that SQL Server is running and that the firewall lets KLAES in)'
                : 'SQL Server said: ' . preg_replace('/^SQLSTATE\[[^\]]+\]:\s*(\[[^\]]+\])*\s*/', '', $msg)));

            throw ValidationException::withMessages(['instance' => "Could not connect to {$clean['instance']}: {$why}."]);
        }
    }

    /** [server for the DSN, login, password]. The KLAES server is reached as KLAES itself reaches it. */
    private function target(array $clean): array
    {
        $cfg = config('database.connections.sqlsrv');
        if ($this->isKlaesServer($clean['instance'])) {
            $server = $cfg['host'] . ',' . $cfg['port'];
            if ($clean['auth'] === self::AUTH_KLAES) {
                return [$server, $cfg['username'], $cfg['password']];
            }

            return [$server, $clean['username'], $clean['password']];
        }

        return [$clean['instance'], $clean['username'], $clean['password']];
    }

    public function isKlaesServer(string $instance): bool
    {
        $i = strtoupper(trim($instance));
        $host = strtoupper((string) config('database.connections.sqlsrv.host'));
        $port = (string) config('database.connections.sqlsrv.port');
        $names = array_map('strtoupper', config('survey_gdb.klaes_server_names', []));

        return in_array($i, $names, true) || $i === $host || $i === "{$host},{$port}" || $i === "{$host}\\SQLEXPRESS";
    }

    public function hostAllowed(string $instance): bool
    {
        if ($this->isKlaesServer($instance)) {
            return true;
        }
        $host = strtoupper(preg_split('/[\\\\,]/', trim($instance))[0] ?? '');
        $allowed = array_map(fn ($h) => strtoupper(preg_split('/[\\\\,]/', $h)[0]), config('survey_gdb.allowed_hosts', []));

        return $host !== '' && in_array($host, $allowed, true);
    }

    private function klaesLoginAllows(string $database): bool
    {
        return in_array(strtolower($database), array_map('strtolower', config('survey_gdb.klaes_login_databases', [])), true);
    }

    /** KLAES's own databases (business data + this geodatabase): never browsed from the Data Catalog. */
    private function klaesDatabases(): array
    {
        return array_map('strtolower', array_filter([
            config('database.connections.sqlsrv.database'),
            config('database.connections.gdb.database'),
        ]));
    }
}
