<?php
/**
 * Rate limiting of logins and password-reset requests.
 *
 * @category Testing
 * @package Nsfproject\Tests
 */

namespace Nsfproject\Tests;

use PDO;
use PHPUnit\Framework\TestCase;
use Nsfproject\helper\dbModel;
use Nsfproject\helper\helper;
use Nsfproject\helper\throttle;
use Nsfproject\models\user;

class ThrottleTest extends TestCase
{
    private PDO $pdo;
    private int $now = 1_800_000_000;
    /** @var array<int, array{string, string}> [to, body] of every email "sent" */
    private array $mail = [];
    private string|false $errorLog;
    /** conf.ini is created from example.ini when an email is built; don't leave it behind. */
    private string $confIni;
    private bool $confIniExisted;

    protected function setUp(): void
    {
        $this->confIni = dirname(__DIR__) . '/includes/nsfproject/conf/conf.ini';
        $this->confIniExisted = file_exists($this->confIni);
        $this->pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL UNIQUE, first TEXT NOT NULL, last TEXT NOT NULL, level TEXT NOT NULL, passwordhash TEXT)');
        $this->pdo->exec('CREATE TABLE password_resets (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT, token TEXT, expires TEXT)');
        foreach (['ada@example.edu', 'grace@example.edu'] as $email) {
            $this->pdo->prepare("INSERT INTO users (email, first, last, level, passwordhash) VALUES (?, 'A', 'B', 'admin', ?)")
                ->execute([$email, helper::hashPassword('correct-horse-battery')]);
        }
        $this->mail = [];
        helper::$mailer = function ($to, $subject, $message) {
            $this->mail[] = [$to, $message];
            return true;
        };
        helper::setBaseUrl('https://research.example.edu');
        // Throttled attempts are written to the error log; keep the test output clean.
        $this->errorLog = ini_set('error_log', '/dev/null');
    }

    protected function tearDown(): void
    {
        if (!$this->confIniExisted && file_exists($this->confIni)) {
            unlink($this->confIni);
        }
        helper::$mailer = null;
        helper::setBaseUrl(null);
        helper::setTrustProxy(false);
        unset($_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_FOR']);
        ini_set('error_log', (string)$this->errorLog);
    }

    private function throttle(): throttle
    {
        return new throttle($this->pdo, fn() => $this->now);
    }

    private function userModel(): user
    {
        $db = $this->createMock(dbModel::class);
        $db->method('getDB')->willReturn($this->pdo);
        return new user($db);
    }

    public function testBlocksAtTheLimitAndRecoversWhenTheWindowPasses(): void
    {
        [$max, $window] = throttle::LIMITS['login_account'];
        $throttle = $this->throttle();
        for ($i = 0; $i < $max - 1; $i++) {
            $throttle->record('login_account', 'ada@example.edu');
        }
        $this->assertSame(0, $throttle->blockedFor('login_account', 'ada@example.edu'), 'one short of the limit is still allowed');

        $throttle->record('login_account', 'ada@example.edu');
        $this->assertSame($window, $throttle->blockedFor('login_account', 'ada@example.edu'));
        $this->assertSame(0, $throttle->blockedFor('login_account', 'grace@example.edu'), 'other accounts are unaffected');
        $this->assertSame(0, $throttle->blockedFor('login_ip', 'ada@example.edu'), 'other rules are unaffected');

        $this->now += $window - 1;
        $this->assertSame(1, $throttle->blockedFor('login_account', 'ada@example.edu'));
        $this->now += 1;
        $this->assertSame(0, $throttle->blockedFor('login_account', 'ada@example.edu'));
    }

    public function testClearForgetsAttempts(): void
    {
        $throttle = $this->throttle();
        for ($i = 0; $i < 10; $i++) {
            $throttle->record('login_account', 'ada@example.edu');
        }
        $throttle->clear('login_account', 'ada@example.edu');
        $this->assertSame(0, $throttle->blockedFor('login_account', 'ada@example.edu'));
    }

    public function testTableIsCreatedOnDemandAndHoldsNoAddresses(): void
    {
        $this->assertFalse($this->pdo->query("SELECT name FROM sqlite_master WHERE name = 'auth_attempts'")->fetchColumn());
        $throttle = $this->throttle();
        $throttle->record('login_account', 'ada@example.edu');
        $throttle->record('login_ip', '203.0.113.9');

        $rows = $this->pdo->query('SELECT action, subject, attempted_at FROM auth_attempts')->fetchAll();
        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $row['subject']);
            $this->assertSame($this->now, (int)$row['attempted_at']);
        }
    }

    public function testOldAttemptsArePurged(): void
    {
        $throttle = $this->throttle();
        $throttle->record('login_ip', '203.0.113.9');
        $this->now += 3601;
        $throttle->record('login_ip', '203.0.113.10');
        $this->assertSame(1, (int)$this->pdo->query('SELECT COUNT(*) FROM auth_attempts')->fetchColumn());
    }

    public function testEmailCaseAndIpv6HostBitsShareOneCounter(): void
    {
        $this->assertSame(throttle::subject('login_account', 'Ada@Example.EDU '), throttle::subject('login_account', 'ada@example.edu'));
        $this->assertSame(throttle::subject('login_ip', '2001:db8:1:2::1'), throttle::subject('login_ip', '2001:db8:1:2:ffff:ffff:ffff:ffff'));
        $this->assertNotSame(throttle::subject('login_ip', '2001:db8:1:2::1'), throttle::subject('login_ip', '2001:db8:1:3::1'));
        $this->assertNotSame(throttle::subject('login_ip', '203.0.113.9'), throttle::subject('login_ip', '203.0.113.10'));
    }

    public function testBrokenStoreDoesNotBlockOrThrow(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->method('prepare')->willThrowException(new \PDOException('no such table'));
        $pdo->method('exec')->willThrowException(new \PDOException('permission denied'));
        $pdo->method('getAttribute')->willReturn('mysql');
        $throttle = new throttle($pdo);
        $throttle->record('login_account', 'ada@example.edu');
        $this->assertSame(0, $throttle->blockedFor('login_account', 'ada@example.edu'));
    }

    public function testLoginIsRefusedAfterRepeatedFailuresEvenWithTheRightPassword(): void
    {
        $max = throttle::LIMITS['login_account'][0];
        for ($i = 0; $i < $max; $i++) {
            // A different client each time: this is the per-account limit.
            $this->assertSame(user::LOGIN_INVALID, $this->userModel()->attemptLogin('ada@example.edu', 'wrong-password', "198.51.100.$i"));
        }
        $model = $this->userModel();
        $this->assertSame(user::LOGIN_THROTTLED, $model->attemptLogin('ada@example.edu', 'correct-horse-battery', '198.51.100.200'));
        $this->assertGreaterThan(0, $model->getRetryAfter());
        $this->assertLessThanOrEqual(throttle::LIMITS['login_account'][1], $model->getRetryAfter());

        // Same account under a different spelling is the same counter.
        $this->assertSame(user::LOGIN_THROTTLED, $this->userModel()->attemptLogin('ADA@example.edu', 'correct-horse-battery', '198.51.100.201'));
        // Other accounts can still log in.
        $this->assertSame(user::LOGIN_OK, $this->userModel()->attemptLogin('grace@example.edu', 'correct-horse-battery', '198.51.100.202'));
    }

    public function testUnknownAccountsAreThrottledTheSameWay(): void
    {
        $max = throttle::LIMITS['login_account'][0];
        for ($i = 0; $i < $max; $i++) {
            $this->assertSame(user::LOGIN_INVALID, $this->userModel()->attemptLogin('nobody@example.edu', 'x', "198.51.100.$i"));
        }
        $this->assertSame(user::LOGIN_THROTTLED, $this->userModel()->attemptLogin('nobody@example.edu', 'x', '198.51.100.200'));
    }

    public function testSuccessfulLoginClearsTheAccountCounter(): void
    {
        $max = throttle::LIMITS['login_account'][0];
        for ($round = 0; $round < 2; $round++) {
            for ($i = 0; $i < $max - 1; $i++) {
                $this->assertSame(user::LOGIN_INVALID, $this->userModel()->attemptLogin('ada@example.edu', 'wrong-password', "198.51.100.$round"));
            }
            $this->assertSame(user::LOGIN_OK, $this->userModel()->attemptLogin('ada@example.edu', 'correct-horse-battery', "198.51.100.$round"));
        }
    }

    public function testClientIsRefusedAfterFailuresSpreadOverManyAccounts(): void
    {
        $max = throttle::LIMITS['login_ip'][0];
        for ($i = 0; $i < $max; $i++) {
            $this->assertSame(user::LOGIN_INVALID, $this->userModel()->attemptLogin("user$i@example.edu", 'guess', '203.0.113.9'));
        }
        $this->assertSame(user::LOGIN_THROTTLED, $this->userModel()->attemptLogin('ada@example.edu', 'correct-horse-battery', '203.0.113.9'));
        $this->assertSame(user::LOGIN_OK, $this->userModel()->attemptLogin('ada@example.edu', 'correct-horse-battery', '203.0.113.10'));
    }

    public function testCompletedPasswordResetLiftsTheAccountLockout(): void
    {
        $max = throttle::LIMITS['login_account'][0];
        for ($i = 0; $i < $max; $i++) {
            $this->userModel()->attemptLogin('ada@example.edu', 'wrong-password', "198.51.100.$i");
        }
        $this->userModel()->clearLoginFailures('ada@example.edu');
        $this->assertSame(user::LOGIN_OK, $this->userModel()->attemptLogin('ada@example.edu', 'correct-horse-battery', '198.51.100.200'));
    }

    public function testResetEmailsAreLimitedPerAccount(): void
    {
        $max = throttle::LIMITS['reset_account'][0];
        for ($i = 0; $i < $max + 3; $i++) {
            // Still "true": the caller must not learn that the address is real or throttled.
            $this->assertTrue($this->userModel()->requestPasswordReset('ada@example.edu', "198.51.100.$i"));
        }
        $this->assertCount($max, $this->mail);
        $this->assertSame('ada@example.edu', $this->mail[0][0]);
    }

    public function testResetRequestsAreLimitedPerClient(): void
    {
        $max = throttle::LIMITS['reset_ip'][0];
        for ($i = 0; $i < $max; $i++) {
            $this->assertTrue($this->userModel()->requestPasswordReset("user$i@example.edu", '203.0.113.9'));
        }
        $model = $this->userModel();
        $this->assertFalse($model->requestPasswordReset('ada@example.edu', '203.0.113.9'));
        $this->assertGreaterThan(0, $model->getRetryAfter());
        $this->assertCount(0, $this->mail, 'nothing is sent once the client is over its limit');
        $this->assertTrue($this->userModel()->requestPasswordReset('ada@example.edu', '203.0.113.10'));
        $this->assertCount(1, $this->mail);
    }

    public function testInvalidResetLinksAreLimitedPerClient(): void
    {
        $this->userModel()->sendPasswordResetLink('ada@example.edu');
        preg_match('/token=([0-9a-f]+)/', $this->mail[0][1], $match);
        $token = $match[1];

        $max = throttle::LIMITS['reset_token_ip'][0];
        for ($i = 0; $i < $max; $i++) {
            $this->assertFalse($this->userModel()->checkTokenFrom("guess$i", '203.0.113.9'));
        }
        $this->assertNull($this->userModel()->checkTokenFrom($token, '203.0.113.9'), 'a guessing client is cut off');
        $this->assertSame('ada@example.edu', $this->userModel()->checkTokenFrom($token, '203.0.113.10'));
    }

    public function testClientIpIgnoresForwardedHeaderUnlessProxyIsTrusted(): void
    {
        $_SERVER['REMOTE_ADDR'] = '10.0.0.5';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '1.2.3.4, 203.0.113.9';

        helper::setTrustProxy(false);
        $this->assertSame('10.0.0.5', helper::clientIp(), 'a client-supplied header must not choose the address');

        helper::setTrustProxy('1');
        $this->assertSame('203.0.113.9', helper::clientIp(), 'the entry added by the nearest proxy, not the client-supplied one');

        $_SERVER['HTTP_X_FORWARDED_FOR'] = 'not-an-ip';
        $this->assertSame('10.0.0.5', helper::clientIp());
    }

    public function testLoginPageGoesThroughTheThrottle(): void
    {
        $root = dirname(__DIR__) . '/html/nsfproject';
        $login = file_get_contents("$root/login.php");
        $this->assertStringContainsString('->attemptLogin(', $login);
        $this->assertStringContainsString('->requestPasswordReset(', $login);
        $this->assertStringNotContainsString('->validateUser(', $login, 'the login form must not check passwords unthrottled');
        $this->assertStringNotContainsString('->sendPasswordResetLink(', $login);
        $this->assertStringContainsString('->checkTokenFrom(', file_get_contents("$root/forgotPassword.php"));
    }

    public function testSeedSchemasIncludeTheAttemptsTable(): void
    {
        $conf = dirname(__DIR__) . '/includes/nsfproject/conf/';
        foreach (['tables.sql', 'tables_postgres.sql'] as $file) {
            $this->assertMatchesRegularExpression('/CREATE TABLE `?auth_attempts`?/', file_get_contents($conf . $file), $file);
        }
    }
}
