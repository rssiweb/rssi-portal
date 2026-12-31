<?php
/*
 * Where logins are kept, for every portal (member, TAP, student, iExplore, recruiters).
 *
 *   ss_install()  call before session_start(): sets the login lifetime (SS_LIFETIME, the same as the
 *                 "are you still working?" timer) and, once migrations/app_sessions.sql has been run,
 *                 keeps sessions in the app_sessions table instead of files inside the container –
 *                 so a deploy or a restart no longer signs everyone out.
 *
 * Until the table exists, PHP's own file sessions are used (with the longer lifetime).
 * Requests of one session wait for each other (an advisory lock), like file sessions do,
 * so two saves at the same moment can't overwrite each other's session data.
 * If the database can't be read for a moment (slow, too many connections, a tunnel hiccup), the login is left
 * as it is: that request only acts signed out, and nothing is deleted or replaced. Each case is logged ([session]).
 * Used by bootstrap.php and the logout pages (which don't load bootstrap.php).
 */
const SS_LIFETIME = 3600;   // seconds without any request before a login ends (util/session_keepalive.php shows the warning)

if (!class_exists('SsDbSessions')) {

    class SsDbSessions implements SessionHandlerInterface, SessionUpdateTimestampHandlerInterface
    {
        private $db = null;
        private $locked = null;
        private string $name = '';
        private bool $readFailed = false;                        // this request could not read its session

        private function fail(string $what): void
        {
            error_log('[session] ' . $what . ' failed: ' . ($this->db ? pg_last_error($this->db) : 'no database connection') . ' (' . ($_SERVER['REQUEST_URI'] ?? 'cli') . ')');
        }

        public function __construct(private string $conn, $db = null) { $this->db = $db ?: null; }

        private function db()
        {
            if ($this->db === null) {
                $this->db = @pg_connect($this->conn, PGSQL_CONNECT_FORCE_NEW) ?: false;
            }
            return $this->db;
        }

        public function open($path, $name): bool
        {
            $this->name = (string)$name;
            return (bool)$this->db();
        }

        public function close(): bool
        {
            $this->unlock();
            if ($this->db) @pg_close($this->db);                 // give the connection back straight away
            $this->db = null;
            return true;
        }

        private function lock(string $id): void
        {
            if ($this->locked === $id) return;
            $this->unlock();
            if (!$this->db()) return;
            @pg_query_params($this->db(), "SELECT pg_advisory_lock(hashtext($1))", ['sess:' . $id]);
            $this->locked = $id;
        }

        private function unlock(): void
        {
            if ($this->locked !== null && $this->db) {
                @pg_query_params($this->db, "SELECT pg_advisory_unlock(hashtext($1))", ['sess:' . $this->locked]);
            }
            $this->locked = null;
        }

        public function read($id): string|false
        {
            $this->readFailed = false;
            $this->lock((string)$id);
            $db = $this->db();
            $r = $db ? @pg_query_params($db, "SELECT data FROM app_sessions
                                                 WHERE id = $1 AND last_activity > NOW() - make_interval(secs => $2)",
                [(string)$id, SS_LIFETIME]) : false;
            if (!$r) { $this->readFailed = true; $this->fail('read'); return ''; }   // keep the stored login (see write)
            $d = pg_num_rows($r) ? base64_decode((string)pg_fetch_result($r, 0, 0), true) : '';
            return $d === false ? '' : $d;
        }

        public function write($id, $data): bool
        {
            if ($this->readFailed) return true;                  // never overwrite or delete a login this request could not read
            if ((string)$data === '') {                          // nothing in it (a visitor who never signed in): don't keep a row
                @pg_query_params($this->db(), "DELETE FROM app_sessions WHERE id = $1", [(string)$id]);
                return true;
            }
            $r = @pg_query_params($this->db(), "INSERT INTO app_sessions (id, name, data, last_activity) VALUES ($1, $2, $3, NOW())
                                                 ON CONFLICT (id) DO UPDATE SET data = EXCLUDED.data, last_activity = NOW()",
                [(string)$id, $this->name, base64_encode((string)$data)]);
            return (bool)$r;
        }

        public function destroy($id): bool
        {
            @pg_query_params($this->db(), "DELETE FROM app_sessions WHERE id = $1", [(string)$id]);
            return true;
        }

        public function gc($max): int|false
        {
            $r = @pg_query_params($this->db(), "DELETE FROM app_sessions WHERE last_activity < NOW() - make_interval(secs => $1)", [max((int)$max, SS_LIFETIME)]);
            return $r ? pg_affected_rows($r) : 0;
        }

        // session.use_strict_mode: only ids this server handed out (and still alive) are accepted
        public function validateId($id): bool
        {
            $db = $this->db();
            $r = $db ? @pg_query_params($db, "SELECT 1 FROM app_sessions WHERE id = $1 AND last_activity > NOW() - make_interval(secs => $2)",
                [(string)$id, SS_LIFETIME]) : false;
            if (!$r) { $this->fail('validateId'); return true; }  // can't check now: keep the browser's id rather than handing out a new one
            return pg_num_rows($r) > 0;
        }

        // nothing changed in the session: just note that it was used
        public function updateTimestamp($id, $data): bool
        {
            if ($this->readFailed) return true;
            $r = @pg_query_params($this->db(), "UPDATE app_sessions SET last_activity = NOW() WHERE id = $1", [(string)$id]);
            if ($r && pg_affected_rows($r) === 0) return $this->write($id, $data);
            return (bool)$r;
        }
    }

    function ss_install(): void
    {
        static $done = false;
        if ($done || session_status() === PHP_SESSION_ACTIVE) return;
        $done = true;
        ini_set('session.gc_maxlifetime', (string)SS_LIFETIME);
        $host = $_ENV['DB_HOST'] ?? getenv('DB_HOST');
        if (!$host || !function_exists('pg_connect')) return;
        $conn = sprintf("host=%s user=%s password=%s dbname=%s connect_timeout=3", $host,
            $_ENV['DB_USER'] ?? getenv('DB_USER'), $_ENV['DB_PASSWORD'] ?? getenv('DB_PASSWORD'), $_ENV['DB_NAME'] ?? getenv('DB_NAME'));
        $db = @pg_connect($conn, PGSQL_CONNECT_FORCE_NEW);
        if (!$db) return;                                        // database down: file sessions, so the login page still works
        // is the table there? remembered in a small file once it is, so this check isn't made on every request
        $flag = rtrim(sys_get_temp_dir(), '/\\') . '/rssi_app_sessions_ready';
        if (!is_file($flag)) {
            $t = @pg_query($db, "SELECT to_regclass('app_sessions') IS NOT NULL");
            if (!($t && pg_fetch_result($t, 0, 0) === 't')) { pg_close($db); return; }   // migration not run yet
            @file_put_contents($flag, date('c'));
        }
        $h = new SsDbSessions($conn, $db);
        session_set_save_handler($h, true);
    }
}
