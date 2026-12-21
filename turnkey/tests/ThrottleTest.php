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
use Nsfproject\helper\deviceCookie;
use Nsfproject\helper\helper;
use Nsfproject\helper\throttle;
use Nsfproject\helper\throttleUnavailable;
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

    /** A database on which the attempts table can be neither used nor created. */
    private function brokenStore(string $driver = 'mysql'): PDO
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->method('prepare')->willThrowException(new \PDOException('no such table'));
        $pdo->method('exec')->willThrowException(new \PDOException('permission denied'));
        $pdo->method('getAttribute')->willReturn($driver);
        return $pdo;
    }

    /** @return int rows currently counted, optionally for one rule */
    private function counted(?string $rule = null): int
    {
        if ($rule === null) {
            return (int)$this->pdo->query('SELECT COUNT(*) FROM auth_attempts')->fetchColumn();
        }
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM auth_attempts WHERE action = ?');
        $stmt->execute([$rule]);
        return (int)$stmt->fetchColumn();
    }

    /** Make every counted attempt $seconds older, as if that much time had passed. */
    private function age(int $seconds): void
    {
        $this->pdo->exec('UPDATE auth_attempts SET attempted_at = attempted_at - ' . $seconds);
    }

    public function testBrokenStoreRefusesInsteadOfAllowing(): void
    {
        // If attempts can't be counted, nothing may answer "not blocked".
        foreach (['hit', 'blockedFor', 'record'] as $method) {
            $throttle = new throttle($this->brokenStore());
            try {
                $method === 'hit'
                    ? $throttle->hit([['login_account', 'ada@example.edu']])
                    : $throttle->$method('login_account', 'ada@example.edu');
                $this->fail("$method() must throw when the attempts table can't be used");
            } catch (throttleUnavailable $e) {
                $this->assertStringContainsString('cannot be counted', $e->getMessage());
            }
        }
    }

    public function testStoreThatCanReadButNotWriteRefuses(): void
    {
        $throttle = $this->throttle();
        $throttle->record('login_account', 'ada@example.edu');
        // e.g. a read-only replica, a full disk, or INSERT revoked.
        $this->pdo->exec('PRAGMA query_only = ON');
        $this->assertSame(0, $throttle->blockedFor('login_account', 'ada@example.edu'), 'reading still works');
        $this->expectException(throttleUnavailable::class);
        $throttle->hit([['login_account', 'ada@example.edu']]);
    }

    public function testCleanUpFailuresDoNotThrow(): void
    {
        $throttle = new throttle($this->brokenStore());
        $throttle->clear('login_account', 'ada@example.edu');
        $throttle->release([1, 2]);
        $throttle->release([]);
        $this->addToAssertionCount(1);
    }

    public function testHitAdmitsUpToTheLimitThenRefuses(): void
    {
        [$max, $window] = throttle::LIMITS['login_account'];
        $throttle = $this->throttle();
        for ($i = 0; $i < $max; $i++) {
            [$wait, $ids] = $throttle->hit([['login_account', 'ada@example.edu']]);
            $this->assertSame(0, $wait, "attempt " . ($i + 1) . " of $max is allowed");
            $this->assertCount(1, $ids);
        }
        [$wait, $ids] = $throttle->hit([['login_account', 'ada@example.edu']]);
        $this->assertSame($window, $wait);
        $this->assertSame([], $ids);
    }

    public function testRefusedHitLeavesNothingCounted(): void
    {
        [$max, $window] = throttle::LIMITS['login_account'];
        $throttle = $this->throttle();
        for ($i = 0; $i < $max; $i++) {
            $throttle->hit([['login_account', 'ada@example.edu']]);
        }
        $this->now += 100;
        for ($i = 0; $i < 50; $i++) {
            // Hammering a blocked account must not push the unblock time out.
            $this->assertSame($window - 100, $throttle->hit([['login_account', 'ada@example.edu']])[0]);
        }
        $this->assertSame($max, $this->counted());
        $this->now += $window - 100;
        $this->assertSame(0, $throttle->hit([['login_account', 'ada@example.edu']])[0], 'unblocked on schedule');
    }

    public function testHitReleasesEarlierKeysWhenALaterOneRefuses(): void
    {
        $throttle = $this->throttle();
        for ($i = 0; $i < throttle::LIMITS['login_account'][0]; $i++) {
            $throttle->record('login_account', 'ada@example.edu');
        }
        [$wait] = $throttle->hit([['login_ip', '203.0.113.9'], ['login_account', 'ada@example.edu']]);
        $this->assertGreaterThan(0, $wait);
        $this->assertSame(0, $this->counted('login_ip'), 'a refused attempt must not use up the address budget');
    }

    public function testReleaseUncountsOnlyThoseAttempts(): void
    {
        $throttle = $this->throttle();
        $throttle->record('login_ip', '203.0.113.9');
        [, $ids] = $throttle->hit([['login_ip', '203.0.113.9'], ['login_account', 'ada@example.edu']]);
        $this->assertSame(3, $this->counted());
        $throttle->release($ids);
        $this->assertSame(1, $this->counted());
        $this->assertSame(1, $this->counted('login_ip'));
    }

    public function testSimultaneousAttemptsCannotAllPassTheCheck(): void
    {
        // Another request counts its attempt after ours is written but before
        // ours is checked. Checking before writing would let both through.
        $pdo = new class('sqlite::memory:') extends PDO {
            public ?\Closure $beforeCount = null;

            public function prepare(string $query, array $options = []): \PDOStatement|false
            {
                if ($this->beforeCount !== null && str_starts_with($query, 'SELECT COUNT')) {
                    $run = $this->beforeCount;
                    $this->beforeCount = null;
                    $run();
                }
                return parent::prepare($query, $options);
            }
        };
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $max = throttle::LIMITS['login_account'][0];
        $throttle = new throttle($pdo, fn() => $this->now);
        for ($i = 0; $i < $max - 1; $i++) {
            $throttle->record('login_account', 'ada@example.edu');
        }
        $other = new throttle($pdo, fn() => $this->now);
        $pdo->beforeCount = fn() => $other->record('login_account', 'ada@example.edu');

        [$wait, $ids] = $throttle->hit([['login_account', 'ada@example.edu']]);
        $this->assertGreaterThan(0, $wait, 'one slot was left and the other request took it');
        $this->assertSame([], $ids);
        $this->assertSame($max, (int)$pdo->query('SELECT COUNT(*) FROM auth_attempts')->fetchColumn());
    }

    public function testPostgresGetsTheIdFromTheInsertItself(): void
    {
        // Behind a connection pooler a separate "what was the last id?" query
        // can reach a different session, so PostgreSQL returns it in one go.
        $statement = $this->createMock(\PDOStatement::class);
        $statement->method('execute')->willReturn(true);
        $statement->method('fetchColumn')->willReturn('42');
        $seen = [];
        $pdo = $this->createMock(PDO::class);
        $pdo->method('getAttribute')->willReturn('pgsql');
        $pdo->method('prepare')->willReturnCallback(function (string $sql) use (&$seen, $statement) {
            $seen[] = $sql;
            return $statement;
        });
        $pdo->expects($this->never())->method('lastInsertId');

        $this->assertSame(42, (new throttle($pdo))->record('login_ip', '203.0.113.9'));
        $this->assertStringEndsWith('RETURNING id', $seen[0]);
    }

    public function testRuleNamesFitTheActionColumn(): void
    {
        foreach (array_keys(throttle::LIMITS) as $rule) {
            $this->assertLessThanOrEqual(32, strlen($rule), $rule);
        }
        $this->assertSame(64, strlen(throttle::subject('login_device', '12|' . str_repeat('a', 32))));
    }

    public function testLoginIsRefusedFromAnUnknownBrowserAfterRepeatedFailuresEvenWithTheRightPassword(): void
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

    public function testLoginIsRefusedWhenAttemptsCannotBeCounted(): void
    {
        $this->pdo->exec('PRAGMA query_only = ON');
        $this->expectException(throttleUnavailable::class);
        // The right password, and it still must not get in uncounted.
        $this->userModel()->attemptLogin('ada@example.edu', 'correct-horse-battery', '198.51.100.1');
    }

    public function testCorrectPasswordDoesNotCountAsAnAttempt(): void
    {
        for ($i = 0; $i < 30; $i++) {
            // More than any limit, e.g. many people behind one campus address.
            $this->assertSame(user::LOGIN_OK, $this->userModel()->attemptLogin('ada@example.edu', 'correct-horse-battery', '203.0.113.9'));
        }
        $this->assertSame(0, $this->counted());
    }

    public function testRefusedLoginDoesNotUseUpTheAddressBudget(): void
    {
        for ($i = 0; $i < throttle::LIMITS['login_account'][0]; $i++) {
            $this->userModel()->attemptLogin('ada@example.edu', 'wrong-password', "198.51.100.$i");
        }
        for ($i = 0; $i < throttle::LIMITS['login_ip'][0] + 5; $i++) {
            $this->assertSame(user::LOGIN_THROTTLED, $this->userModel()->attemptLogin('ada@example.edu', 'wrong-password', '203.0.113.9'));
        }
        // Someone else at that address is not blocked by those refusals.
        $this->assertSame(user::LOGIN_OK, $this->userModel()->attemptLogin('grace@example.edu', 'correct-horse-battery', '203.0.113.9'));
    }

    private function lockAccount(string $email): void
    {
        for ($i = 0; $i < throttle::LIMITS['login_account'][0]; $i++) {
            $this->assertSame(user::LOGIN_INVALID, $this->userModel()->attemptLogin($email, 'wrong-password', "198.51.100.$i"));
        }
        $this->assertSame(user::LOGIN_THROTTLED, $this->userModel()->attemptLogin($email, 'correct-horse-battery', '198.51.100.200'));
    }

    private function userId(string $email): int
    {
        $stmt = $this->pdo->prepare('SELECT id FROM users WHERE email = ?');
        $stmt->execute([$email]);
        return (int)$stmt->fetchColumn();
    }

    public function testKnownBrowserLogsInWhileTheAccountIsLockedForOthers(): void
    {
        $cookie = deviceCookie::mint($this->userId('ada@example.edu'));
        $this->lockAccount('ada@example.edu');
        $this->assertSame(user::LOGIN_OK, $this->userModel()->attemptLogin('ada@example.edu', 'correct-horse-battery', '198.51.100.200', $cookie));
        // That login must not hand everyone else a fresh set of guesses.
        $this->assertSame(user::LOGIN_THROTTLED, $this->userModel()->attemptLogin('ada@example.edu', 'correct-horse-battery', '198.51.100.201'));
    }

    public function testKnownBrowserIsNotStoppedByItsAddressLimit(): void
    {
        $cookie = deviceCookie::mint($this->userId('ada@example.edu'));
        for ($i = 0; $i < throttle::LIMITS['login_ip'][0]; $i++) {
            // Someone else on the same network uses up the address's failures.
            $this->userModel()->attemptLogin("user$i@example.edu", 'guess', '203.0.113.9');
        }
        $this->assertSame(user::LOGIN_THROTTLED, $this->userModel()->attemptLogin('ada@example.edu', 'correct-horse-battery', '203.0.113.9'));
        $this->assertSame(user::LOGIN_OK, $this->userModel()->attemptLogin('ada@example.edu', 'correct-horse-battery', '203.0.113.9', $cookie));
    }

    public function testKnownBrowserHasItsOwnLimit(): void
    {
        $cookie = deviceCookie::mint($this->userId('ada@example.edu'));
        for ($i = 0; $i < throttle::LIMITS['login_device'][0]; $i++) {
            $this->assertSame(user::LOGIN_INVALID, $this->userModel()->attemptLogin('ada@example.edu', 'wrong-password', '203.0.113.9', $cookie), 'the cookie is not a login');
        }
        $model = $this->userModel();
        $this->assertSame(user::LOGIN_THROTTLED, $model->attemptLogin('ada@example.edu', 'correct-horse-battery', '203.0.113.9', $cookie));
        $this->assertGreaterThan(0, $model->getRetryAfter());
        // Its failures were counted against that browser only.
        $this->assertSame(0, $this->counted('login_account'));
        $this->assertSame(0, $this->counted('login_ip'));
        $this->assertSame(user::LOGIN_OK, $this->userModel()->attemptLogin('ada@example.edu', 'correct-horse-battery', '203.0.113.9'));
        // Another browser of the same user has a different cookie and counter.
        $second = deviceCookie::mint($this->userId('ada@example.edu'));
        $this->assertSame(user::LOGIN_OK, $this->userModel()->attemptLogin('ada@example.edu', 'correct-horse-battery', '203.0.113.9', $second));
    }

    public function testDeviceCookieForOneAccountDoesNotHelpWithAnother(): void
    {
        $graces = deviceCookie::mint($this->userId('grace@example.edu'));
        $this->lockAccount('ada@example.edu');
        $this->assertSame(user::LOGIN_THROTTLED, $this->userModel()->attemptLogin('ada@example.edu', 'correct-horse-battery', '198.51.100.201', $graces));
        foreach (['forged', '', 'v1.9999999999.' . str_repeat('0', 32) . '.' . str_repeat('0', 64)] as $bad) {
            $this->assertSame(user::LOGIN_THROTTLED, $this->userModel()->attemptLogin('ada@example.edu', 'correct-horse-battery', '198.51.100.202', $bad));
        }
        // An address with no account can't have a known browser.
        $this->assertSame(user::LOGIN_INVALID, $this->userModel()->attemptLogin('nobody@example.edu', 'x', '198.51.100.203', $graces));
        $this->assertSame(0, $this->counted('login_device'));
    }

    public function testDeviceCookieStillWorksAfterThePasswordIsChanged(): void
    {
        // A reset on one browser must not turn the user's other browsers
        // back into unknown ones, least of all while the account is under attack.
        $cookie = deviceCookie::mint($this->userId('ada@example.edu'));
        $this->userModel()->updatePassword('ada@example.edu', 'a-brand-new-password');
        $this->lockAccount('ada@example.edu');
        $this->assertSame(user::LOGIN_OK, $this->userModel()->attemptLogin('ada@example.edu', 'a-brand-new-password', '198.51.100.200', $cookie));
    }

    public function testSecondResetRequestWithinTheCooldownSendsNothingAndAnswersTheSame(): void
    {
        $this->assertSame(1, throttle::LIMITS['reset_account'][0], 'one email per cooldown period');
        for ($i = 0; $i < 4; $i++) {
            // Still "true": the caller must not learn that the address is real or cooling down.
            $this->assertTrue($this->userModel()->requestPasswordReset('ada@example.edu', "198.51.100.$i"));
        }
        $this->assertCount(1, $this->mail);
        $this->assertSame('ada@example.edu', $this->mail[0][0]);
    }

    public function testResetEmailIsSentAgainAfterTheCooldown(): void
    {
        $this->userModel()->requestPasswordReset('ada@example.edu', '198.51.100.1');
        $this->age(throttle::LIMITS['reset_account'][1] - 1);
        $this->userModel()->requestPasswordReset('ada@example.edu', '198.51.100.2');
        $this->assertCount(1, $this->mail, 'still inside the cooldown');
        $this->age(2);
        $this->userModel()->requestPasswordReset('ada@example.edu', '198.51.100.3');
        $this->assertCount(2, $this->mail);
    }

    /** @return string the token in the $n-th email sent */
    private function emailedToken(int $n): string
    {
        $this->assertSame(1, preg_match('/token=([0-9a-f]+)/', $this->mail[$n][1], $match));
        return $match[1];
    }

    public function testEarlierResetLinkStillWorksAfterANewOneIsIssued(): void
    {
        // The owner asks; later someone else asks for the same account. That
        // must not kill the link the owner is about to click.
        $this->userModel()->requestPasswordReset('ada@example.edu', '198.51.100.1');
        $this->age(throttle::LIMITS['reset_account'][1] + 1);
        $this->userModel()->requestPasswordReset('ada@example.edu', '203.0.113.66');
        $this->assertCount(2, $this->mail);
        $first = $this->emailedToken(0);
        $second = $this->emailedToken(1);
        $this->assertNotSame($first, $second);
        $this->assertSame('ada@example.edu', $this->userModel()->checkToken($first));
        $this->assertSame('ada@example.edu', $this->userModel()->checkToken($second));

        // Completing a reset cancels every outstanding link.
        $this->userModel()->consumeResetTokens('ada@example.edu');
        $this->assertFalse($this->userModel()->checkToken($first));
        $this->assertFalse($this->userModel()->checkToken($second));
    }

    public function testFailedSendDoesNotStartTheCooldown(): void
    {
        $working = helper::$mailer;
        helper::$mailer = fn() => false;
        $this->assertTrue($this->userModel()->requestPasswordReset('ada@example.edu', '198.51.100.1'));
        $this->assertSame(0, $this->counted('reset_account'));

        helper::$mailer = $working;
        $this->assertTrue($this->userModel()->requestPasswordReset('ada@example.edu', '198.51.100.1'));
        $this->assertCount(1, $this->mail);
    }

    public function testResetIsRefusedWhenRequestsCannotBeCounted(): void
    {
        $this->pdo->exec('PRAGMA query_only = ON');
        try {
            $this->userModel()->requestPasswordReset('ada@example.edu', '198.51.100.1');
            $this->fail('a reset request that cannot be counted must be refused');
        } catch (throttleUnavailable $e) {
            $this->assertCount(0, $this->mail);
        }
        $this->expectException(throttleUnavailable::class);
        $this->userModel()->checkTokenFrom('any-token', '198.51.100.1');
    }

    public function testValidResetLinkDoesNotCountAgainstTheClient(): void
    {
        $this->userModel()->sendPasswordResetLink('ada@example.edu');
        $token = $this->emailedToken(0);
        for ($i = 0; $i < throttle::LIMITS['reset_token_ip'][0] + 5; $i++) {
            $this->assertSame('ada@example.edu', $this->userModel()->checkTokenFrom($token, '203.0.113.9'));
        }
        $this->assertSame(0, $this->counted('reset_token_ip'));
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

    public function testUndeclaredProxyIsReportedInTheErrorLog(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'nsf-log');
        ini_set('error_log', $log);
        try {
            helper::setTrustProxy(false);
            // A visitor connecting directly: nothing to report, header or not.
            $_SERVER['REMOTE_ADDR'] = '93.184.216.34';
            $_SERVER['HTTP_X_FORWARDED_FOR'] = '1.2.3.4';
            $this->assertSame('93.184.216.34', helper::clientIp());
            $_SERVER['REMOTE_ADDR'] = '10.0.0.5';
            unset($_SERVER['HTTP_X_FORWARDED_FOR']);
            $this->assertSame('10.0.0.5', helper::clientIp());
            $this->assertSame('', file_get_contents($log));

            // A forwarded request from a private peer while trust is off: the
            // header is still ignored, and the log says what to set.
            $_SERVER['HTTP_X_FORWARDED_FOR'] = '1.2.3.4';
            $this->assertSame('10.0.0.5', helper::clientIp());
            $this->assertStringContainsString('APP_TRUST_PROXY=1', file_get_contents($log));
        } finally {
            ini_set('error_log', '/dev/null');
            unlink($log);
        }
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

    public function testPagesRefuseWhenTheLimiterIsUnavailable(): void
    {
        $root = dirname(__DIR__) . '/html/nsfproject';
        foreach (['login.php' => 2, 'forgotPassword.php' => 1] as $page => $handlers) {
            $src = file_get_contents("$root/$page");
            $this->assertSame($handlers, substr_count($src, 'catch (throttleUnavailable'), $page);
            $this->assertSame($handlers, substr_count($src, 'http_response_code(503)'), $page);
        }
    }

    public function testLoginAndCompletedResetRememberTheBrowser(): void
    {
        $root = dirname(__DIR__) . '/html/nsfproject';
        $login = file_get_contents("$root/login.php");
        $this->assertStringContainsString('deviceCookie::fromRequest()', $login);
        $this->assertStringContainsString('deviceCookie::issue($user->getId())', $login);
        $this->assertStringContainsString('deviceCookie::issue($user->getId())', file_get_contents("$root/updatePassword.php"));
        $this->assertStringNotContainsString('deviceCookie', file_get_contents("$root/logout.php"), 'logging out does not forget the browser');
    }

    public function testSeedSchemasIncludeTheAttemptsTable(): void
    {
        $conf = dirname(__DIR__) . '/includes/nsfproject/conf/';
        foreach (['tables.sql', 'tables_postgres.sql'] as $file) {
            $this->assertMatchesRegularExpression('/CREATE TABLE `?auth_attempts`?/', file_get_contents($conf . $file), $file);
        }
    }
}
