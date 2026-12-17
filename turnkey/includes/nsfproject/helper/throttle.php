<?php
/**
 * Attempt counter used to rate-limit logins and password-reset requests.
 *
 * State lives in the database (table auth_attempts) rather than in APCu or
 * on disk, because the container deployment can run several instances whose
 * filesystems are not shared or persistent.
 *
 * Only failures are recorded, and only as a SHA-256 of the email address or
 * client IP, so the table holds no personal data.
 *
 * @category
 * @package  Nsfproject\helper
 **/

namespace Nsfproject\helper;

use PDO;

class throttle
{
    public const TABLE = 'auth_attempts';

    /**
     * rule => [attempts allowed, window in seconds].
     *
     * login_account / login_ip        failed logins per account / per client
     * reset_account / reset_ip        reset emails requested per account / per client
     * reset_token_ip                  invalid reset links opened per client
     */
    public const LIMITS = [
        'login_account'  => [5, 900],
        'login_ip'       => [20, 900],
        'reset_account'  => [3, 3600],
        'reset_ip'       => [10, 3600],
        'reset_token_ip' => [10, 900],
    ];

    private PDO $pdo;
    /** @var callable returns the current unix time; replaceable in tests */
    private $clock;
    private bool $tableReady = false;

    public function __construct(PDO $pdo, ?callable $clock = null)
    {
        $this->pdo = $pdo;
        $this->clock = $clock ?? 'time';
    }

    /**
     * Seconds until $value may try again under $rule; 0 if it is not blocked.
     */
    public function blockedFor(string $rule, string $value): int
    {
        [$max, $window] = self::LIMITS[$rule];
        $now = ($this->clock)();
        $stmt = $this->run(
            'SELECT COUNT(*) AS attempts, MIN(attempted_at) AS oldest FROM ' . self::TABLE
            . ' WHERE action = ? AND subject = ? AND attempted_at > ?',
            [$rule, self::subject($rule, $value), $now - $window]
        );
        $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
        if (!$row || (int)$row['attempts'] < $max) {
            return 0;
        }
        // Blocked until the oldest counted attempt drops out of the window.
        return max(1, (int)$row['oldest'] + $window - $now);
    }

    /**
     * Count one attempt against $value under $rule.
     */
    public function record(string $rule, string $value): void
    {
        $now = ($this->clock)();
        $this->run(
            'INSERT INTO ' . self::TABLE . ' (action, subject, attempted_at) VALUES (?, ?, ?)',
            [$rule, self::subject($rule, $value), $now]
        );
        // Keep the table small: nothing older than the longest window matters.
        $this->run('DELETE FROM ' . self::TABLE . ' WHERE attempted_at < ?', [$now - self::longestWindow()]);
    }

    /**
     * Forget the attempts counted against $value under $rule.
     */
    public function clear(string $rule, string $value): void
    {
        $this->run(
            'DELETE FROM ' . self::TABLE . ' WHERE action = ? AND subject = ?',
            [$rule, self::subject($rule, $value)]
        );
    }

    /**
     * Key an attempt is stored under. Emails are case-folded so "A@x.edu" and
     * "a@x.edu" share one counter; IPv6 clients are counted per /64, since
     * one client usually controls a whole /64.
     */
    public static function subject(string $rule, string $value): string
    {
        $value = strtolower(trim($value));
        if (filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $value = bin2hex(substr((string)inet_pton($value), 0, 8)) . '/64';
        }
        return hash('sha256', $rule . '|' . $value);
    }

    private static function longestWindow(): int
    {
        return max(array_column(self::LIMITS, 1));
    }

    /**
     * Run a statement, creating the table first if this install predates it.
     *
     * Returns null if the attempts table can't be used at all. Callers then
     * behave as if nothing is blocked: a broken throttle must not lock every
     * user out of the site, and the failure is written to the error log.
     */
    private function run(string $sql, array $params): ?\PDOStatement
    {
        try {
            return $this->execute($sql, $params);
        } catch (\PDOException $e) {
            if ($this->tableReady) {
                error_log('Rate limiting unavailable: ' . $e->getMessage());
                return null;
            }
        }
        try {
            $this->createTable();
            $this->tableReady = true;
            return $this->execute($sql, $params);
        } catch (\PDOException $e) {
            error_log('Rate limiting unavailable (could not create or use the ' . self::TABLE . ' table; see turnkey/README.md): ' . $e->getMessage());
            return null;
        }
    }

    private function execute(string $sql, array $params): \PDOStatement
    {
        $stmt = $this->pdo->prepare($sql);
        if ($stmt === false || $stmt->execute($params) === false) {
            // PDO was not put in exception mode; report it the same way.
            throw new \PDOException('query failed: ' . $sql);
        }
        return $stmt;
    }

    private function createTable(): void
    {
        $table = self::TABLE;
        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'pgsql') {
            $statements = [
                "CREATE TABLE IF NOT EXISTS {$table} (id BIGSERIAL PRIMARY KEY, action VARCHAR(32) NOT NULL, subject VARCHAR(64) NOT NULL, attempted_at BIGINT NOT NULL)",
                "CREATE INDEX IF NOT EXISTS {$table}_lookup ON {$table} (action, subject, attempted_at)",
            ];
        } elseif ($driver === 'sqlite') {
            $statements = [
                "CREATE TABLE IF NOT EXISTS {$table} (id INTEGER PRIMARY KEY AUTOINCREMENT, action VARCHAR(32) NOT NULL, subject VARCHAR(64) NOT NULL, attempted_at INTEGER NOT NULL)",
                "CREATE INDEX IF NOT EXISTS {$table}_lookup ON {$table} (action, subject, attempted_at)",
            ];
        } else {
            $statements = [
                "CREATE TABLE IF NOT EXISTS {$table} (id BIGINT NOT NULL AUTO_INCREMENT, action VARCHAR(32) NOT NULL, subject VARCHAR(64) NOT NULL, attempted_at BIGINT NOT NULL, PRIMARY KEY (id), KEY {$table}_lookup (action, subject, attempted_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            ];
        }
        foreach ($statements as $statement) {
            if ($this->pdo->exec($statement) === false) {
                throw new \PDOException('query failed: ' . $statement);
            }
        }
    }
}
