<?php
/**
 * Values that come from the request, the database or the configuration are
 * escaped where they are written into a page. (Page content and embed are
 * the exception: they are HTML by design.)
 *
 * @category Testing
 * @package Nsfproject\Tests
 */

namespace Nsfproject\Tests;

use PHPUnit\Framework\TestCase;
use Nsfproject\helper\dbModel;
use Nsfproject\helper\helper;
use Nsfproject\helper\logger;
use Nsfproject\models\navigation;

class OutputEscapingTest extends TestCase
{
    private const XSS = '"><script>alert(1)</script>';
    private string $views;

    protected function setUp(): void
    {
        $this->views = dirname(__DIR__) . '/includes/nsfproject/helper/views';
        $_SERVER['PHP_SELF'] = '/index.php';
    }

    protected function tearDown(): void
    {
        unset($_SERVER['REQUEST_URI'], $_SERVER['PHP_SELF']);
    }

    private function view(string $file, array $vars): string
    {
        extract($vars);
        ob_start();
        include "{$this->views}/$file";
        return ob_get_clean();
    }

    private function startSession(): void
    {
        // Forms render a CSRF field, which needs a session.
        if (session_status() !== PHP_SESSION_ACTIVE) {
            ini_set('session.use_cookies', '0');
            ini_set('session.cache_limiter', '');
            session_start();
        }
    }

    public function testNoAccessRedirectCannotBreakOutOfTheScript(): void
    {
        $uri = '/nsfproject/pages/18?x=";alert(document.cookie);//</script><script>alert(2)</script>&y=\'';
        $_SERVER['REQUEST_URI'] = $uri;
        $html = $this->view('noaccess.php', []);

        $this->assertStringNotContainsString('alert(document.cookie)', $html);
        $this->assertStringNotContainsString('<script>alert(2)', $html);
        $this->assertSame(1, substr_count($html, '</script>'), 'only the view\'s own closing tag');

        // The script still redirects to the right place: the JS string
        // decodes to the login URL carrying the original address.
        $this->assertSame(1, preg_match('/window\.location\.href = (".*");/', $html, $match));
        $target = json_decode($match[1]);
        $this->assertSame(WEB_PATH . '/login.php?return=' . rawurlencode($uri), $target);
        parse_str(parse_url($target, PHP_URL_QUERY), $query);
        $this->assertSame($uri, $query['return']);
    }

    public function testLoginRedirectsEncodeTheReturnAddress(): void
    {
        $start = dirname(__DIR__) . '/html/nsfproject/assets/nsfproject/start';
        foreach (['adminLoginNeeded.php', 'loginNeeded.php'] as $file) {
            $src = file_get_contents("$start/$file");
            $this->assertStringContainsString("rawurlencode((string)(\$_SERVER['REQUEST_URI']", $src, $file);
            $this->assertStringNotContainsString("return='.\$_SERVER['REQUEST_URI']", $src, $file);
        }
    }

    public function testUserMessagesAreEscapedUnlessMarkedAsTrustedHtml(): void
    {
        $logger = logger::getInstance();
        $logger->logUserMessage('Database error adding user: Duplicate entry \'' . self::XSS . '\'');
        $logger->logUserMessage('Visit <a href="/setup4.php">step 4</a>', true);
        $logger->logUserMessage('<b>plain</b>');
        ob_start();
        $logger->displayUserMessage();
        $html = ob_get_clean();

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringContainsString('<a href="/setup4.php">step 4</a>', $html);
        $this->assertStringContainsString('&lt;b&gt;plain&lt;/b&gt;', $html);

        // The "trusted" mark belongs to that message only, not to its slot.
        $logger->logUserMessage('<i>later</i>');
        $logger->logUserMessage('<i>later still</i>');
        ob_start();
        $logger->displayUserMessage();
        $html = ob_get_clean();
        $this->assertStringNotContainsString('<i>', $html);
    }

    public function testErrorQueryParameterOnlySelectsAFixedNotice(): void
    {
        $src = file_get_contents(dirname(__DIR__) . '/html/nsfproject/assets/nsfproject/start/noLoginNeeded.php');
        $this->assertStringNotContainsString("logUserMessage(htmlspecialchars(\$_GET['error']))", $src);
        $this->assertStringContainsString("\$notices[\$_GET['error']]", $src);
    }

    public function testNavigationEscapesTitlesAndUrls(): void
    {
        $nav = new navigation($this->createMock(dbModel::class));
        $property = new \ReflectionProperty($nav, 'navigation');
        $property->setValue($nav, [
            ['id' => 1, 'title' => 'R&D <img src=x onerror=alert(1)>', 'parentid' => null, 'is_default' => 0, 'url' => 'a"onmouseover="alert(1)'],
            ['id' => 2, 'title' => self::XSS, 'parentid' => 1, 'is_default' => 0],
        ]);
        $html = $nav->buildNestedNavigation();

        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('"onmouseover="', $html);
        $this->assertStringContainsString('R&amp;D &lt;img src=x onerror=alert(1)&gt;', $html);
        $this->assertStringContainsString('href="' . WEB_PATH . '/pages/2"', $html);
    }

    public function testHeaderAndFooterConfigurationValuesAreEscaped(): void
    {
        $header = helper::hydrateHTML('<title>SITETITLE</title><img src="LOGO" alt="SCHOOLNAME">', 'header', [
            'header' => ['siteTitle' => '</title><script>alert(1)</script>', 'logo' => 'x" onerror="alert(1)', 'schoolName' => 'Kennesaw & Co'],
        ]);
        $this->assertStringNotContainsString('<script>', $header);
        $this->assertStringNotContainsString('" onerror="', $header);
        $this->assertStringContainsString('alt="Kennesaw &amp; Co"', $header);

        $footer = helper::hydrateHTML('<img src="logo" alt="schoolName">MYRESOURCELINKS<p>copyright</p>', 'footer', [
            'footer' => ['emailSender' => 'a@example.edu', 'copyright' => '<b onmouseover=alert(1)>c</b>', 'logo' => 'x" onerror="alert(1)', 'schoolName' => self::XSS, 'resourceLink' => []],
        ]);
        $this->assertStringNotContainsString('<script>', $footer);
        $this->assertStringNotContainsString('<b ', $footer);
        $this->assertStringNotContainsString('" onerror="', $footer);
    }

    public function testFooterLinksAreEscapedAndOnlyLinkToSafeUrls(): void
    {
        $footer = helper::hydrateHTML('MYRESOURCELINKS', 'footer', ['footer' => ['resourceLink' => [
            '[KSU Research](https://research.kennesaw.edu/?a=1&b=2)',
            '[Mail us](mailto:oor@example.edu)',
            '[Local](/nsfproject/pages/3)',
            '[Click me](javascript:void 0)',
            '[Sneaky](JaVaScRiPt:alert(1))',
            '[Entity](javascript&colon;alert(1))',
            '[Data](data:text/html,<script>alert(1)</script>)',
            '[<img src=x onerror=alert(1)>](https://example.edu/"onmouseover="alert(1))',
            'before <script>alert(1)</script> [ok](https://example.edu) after <b>',
        ]]]);

        $this->assertStringContainsString('<a href="https://research.kennesaw.edu/?a=1&amp;b=2">KSU Research</a>', $footer);
        $this->assertStringContainsString('<a href="mailto:oor@example.edu">Mail us</a>', $footer);
        $this->assertStringContainsString('<a href="/nsfproject/pages/3">Local</a>', $footer);
        $this->assertStringContainsString('<a href="https://example.edu">ok</a>', $footer);

        // What the browser will treat as each link's target, after it decodes
        // the attribute: none may be a script or data URL. That includes the
        // entity-encoded scheme, which must stay literal text ("&amp;colon;").
        preg_match_all('/href="([^"]*)"/', $footer, $hrefs);
        $this->assertCount(6, $hrefs[1]);
        foreach ($hrefs[1] as $href) {
            $this->assertSame(0, preg_match('/^\s*(javascript|data|vbscript):/i', html_entity_decode($href, ENT_QUOTES | ENT_HTML5)), $href);
        }
        $this->assertStringNotContainsString('<script>', $footer);
        $this->assertStringNotContainsString('<img', $footer);
        $this->assertStringNotContainsString('<b>', $footer);
        $this->assertStringNotContainsString('"onmouseover="', $footer);
        // The unsafe ones still show their text.
        $this->assertStringContainsString('<li>Click me</li>', $footer);
    }

    public function testCssOverrideIsEscaped(): void
    {
        $src = file_get_contents(dirname(__DIR__) . '/includes/nsfproject/helper/helper.php');
        $this->assertStringContainsString("href=\"' . self::e(\$ini['CSS']['override']) . '\">'", $src);
    }

    public function testAdminViewsEscapeDatabaseAndConfigValues(): void
    {
        $list = $this->view('displayPageList.php', ['pages' => [
            ['id' => 5, 'title' => self::XSS, 'active' => true, 'secure' => '1', 'is_default' => 0, 'parentid' => null],
        ]]);
        $this->assertStringNotContainsString('<script>', $list);
        $this->assertStringContainsString('&lt;script&gt;', $list);
        $this->assertSame(2, substr_count($list, '<td>Yes</td>'), 'flags read the same on MySQL (1) and PostgreSQL (true)');
        $this->assertStringContainsString('<td>none</td>', $list);

        $welcome = $this->view('adminwelcome.php', ['ini' => ['header' => ['siteTitle' => self::XSS]]]);
        $this->assertStringNotContainsString('<script>', $welcome);
    }

    public function testPageEditorEscapesStoredHtmlInsideTextareas(): void
    {
        $this->startSession();
        $stored = '</textarea><script>alert(1)</script><p>R&amp;D &lt;tag&gt;</p>';
        $form = $this->view('addeditpage.php', [
            'title' => 'T', 'parentid' => '', 'active' => 1, 'secure' => 0, 'is_default' => 0, 'button' => 'Update Page',
            'embed' => $stored, 'content' => $stored,
        ]);
        $this->assertSame(2, substr_count($form, '</textarea>'), 'only the two real closing tags');
        $this->assertStringNotContainsString('<script>alert(1)</script>', $form);
        // What the browser hands back from the textarea is exactly what was stored.
        $this->assertSame(1, preg_match('#<textarea id="content"[^>]*>(.*?)</textarea>#s', $form, $match));
        $this->assertSame($stored, html_entity_decode($match[1], ENT_QUOTES));
    }

    public function testSetupFormEscapesValuesPutBackAfterAnError(): void
    {
        $form = new \Nsfproject\helper\setupForm([
            'header' => ['siteTitle' => "x' autofocus onfocus='alert(1)"],
            'footer' => ['copyright' => self::XSS, 'resourceLink' => ["[a](b)' onfocus='alert(1)"]],
            'database' => ['host' => self::XSS],
            'CSS' => ['override' => self::XSS],
            'site' => ['baseUrl' => 'https://research.example.edu'],
        ], '/var/www');
        $form->buildSetupForm();
        ob_start();
        $form->display('setup3.php');
        $html = ob_get_clean();

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString("' autofocus onfocus='", $html);
        $this->assertStringNotContainsString("' onfocus='", $html);
        $this->assertStringContainsString("name='baseUrl' value='https://research.example.edu'", $html);
    }
}
