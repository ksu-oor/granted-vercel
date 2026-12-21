<?php
/**
 * Attempt counter used to rate-limit logins and password-reset requests.
 *
 * State lives in the database (table auth_attempts) rather than in APCu or
 * on disk, because the container deployment can run several instances whose
 * filesystems are not shared or persistent.
 *
 * Rows are stored only as a SHA-256 of the email address, client IP or
 * browser cookie they count, so the table holds no personal data.
 *
 * If the table can't be used, every method that counts or checks attempts
 * throws throttleUnavailable. Nothing here answers "not blocked" when it
 * could not find out.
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
     * login_account    failed logins for one account, from browsers that have
     *                  never logged in to it
     * login_device     failed logins from one browser that has logged in to
     *                  the account before (see deviceCookie)
     * login_ip         failed logins from one client address
     * reset_account    reset emails for one account: at most one per window
     * reset_ip         reset emails requested from one client address
     * reset_token_ip   invalid reset links opened from one client address
     */
    public const LIMITS = [
        'login_account'  => [5, 900],
        'login_device'   => [5, 900],
        'login_ip'       => [20, 900],
        'reset_account'  => [1, 900],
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
     * Count one attempt under each of $keys, unless one of them is already at
     * its limit.
     *
     * The attempt is counted first and the limit checked afterwards, with the
     * new row included. Checking first would let any number of simultaneous
     * requests through, since each would look before the others had been
     * counted. It also means an attempt that can't be written is never made.
     *
     * A refused attempt leaves nothing counted, so trying again while blocked
     * does not push the end of the block further away.
     *
     * @param array<int, array{0: string, 1: string}> $keys [rule, value] pairs
     * @return array{0: int, 1: int[]} seconds to wait (0 if the attempt may go
     *         ahead) and the ids of the rows counted for it. Pass the ids to
     *         release() if the attempt turns out not to be a failure.
     * @throws throttleUnavailable if the attempt can't be counted
     */
    public function hit(array $keys): array
    {
        $ids = [];
        try {
            foreach ($keys as [$rule, $value]) {
                $ids[] = $this->record($rule, $value);
                [$attempts, $oldest] = $this->counted($rule, $value);
                [$max, $window] = self::LIMITS[$rule];
                if ($attempts > $max) {
                    $this->release($ids);
                    return [max(1, $oldest + $window - ($this->clock)()), []];
                }
            }
        } catch (throttleUnavailable $e) {
            $this->release($ids);
            throw $e;
        }
        return [0, $ids];
    }

    /**
     * Stop counting the attempts with these ids, e.g. because the password
     * turned out to be right. Never throws: the attempt it follows has
     * already been allowed, and rows left behind only make the limit stricter.
     *
     * @param int[] $ids
     */
    public function release(array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $this->quietly(
            'DELETE FROM ' . self::TABLE . ' WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')',
            array_values($ids)
        );
    }

    /**
     * Seconds until $value may try again under $rule; 0 if it is not blocked.
     *
     * For reporting. To decide whether an attempt may go ahead use hit(),
     * which also counts it.
     *
     * @throws throttleUnavailable
     */
    public function blockedFor(string $rule, string $value): int
    {
        [$max, $window] = self::LIMITS[$rule];
        [$attempts, $oldest] = $this->counted($rule, $value);
        if ($attempts < $max) {
            return 0;
        }
        // Blocked until the oldest counted attempt drops out of the window.
        return max(1, $oldest + $window - ($this->clock)());
    }

    /**
     * Count one attempt against $value under $rule, whatever the limit.
     *
     * @return int id of the counted attempt
     * @throws throttleUnavailable
     */
    public function record(string $rule, string $value): int
    {
        $now = ($this->clock)();
        $sql = 'INSERT INTO ' . self::TABLE . ' (action, subject, attempted_at) VALUES (?, ?, ?)';
        $params = [$rule, self::subject($rule, $value), $now];
        if ($this->driver() === 'pgsql') {
            // Not lastInsertId(): behind a connection pooler the follow-up
            // query it sends can reach a different database session.
            $id = (int)$this->run($sql . ' RETURNING id', $params)->fetchColumn();
        } else {
            $this->run($sql, $params);
            // Read before any other statement: a DELETE resets it on MySQL.
            $id = (int)$this->pdo->lastInsertId();
        }
        // Keep the table small: nothing older than the longest window matters.
        $this->quietly('DELETE FROM ' . self::TABLE . ' WHERE attempted_at < ?', [$now - self::longestWindow()]);
        return $id;
    }

    /**
     * Forget the attempts counted against $value under $rule. Never throws,
     * for the same reason as release().
     */
    public function clear(string $rule, string $value): void
    {
        $this->quietly(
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
     * Attempts counted against $value under $rule inside the rule's window,
     * and the time of the oldest of them.
     *
     * @return array{0: int, 1: int}
     */
    private function counted(string $rule, string $value): array
    {
        $stmt = $this->run(
            'SELECT COUNT(*) AS attempts, MIN(attempted_at) AS oldest FROM ' . self::TABLE
            . ' WHERE action = ? AND subject = ? AND attempted_at > ?',
            [$rule, self::subject($rule, $value), ($this->clock)() - self::LIMITS[$rule][1]]
        );
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw $this->unavailable('the count query returned no row');
        }
        return [(int)$row['attempts'], (int)$row['oldest']];
    }

    private function driver(): string
    {
        return (string)$this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    }

    /**
     * Run a statement, creating the table first if this install predates it.
     *
     * @throws throttleUnavailable if the attempts table can't be used at all
     */
    private function run(string $sql, array $params): \PDOStatement
    {
        try {
            return $this->execute($sql, $params);
        } catch (\PDOException $e) {
            if ($this->tableReady) {
                throw $this->unavailable($e->getMessage());
            }
        }
        try {
            $this->createTable();
            $this->tableReady = true;
            return $this->execute($sql, $params);
        } catch (\PDOException $e) {
            throw $this->unavailable($e->getMessage());
        }
    }

    /**
     * Run clean-up that must not fail the request it belongs to.
     */
    private function quietly(string $sql, array $params): void
    {
        try {
            $this->execute($sql, $params);
        } catch (\PDOException $e) {
            error_log('Rate limiting: clean-up of the ' . self::TABLE . ' table failed: ' . $e->getMessage());
        }
    }

    private function unavailable(string $why): throttleUnavailable
    {
        error_log('Rate limiting unavailable, so logins and password resets are being refused (could not create or use the '
            . self::TABLE . ' table; see turnkey/README.md): ' . $why);
        return new throttleUnavailable('Login and password-reset attempts cannot be counted: ' . $why);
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
        $driver = $this->driver();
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
