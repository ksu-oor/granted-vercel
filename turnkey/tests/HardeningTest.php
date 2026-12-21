<?php
/**
 * Follow-up hardening: open-redirect guard, single-use password reset
 * tokens, POST-only logout, DB password never rendered.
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

class HardeningTest extends TestCase
{
    public function testSafeLocalPathAllowsSameSitePaths(): void
    {
        $this->assertSame('/manage/user', helper::safeLocalPath('/manage/user'));
        $this->assertSame('/nsfproject/index.php?_focus=3', helper::safeLocalPath('/nsfproject/index.php?_focus=3'));
    }

    public function testSafeLocalPathBlocksOffSiteRedirects(): void
    {
        $home = WEB_PATH . '/';
        foreach (['https://evil.example', '//evil.example', '/\\evil.example', 'evil.example', '', "/ok\r\nSet-Cookie: x=y", 'javascript:alert(1)'] as $bad) {
            $this->assertSame($home, helper::safeLocalPath($bad), var_export($bad, true));
        }
    }

    public function testResetTokensAreSingleUse(): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $pdo->exec('CREATE TABLE password_resets (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT, token TEXT, expires TEXT)');
        // The table holds a hash of the token, never the token itself.
        $pdo->prepare('INSERT INTO password_resets (email, token, expires) VALUES (?, ?, ?)')
            ->execute(['a@x.edu', user::hashResetToken('tok123'), date('Y-m-d H:i:s', time() + 3600)]);

        $db = $this->createMock(dbModel::class);
        $db->method('getDB')->willReturn($pdo);
        $user = new user($db);

        $this->assertSame('a@x.edu', $user->checkToken('tok123'));
        $user->consumeResetTokens('a@x.edu');
        $this->assertFalse($user->checkToken('tok123'), 'token must not be reusable after a reset');
        $this->assertFalse($user->checkToken(''));
        $this->assertFalse($user->checkToken(null));
    }

    public function testUpdatePasswordRechecksAndConsumesToken(): void
    {
        $src = file_get_contents(dirname(__DIR__) . '/html/nsfproject/updatePassword.php');
        $this->assertStringContainsString('checkToken($_SESSION[\'reset_token\'])', $src);
        $this->assertStringContainsString('consumeResetTokens(', $src);
        $this->assertStringContainsString('MIN_PASSWORD_LENGTH', $src);
        $forgot = file_get_contents(dirname(__DIR__) . '/html/nsfproject/forgotPassword.php');
        $this->assertStringNotContainsString('is email', $forgot, 'debug echo of the email removed');
    }

    public function testLogoutIsPostOnly(): void
    {
        $root = dirname(__DIR__) . '/html/nsfproject';
        $logout = file_get_contents("$root/logout.php");
        $this->assertStringContainsString("start/init.php", $logout, 'init.php enforces CSRF on the POST');
        $postBranch = strpos($logout, "=== 'POST')");
        $destroy = strpos($logout, 'session_destroy()');
        $this->assertNotFalse($postBranch);
        $this->assertGreaterThan($postBranch, $destroy, 'session is only destroyed inside the POST branch');
        $this->assertSame(1, substr_count($logout, 'session_destroy()'));
        $header = file_get_contents("$root/assets/nsfproject/header/regular-header.php");
        $this->assertStringNotContainsString("href='\". WEB_PATH . \"/logout.php'", $header);
        $this->assertStringContainsString('csrf::field()', $header);
    }

    public function testDatabasePasswordIsNeverRendered(): void
    {
        $views = dirname(__DIR__) . '/includes/nsfproject/helper/views';
        $ini = [
            'header' => ['siteTitle' => 't', 'logo' => 'l', 'schoolName' => 's'],
            'database' => ['host' => 'h', 'port' => 3306, 'dbname' => 'd', 'user' => 'u', 'password' => 'Sup3r-Secret-DB-pw'],
            'security' => ['pepper' => 'Pepper-Should-Not-Show-0123456789abcdef'],
        ];
        // confform.php renders a CSRF field, which needs a session.
        if (session_status() !== PHP_SESSION_ACTIVE) {
            ini_set('session.use_cookies', '0');
            ini_set('session.cache_limiter', '');
            session_start();
        }
        foreach (['configuration.php', 'confform.php'] as $view) {
            ob_start();
            include "$views/$view";
            $html = ob_get_clean();
            $this->assertStringNotContainsString('Sup3r-Secret-DB-pw', $html, $view);
            $this->assertStringNotContainsString('Pepper-Should-Not-Show', $html, $view);
        }
    }

    /**
     * settings.php is PHP that every request runs, and the setup wizard
     * fills it in from a form field. Whatever that field holds, the file
     * must stay two string assignments and nothing else.
     */
    public function testSettingsFileCannotBeGivenCode(): void
    {
        $paths = [
            "/var/www",
            "x'.system('id').'",
            "x'; echo 'injected'; //",
            "it's \"quoted\" \\ and \$variable {\$braces}",
            "ends with a backslash\\",
            "line\nbreak ?> <?php echo 1;",
        ];
        $significant = function (string $php): array {
            $tokens = [];
            foreach (token_get_all($php) as $token) {
                if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_OPEN_TAG], true)) {
                    continue;
                }
                $tokens[] = $token;
            }
            return $tokens;
        };
        foreach ($paths as $path) {
            $contents = helper::settingsFileContents("$path/autoload.php", "$path/conf.ini");
            $this->assertStringStartsWith('<?php', $contents);
            $tokens = $significant($contents);
            $shape = array_map(fn($token) => is_array($token) ? token_name($token[0]) : $token, $tokens);
            $this->assertSame(
                ['T_REQUIRE_ONCE', 'T_CONSTANT_ENCAPSED_STRING', ';', 'T_VARIABLE', '=', 'T_CONSTANT_ENCAPSED_STRING', ';'],
                $shape,
                var_export($path, true)
            );
            $this->assertSame('$inifilelocation', $tokens[3][1]);
            // Each literal is exactly the path that went in. Evaluating one
            // string literal can't run anything else.
            $this->assertSame("$path/autoload.php", eval('return ' . $tokens[1][1] . ';'));
            $this->assertSame("$path/conf.ini", eval('return ' . $tokens[5][1] . ';'));
        }
    }

    public function testSetupWizardOnlyWritesSettingsForARealIncludesDirectory(): void
    {
        $root = dirname(__DIR__) . '/html/nsfproject';
        $setup3 = file_get_contents("$root/setup3.php");
        $check = strpos($setup3, '!is_file($autoloaddir)');
        $load = strpos($setup3, 'require_once $autoloaddir');
        $write = strpos($setup3, 'file_put_contents(');
        $this->assertNotFalse($check, 'the path from the form is checked');
        $this->assertGreaterThan($check, $load, 'nothing is loaded from it before the check');
        $this->assertGreaterThan($check, $write, 'nothing is written before the check');
        $this->assertStringContainsString('helper::settingsFileContents($autoloaddir, $inifilelocation)', $setup3);
        $this->assertStringNotContainsString("require_once '{\$autoloaddir}'", $setup3, 'the path is no longer pasted between quotes');
        $this->assertSame(1, substr_count($setup3, 'file_put_contents('));

        $setup2 = file_get_contents("$root/setup2.php");
        $this->assertGreaterThan(strpos($setup2, 'is_file($autoloaddir)'), strpos($setup2, 'require_once $autoloaddir'));

        // The container writes the same file the same way.
        $boot = dirname(__DIR__, 2) . '/docker/generate-config.php';
        if (is_file($boot)) {
            $this->assertStringContainsString('helper::settingsFileContents(', file_get_contents($boot));
        }
    }

    public function testContainerKeepsPhpErrorsOutOfThePage(): void
    {
        $file = dirname(__DIR__, 2) . '/Dockerfile.vercel';
        if (!is_file($file)) {
            $this->markTestSkipped('Dockerfile.vercel is not part of this copy of the project.');
        }
        $dockerfile = file_get_contents($file);
        foreach (['display_errors = Off', 'display_startup_errors = Off', 'log_errors = On', 'expose_php = Off'] as $setting) {
            $this->assertStringContainsString("'$setting'", $dockerfile);
        }
        $this->assertStringContainsString('/usr/local/etc/php/conf.d/zz-errors.ini', $dockerfile);
    }
}
