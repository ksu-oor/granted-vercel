<?php
/**
 * Password-reset links: built from the configured site address (never the
 * request), and the token is only stored as a hash.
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

class ResetLinkTest extends TestCase
{
    private PDO $pdo;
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
        // Same width as the real column, to prove the stored value fits.
        $this->pdo->exec('CREATE TABLE password_resets (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT, token TEXT CHECK (length(token) <= 50), expires TEXT)');
        $this->pdo->prepare("INSERT INTO users (email, first, last, level, passwordhash) VALUES ('ada@example.edu', 'Ada', 'L', 'admin', ?)")
            ->execute([helper::hashPassword('correct-horse-battery')]);
        $this->mail = [];
        helper::$mailer = function ($to, $subject, $message) {
            $this->mail[] = [$to, $message];
            return true;
        };
        $this->errorLog = ini_set('error_log', '/dev/null');
    }

    protected function tearDown(): void
    {
        if (!$this->confIniExisted && file_exists($this->confIni)) {
            unlink($this->confIni);
        }
        helper::$mailer = null;
        helper::setBaseUrl(null);
        unset($_SERVER['SERVER_NAME'], $_SERVER['HTTP_HOST']);
        ini_set('error_log', (string)$this->errorLog);
        // Messages queued for the user by the code under test.
        ob_start();
        \Nsfproject\helper\logger::getInstance()->displayUserMessage();
        ob_end_clean();
    }

    private function userModel(): user
    {
        $db = $this->createMock(dbModel::class);
        $db->method('getDB')->willReturn($this->pdo);
        return new user($db);
    }

    public function testLinkUsesTheConfiguredAddressNotTheRequestHost(): void
    {
        $_SERVER['SERVER_NAME'] = 'evil.example';
        $_SERVER['HTTP_HOST'] = 'evil.example';
        helper::setBaseUrl('https://research.example.edu/some/path?x=1');

        $this->assertSame('https://research.example.edu' . WEB_PATH . '/forgotPassword.php?token=abc123', helper::passwordResetUrl('abc123'));

        $this->assertTrue($this->userModel()->sendPasswordResetLink('ada@example.edu'));
        $this->assertCount(1, $this->mail);
        $this->assertStringContainsString('https://research.example.edu' . WEB_PATH . '/forgotPassword.php?token=', $this->mail[0][1]);
        $this->assertStringNotContainsString('evil.example', $this->mail[0][1]);
    }

    public function testNothingIsSentWithoutAConfiguredAddress(): void
    {
        $_SERVER['SERVER_NAME'] = 'evil.example';
        $_SERVER['HTTP_HOST'] = 'evil.example';
        helper::setBaseUrl(null);

        $this->assertNull(helper::baseUrl());
        $this->assertFalse($this->userModel()->sendPasswordResetLink('ada@example.edu'));
        $this->assertFalse($this->userModel()->sendPasswordResetLink('nobody@example.edu'), 'same outcome for an unknown address');
        $this->assertCount(0, $this->mail);
        $this->assertSame(0, (int)$this->pdo->query('SELECT COUNT(*) FROM password_resets')->fetchColumn());

        $this->expectException(\RuntimeException::class);
        helper::passwordResetUrl('abc123');
    }

    public function testRequestHostIsNotReadAnywhereInTheHelper(): void
    {
        $src = file_get_contents(dirname(__DIR__) . '/includes/nsfproject/helper/helper.php');
        $this->assertStringNotContainsString("\$_SERVER['SERVER_NAME']", $src);
        $this->assertStringNotContainsString("\$_SERVER['HTTP_HOST']", $src);
    }

    public function testNormalizeBaseUrl(): void
    {
        $good = [
            'https://research.example.edu' => 'https://research.example.edu',
            'https://Research.Example.EDU/' => 'https://research.example.edu',
            'https://research.example.edu/nsfproject/index.php?x=1#y' => 'https://research.example.edu',
            'http://localhost:8080' => 'http://localhost:8080',
            'research.example.edu' => 'https://research.example.edu',
            ' https://research.example.edu ' => 'https://research.example.edu',
            'https://[2001:db8::1]:8443' => 'https://[2001:db8::1]:8443',
        ];
        foreach ($good as $input => $expected) {
            $this->assertSame($expected, helper::normalizeBaseUrl($input), $input);
        }
        $bad = ['', '   ', 'javascript:alert(1)', 'ftp://example.edu', 'https://', 'https://user:pw@example.edu', 'https://exa mple.edu', "https://example.edu\r\nBcc: x@y", 'https://evil.example\\@good.example', 'https://<script>'];
        foreach ($bad as $input) {
            $this->assertNull(helper::normalizeBaseUrl($input), var_export($input, true));
        }
        $this->assertNull(helper::normalizeBaseUrl(null));
    }

    public function testAddressComesFromEnvironmentOrIni(): void
    {
        helper::loadSecurityConfig(['site' => ['baseUrl' => 'https://from-ini.example.edu']]);
        $this->assertSame('https://from-ini.example.edu', helper::baseUrl());

        putenv('APP_BASE_URL=https://from-env.example.edu');
        try {
            helper::loadSecurityConfig(['site' => ['baseUrl' => 'https://from-ini.example.edu']]);
            $this->assertSame('https://from-env.example.edu', helper::baseUrl());
        } finally {
            putenv('APP_BASE_URL');
            // loadSecurityConfig() also reloads the pepper; put the test one back.
            helper::setPepper(str_repeat('test-pepper-', 4));
        }

        helper::loadSecurityConfig([]);
        helper::setPepper(str_repeat('test-pepper-', 4));
        $this->assertNull(helper::baseUrl());
    }

    public function testPrepareIniFileStoresOnlyTheOrigin(): void
    {
        $input = ['siteTitle' => '', 'logo' => '', 'schoolName' => '', 'emailSender' => '', 'copyright' => '',
            'resourceLink' => [], 'host' => '', 'port' => '', 'dbname' => '', 'user' => '', 'password' => '', 'override' => '', 'includesdir' => ''];
        $this->assertSame('https://research.example.edu', helper::prepareIniFile($input + ['baseUrl' => 'https://research.example.edu/x'])['site']['baseUrl']);
        $this->assertSame('', helper::prepareIniFile($input + ['baseUrl' => 'javascript:alert(1)'])['site']['baseUrl']);
        $this->assertSame('', helper::prepareIniFile($input)['site']['baseUrl']);
    }

    public function testOnlyAHashOfTheTokenIsStored(): void
    {
        helper::setBaseUrl('https://research.example.edu');
        $this->assertTrue($this->userModel()->sendPasswordResetLink('ada@example.edu'));
        $this->assertSame(1, preg_match('/token=([0-9a-f]{32})\b/', $this->mail[0][1], $match));
        $emailed = $match[1];

        $stored = $this->pdo->query('SELECT token FROM password_resets')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertCount(1, $stored);
        $this->assertNotSame($emailed, $stored[0]);
        $this->assertStringNotContainsString($emailed, $stored[0]);
        $this->assertSame(user::hashResetToken($emailed), $stored[0]);
        $this->assertSame(50, strlen($stored[0]), 'fits the CHAR(50) column');

        $this->assertSame('ada@example.edu', $this->userModel()->checkToken($emailed));
        $this->assertFalse($this->userModel()->checkToken($stored[0]), 'the value in the table is not usable as a link');
    }

    public function testExpiredTokensAreRejectedAndPurged(): void
    {
        helper::setBaseUrl('https://research.example.edu');
        $insert = $this->pdo->prepare('INSERT INTO password_resets (email, token, expires) VALUES (?, ?, ?)');
        $insert->execute(['grace@example.edu', user::hashResetToken('old-token'), date('Y-m-d H:i:s', time() - 60)]);
        $insert->execute(['grace@example.edu', user::hashResetToken('live-token'), date('Y-m-d H:i:s', time() + 600)]);

        $this->assertFalse($this->userModel()->checkToken('old-token'));
        $this->assertSame('grace@example.edu', $this->userModel()->checkToken('live-token'));

        // Sending any new link clears out expired rows (for every account).
        $this->userModel()->sendPasswordResetLink('ada@example.edu');
        $left = $this->pdo->query('SELECT token FROM password_resets ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertCount(2, $left);
        $this->assertSame(user::hashResetToken('live-token'), $left[0]);
    }

    public function testMailFailureIsReported(): void
    {
        helper::setBaseUrl('https://research.example.edu');
        helper::$mailer = fn() => false;
        $this->assertFalse($this->userModel()->sendPasswordResetLink('ada@example.edu'));
    }

    /**
     * helper used to need WEB_PATH defined before any of its static
     * properties were touched, which made setup3.php die with
     * 'Undefined constant "WEB_PATH"' after writing the config files.
     */
    public function testHelperWorksBeforeWebPathIsDefined(): void
    {
        $autoload = dirname(__DIR__) . '/includes/nsfproject/vendor/autoload.php';
        $code = 'require ' . var_export($autoload, true) . ';'
            . '\Nsfproject\helper\helper::loadSecurityConfig(["security" => ["pepper" => str_repeat("p", 40)]]);'
            . 'echo defined("WEB_PATH") ? "defined" : (strlen(\Nsfproject\helper\helper::hashPassword("x")) > 20 ? "ok" : "bad");';
        $output = [];
        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1', $output, $status);
        $this->assertSame(0, $status, implode("\n", $output));
        $this->assertSame('ok', implode("\n", $output));
    }
}
