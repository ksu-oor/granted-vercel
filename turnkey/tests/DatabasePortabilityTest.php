<?php
/**
 * Things that only went wrong on PostgreSQL: the seed file, boolean columns
 * coming back as true/false instead of 1/0, and email addresses being
 * compared exactly instead of ignoring letter case as MySQL does.
 *
 * SQLite stands in for PostgreSQL where it behaves the same way (exact
 * string comparison); the PostgreSQL-only cases feed the code the values
 * PostgreSQL returns.
 *
 * @category Testing
 * @package Nsfproject\Tests
 */

namespace Nsfproject\Tests;

use PDO;
use PHPUnit\Framework\TestCase;
use Nsfproject\helper\dbModel;
use Nsfproject\helper\helper;
use Nsfproject\models\navigation;
use Nsfproject\models\user;

class DatabasePortabilityTest extends TestCase
{
    private PDO $pdo;
    /** @var array<int, array{string, string}> [to, body] of every email "sent" */
    private array $mail = [];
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
        $this->mail = [];
        helper::$mailer = function ($to, $subject, $message) {
            $this->mail[] = [$to, $message];
            return true;
        };
        helper::setBaseUrl('https://research.example.edu');
        $_SESSION = [];
        $_SERVER['PHP_SELF'] = '/index.php';
    }

    protected function tearDown(): void
    {
        helper::$mailer = null;
        helper::setBaseUrl(null);
        $_SESSION = [];
        unset($_SERVER['PHP_SELF']);
        if (!$this->confIniExisted && file_exists($this->confIni)) {
            unlink($this->confIni);
        }
    }

    private function dbModel(): dbModel
    {
        $db = $this->createMock(dbModel::class);
        $db->method('getDB')->willReturn($this->pdo);
        $db->db = $this->pdo;
        return $db;
    }

    private function addUser(string $email, string $password): void
    {
        $this->pdo->prepare("INSERT INTO users (email, first, last, level, passwordhash) VALUES (?, 'A', 'B', 'user', ?)")
            ->execute([$email, helper::hashPassword($password)]);
    }

    public function testPostgresSeedUsesBooleansAndAdvancesItsSequences(): void
    {
        $sql = file_get_contents(dirname(__DIR__) . '/includes/nsfproject/conf/tables_postgres.sql');

        // adminpages(id, title, parentid, url, active, is_default): the last two are BOOLEAN.
        $this->assertSame(1, preg_match('/INSERT INTO adminpages .*?;/s', $sql, $insert));
        preg_match_all('/^\((\d+), .*\)[,;]$/m', $insert[0], $rows);
        $this->assertCount(9, $rows[0]);
        foreach ($rows[0] as $row) {
            $this->assertMatchesRegularExpression('/, (true|false), (true|false)\)[,;]$/', $row, 'PostgreSQL rejects 1/0 for a boolean column');
        }

        // Rows are inserted with explicit ids, so the id sequences have to be moved past them.
        foreach (['adminpages', 'pages'] as $table) {
            $this->assertStringContainsString("SELECT setval(pg_get_serial_sequence('$table', 'id'), (SELECT MAX(id) FROM $table));", $sql);
            $this->assertGreaterThan(strpos($sql, "INSERT INTO $table "), strpos($sql, "pg_get_serial_sequence('$table'"), 'after the rows exist');
        }
    }

    public function testVisitorNavigationQueryComparesFlagsPortably(): void
    {
        $this->pdo->exec('CREATE TABLE pages (id INTEGER PRIMARY KEY, title TEXT, parentid INTEGER, active INTEGER, secure INTEGER, is_default INTEGER)');
        $this->pdo->exec("INSERT INTO pages VALUES (1, 'Public', NULL, 1, 0, 0), (2, 'Members', NULL, 1, 1, 0), (3, 'Draft', NULL, 0, 0, 0)");

        $nav = new navigation($this->dbModel());
        $this->assertTrue($nav->getPages(false));
        $html = $nav->buildNestedNavigation();
        $this->assertStringContainsString('Public', $html);
        $this->assertStringNotContainsString('Members', $html);
        $this->assertStringNotContainsString('Draft', $html);

        $this->assertTrue($nav->getPages(true));
        $this->assertStringContainsString('Members', $nav->buildNestedNavigation());

        // "secure=0" is "boolean = integer" on PostgreSQL, which is an error
        // there; the quoted form is accepted by all three databases.
        $src = file_get_contents(dirname(__DIR__) . '/includes/nsfproject/models/navigation.php');
        $this->assertSame(0, preg_match('/secure\s*=\s*"\s*\.\s*navigation::INACTIVE_STATUS\s*;/', $src));
        $this->assertStringContainsString("secure='\".navigation::INACTIVE_STATUS.\"'", $src);
    }

    public function testPageEditorShowsStoredFlagsWhenTheDatabaseReturnsBooleans(): void
    {
        // What PDO returns for an inactive, secure, non-default page on PostgreSQL.
        $row = ['id' => 19, 'title' => 'Draft', 'parentid' => null, 'embed' => '', 'content' => '', 'active' => false, 'secure' => true, 'is_default' => false];
        $statement = $this->createMock(\PDOStatement::class);
        $statement->method('execute')->willReturn(true);
        $statement->method('fetch')->willReturn($row);
        $pdo = $this->createMock(PDO::class);
        $pdo->method('prepare')->willReturn($statement);
        $db = $this->createMock(dbModel::class);
        $db->method('getDB')->willReturn($pdo);

        $instance = new \ReflectionProperty(dbModel::class, 'instance');
        $previous = $instance->getValue();
        $instance->setValue(null, $db);
        if (session_status() !== PHP_SESSION_ACTIVE) {
            ini_set('session.use_cookies', '0');
            ini_set('session.cache_limiter', '');
            session_start();
        }
        ob_start();
        try {
            helper::displayEditPageForm(19);
        } finally {
            $form = ob_get_clean();
            $instance->setValue(null, $previous);
        }

        $selected = function (string $field) use ($form): string {
            $this->assertSame(1, preg_match('#<select name="' . $field . '".*?</select>#s', $form, $select), $field);
            $this->assertSame(1, preg_match_all('#<option value="([01])" selected>#', $select[0], $chosen), "$field: exactly one option preselected");
            return $chosen[1][0];
        };
        // Before: no option was preselected for false, so the browser showed
        // the first one ("Active: Yes") and saving re-activated the page.
        $this->assertSame('0', $selected('active'));
        $this->assertSame('1', $selected('secure'));
        $this->assertSame('0', $selected('is_default'));
    }

    public function testLoginIgnoresLetterCaseOfTheEmail(): void
    {
        $this->addUser('Ada.Lovelace@Example.edu', 'correct-horse-battery');
        foreach (['Ada.Lovelace@Example.edu', 'ada.lovelace@example.edu', 'ADA.LOVELACE@EXAMPLE.EDU'] as $typed) {
            $model = new user($this->dbModel());
            $this->assertTrue($model->validateUser($typed, 'correct-horse-battery'), $typed);
            $this->assertSame('Ada.Lovelace@Example.edu', $model->getEmail(), 'the session gets the address as stored');
        }
        $this->assertFalse((new user($this->dbModel()))->validateUser('ada.lovelace@example.edu', 'wrong-password'));
        $this->assertFalse((new user($this->dbModel()))->validateUser('ada@example.edu', 'correct-horse-battery'));
    }

    public function testExactSpellingWinsWhenTwoAccountsDifferOnlyByCase(): void
    {
        // Possible on PostgreSQL, where the unique index is case-sensitive.
        $this->addUser('pat@example.edu', 'password-of-lower');
        $this->addUser('Pat@example.edu', 'password-of-upper');

        $this->assertTrue((new user($this->dbModel()))->validateUser('pat@example.edu', 'password-of-lower'));
        $this->assertTrue((new user($this->dbModel()))->validateUser('Pat@example.edu', 'password-of-upper'));
        $this->assertFalse((new user($this->dbModel()))->validateUser('pat@example.edu', 'password-of-upper'));
    }

    public function testPasswordResetWorksWhenTheEmailIsTypedInAnotherCase(): void
    {
        $this->addUser('Ada.Lovelace@Example.edu', 'correct-horse-battery');
        $model = new user($this->dbModel());

        $this->assertTrue($model->sendPasswordResetLink('ada.lovelace@EXAMPLE.edu'));
        $this->assertCount(1, $this->mail);
        $this->assertSame('Ada.Lovelace@Example.edu', $this->mail[0][0], 'mailed to the address on the account');
        $this->assertSame(1, preg_match('/token=([0-9a-f]+)/', $this->mail[0][1], $match));

        // The reset is recorded against the account's own spelling, which is
        // what updatePassword() matches on.
        $email = $model->checkToken($match[1]);
        $this->assertSame('Ada.Lovelace@Example.edu', $email);
        $this->assertTrue($model->updatePassword($email, 'a-brand-new-password'));
        $this->assertTrue((new user($this->dbModel()))->validateUser('ada.lovelace@example.edu', 'a-brand-new-password'));
        $this->assertFalse((new user($this->dbModel()))->validateUser('ada.lovelace@example.edu', 'correct-horse-battery'));
    }
}
