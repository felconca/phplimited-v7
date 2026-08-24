<?php

/**
 * BaseController
 *
 * Reads all settings from config.php.
 * Supports any database driver: mysqli, pgsql, sqlsrv, sqlite.
 * Connections are lazy and pooled — opened once, reused within the request.
 */
abstract class BaseController
{
    // No typed properties for 5.6-7.4, must assign as []
    private static $config      = array();
    private static $connections = array();   // pool: key → connection instance

    // ── Boot (called by Router before every action) ───────────────────────────
    public function boot()
    {
        self::loadConfig();
        date_default_timezone_set(self::config('timezone', 'UTC'));
    }

    // ── DB access ─────────────────────────────────────────────────────────────

    /**
     * Get a database connection by config key.
     * Returns the native connection object for the driver:
     *   mysqli  → mysqli instance
     *   pgsql   → PgSql\Connection (pg_connect)
     *   sqlsrv  → sqlsrv resource
     *   sqlite  → SQLite3 instance
     *
     * Usage:
     *   $this->db()            → default connection (db_default key)
     *   $this->db('secondary') → named connection from config
     *   $this->db($request->input('refdb'))  → dynamic from request
     */
    protected function db($key = '')
    {
        if ($key === '') {
            $key = self::config('db_default', 'primary');
        }

        if (isset(self::$connections[$key])) {
            return self::$connections[$key];
        }

        $dbs = self::config('databases', array());
        if (!isset($dbs[$key])) {
            throw new RuntimeException("Database [{$key}] is not defined in config.php.");
        }

        $c      = $dbs[$key];
        $driver = isset($c['driver']) ? strtolower($c['driver']) : 'mysqli';

        // match() not available before PHP 8
        switch ($driver) {
            case 'mysqli':
                $conn = $this->connectMysqli($c);
                break;
            case 'pgsql':
                $conn = $this->connectPgsql($c);
                break;
            case 'sqlsrv':
                $conn = $this->connectSqlsrv($c);
                break;
            case 'sqlite':
                $conn = $this->connectSqlite($c);
                break;
            default:
                throw new RuntimeException("Unsupported driver [{$driver}] for connection [{$key}].");
        }

        self::$connections[$key] = $conn;
        return $conn;
    }

    // ── Config helper ─────────────────────────────────────────────────────────

    /**
     * Read any value from config.php.
     * Supports one level of dot notation:  'app.debug',  'cors.allowed_origins'
     *
     *   self::config('timezone')
     *   self::config('app.debug', false)
     */
    protected static function config($key, $default = null)
    {
        self::loadConfig();

        // str_contains is PHP 8+, use strpos
        if (strpos($key, '.') !== false) {
            $parts = explode('.', $key, 2);
            $section = $parts[0];
            $subkey  = $parts[1];

            if (isset(self::$config[$section]) && isset(self::$config[$section][$subkey])) {
                return self::$config[$section][$subkey];
            }
            return $default;
        }

        return isset(self::$config[$key]) ? self::$config[$key] : $default;
    }

    // ── HTTP method guard ─────────────────────────────────────────────────────

    protected function mustBe($method, $request, $response)
    {
        if (strtoupper($request->method()) !== strtoupper($method)) {
            $response->send(array('status' => 405, 'error' => 'Method Not Allowed'), 405);
        }
    }

    protected function tokens()
    {
        return new TokenService(self::config('jwt', array()));
    }

    // ── Driver connectors ─────────────────────────────────────────────────────

    private function connectMysqli($c)
    {
        // Support null coalesce–style fallback for pre-7.0
        $host     = isset($c['host']) ? $c['host'] : 'localhost';
        $user     = isset($c['user']) ? $c['user'] : '';
        $password = isset($c['password']) ? $c['password'] : '';
        $name     = isset($c['name']) ? $c['name'] : '';
        $port     = isset($c['port']) ? $c['port'] : 3306;

        $conn = new mysqli(
            $host,
            $user,
            $password,
            $name,
            $port
        );

        if ($conn->connect_error) {
            throw new RuntimeException('mysqli connect error: ' . $conn->connect_error);
        }

        $charset = isset($c['charset']) ? $c['charset'] : 'utf8mb4';
        $conn->set_charset($charset);
        return $conn;
    }

    private function connectPgsql($c)
    {
        if (!function_exists('pg_connect')) {
            throw new RuntimeException('pgsql extension is not loaded.');
        }

        $host     = isset($c['host']) ? $c['host'] : 'localhost';
        $port     = isset($c['port']) ? $c['port'] : 5432;
        $name     = isset($c['name']) ? $c['name'] : '';
        $user     = isset($c['user']) ? $c['user'] : '';
        $password = isset($c['password']) ? $c['password'] : '';

        $dsn = sprintf(
            "host=%s port=%d dbname=%s user=%s password=%s",
            $host,
            $port,
            $name,
            $user,
            $password
        );

        if (!empty($c['charset'])) {
            $dsn .= " options='--client_encoding=" . $c['charset'] . "'";
        }

        $conn = pg_connect($dsn);
        if (!$conn) {
            throw new RuntimeException('pgsql connect failed. Check host, name, user, and password in config.php.');
        }

        return $conn;
    }

    private function connectSqlsrv($c)
    {
        if (!function_exists('sqlsrv_connect')) {
            throw new RuntimeException('sqlsrv extension is not loaded.');
        }

        $host     = isset($c['host']) ? $c['host'] : 'localhost';
        $port     = isset($c['port']) ? $c['port'] : 1433;
        $serverName = $host . ',' . $port;

        $name     = isset($c['name']) ? $c['name'] : '';
        $user     = isset($c['user']) ? $c['user'] : '';
        $password = isset($c['password']) ? $c['password'] : '';
        $charset  = isset($c['charset']) ? $c['charset'] : 'UTF-8';
        $trustCert = isset($c['trust_cert']) ? $c['trust_cert'] : true;

        $info = array(
            'Database'               => $name,
            'UID'                    => $user,
            'PWD'                    => $password,
            'CharacterSet'           => $charset,
            'TrustServerCertificate' => $trustCert,
        );

        $conn = sqlsrv_connect($serverName, $info);
        if (!$conn) {
            $errors = function_exists('sqlsrv_errors') ? sqlsrv_errors() : array();
            throw new RuntimeException('sqlsrv connect failed: ' . json_encode($errors));
        }

        return $conn;
    }

    private function connectSqlite($c)
    {
        $path = isset($c['path']) ? $c['path'] : '';
        if (empty($path)) {
            throw new RuntimeException('sqlite connection requires a [path] in config.php.');
        }

        return new SQLite3($path);
    }

    // ── Internal ──────────────────────────────────────────────────────────────

    private static function loadConfig()
    {
        if (!empty(self::$config)) return;

        $path = __DIR__ . '/../config/config.php';
        if (!file_exists($path)) {
            throw new RuntimeException('config.php not found at: ' . dirname($path));
        }

        self::$config = require $path;
    }
}
