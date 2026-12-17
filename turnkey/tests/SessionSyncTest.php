<?php
/**
 * The session is re-checked against the database on every request, so a
 * deleted or demoted user (or one whose password changed) loses access.
 *
 * @category Testing
 * @package Nsfproject\Tests
 */

namespace Nsfproject\Tests;

use PDO;
use PHPUnit\Framework\TestCase;
use Nsfproject\helper\dbModel;
use Nsfproject\helper\helper;
use Nsfproject\models\user;

class SessionSyncTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL UNIQUE, first TEXT NOT NULL, last TEXT NOT NULL, level TEXT NOT NULL, passwordhash TEXT)');
        $this->pdo->prepare("INSERT INTO users (email, first, last, level, passwordhash) VALUES ('ada@example.edu', 'Ada', 'Lovelace', 'admin', ?)")
            ->execute([helper::hashPassword('correct-horse-battery')]);
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    private function userModel(): user
    {
        $db = $this->createMock(dbModel::class);
        $db->method('getDB')->willReturn($this->pdo);
        return new user($db);
    }

    private function logIn(): void
    {
        $model = $this->userModel();
        $this->assertTrue($model->validateUser('ada@example.edu', 'correct-horse-battery'));
        $model->setSession();
        $this->assertSame('admin', $_SESSION['level']);
    }

    public function testUnchangedUserStaysLoggedIn(): void
    {
        $this->logIn();
        $before = $_SESSION;
        $this->assertTrue($this->userModel()->syncSession());
        $this->assertEquals($before, $_SESSION);
    }

    public function testDeletedUserIsLoggedOut(): void
    {
        $this->logIn();
        $_SESSION['csrf_token'] = 'keep-me';
        $this->pdo->exec("DELETE FROM users WHERE email = 'ada@example.edu'");

        $this->assertFalse($this->userModel()->syncSession());
        foreach (['id', 'email', 'first', 'last', 'level', 'auth'] as $key) {
            $this->assertArrayNotHasKey($key, $_SESSION);
        }
        $this->assertSame('keep-me', $_SESSION['csrf_token'], 'only the login is dropped');
    }

    public function testDemotedAdminLosesAdminOnTheNextRequest(): void
    {
        $this->logIn();
        $this->pdo->exec("UPDATE users SET level = 'user', first = 'Augusta', email = 'augusta@example.edu' WHERE email = 'ada@example.edu'");

        $this->assertTrue($this->userModel()->syncSession(), 'still a valid login, just no longer an admin');
        $this->assertSame('user', $_SESSION['level']);
        $this->assertSame('Augusta', $_SESSION['first']);
        $this->assertSame('augusta@example.edu', $_SESSION['email']);
    }

    public function testPasswordChangeLogsOutOtherSessions(): void
    {
        $this->logIn();
        $this->pdo->prepare("UPDATE users SET passwordhash = ? WHERE email = 'ada@example.edu'")
            ->execute([helper::hashPassword('a-brand-new-password')]);

        $this->assertFalse($this->userModel()->syncSession());
        $this->assertArrayNotHasKey('level', $_SESSION);
    }

    public function testSessionFromBeforeTheCheckExistedIsKeptAndThenBound(): void
    {
        $this->logIn();
        unset($_SESSION['auth']);
        $this->assertTrue($this->userModel()->syncSession());
        $this->assertArrayHasKey('auth', $_SESSION);

        $this->pdo->prepare("UPDATE users SET passwordhash = ? WHERE email = 'ada@example.edu'")
            ->execute([helper::hashPassword('a-brand-new-password')]);
        $this->assertFalse($this->userModel()->syncSession());
    }

    public function testNoLoginMeansNothingToSync(): void
    {
        $_SESSION = ['email' => 'forged@example.edu', 'level' => 'admin', 'csrf_token' => 'keep-me'];
        $this->assertFalse($this->userModel()->syncSession());
        $this->assertSame(['csrf_token' => 'keep-me'], $_SESSION, 'identity without a user id is not a login');
    }

    public function testDatabaseErrorIsTreatedAsLoggedOut(): void
    {
        $this->logIn();
        $this->pdo->exec('DROP TABLE users');
        $errorLog = ini_set('error_log', '/dev/null');
        try {
            $this->assertFalse($this->userModel()->syncSession());
        } finally {
            ini_set('error_log', (string)$errorLog);
        }
        $this->assertArrayNotHasKey('level', $_SESSION);
    }

    public function testEveryRequestSyncsBeforeTrustingTheSession(): void
    {
        $start = dirname(__DIR__) . '/html/nsfproject/assets/nsfproject/start';

        $admin = file_get_contents("$start/adminLoginNeeded.php");
        $sync = strpos($admin, '->syncSession()');
        $levelCheck = strpos($admin, "!== 'admin'");
        $header = strpos($admin, 'helper::getHeader(');
        $this->assertNotFalse($sync);
        $this->assertNotFalse($levelCheck);
        $this->assertLessThan($levelCheck, $sync, 'the role is read from the database before it is checked');
        $this->assertLessThan($header, $levelCheck, 'nothing is rendered before the role check');

        foreach (['noLoginNeeded.php', 'loginNeeded.php'] as $file) {
            $src = file_get_contents("$start/$file");
            $sync = strpos($src, '->syncSession()');
            $this->assertNotFalse($sync, $file);
            $this->assertLessThan(strpos($src, 'helper::getHeader('), $sync, $file);
        }
    }
}
