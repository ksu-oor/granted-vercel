<?php
/**
 * The page "active" flag is enforced when a page is rendered, not only in
 * the navigation.
 *
 * @category Testing
 * @package Nsfproject\Tests
 */

namespace Nsfproject\Tests;

use PDO;
use PHPUnit\Framework\TestCase;
use Nsfproject\helper\dbModel;
use Nsfproject\helper\helper;
use Nsfproject\models\pages;

class PageVisibilityTest extends TestCase
{
    protected function setUp(): void
    {
        $_SESSION = [];
        $_SERVER['REQUEST_URI'] = '/nsfproject/pages/7';
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        unset($_SERVER['REQUEST_URI']);
    }

    private function render($page): string
    {
        ob_start();
        try {
            helper::displayPage($page);
        } finally {
            $html = ob_get_clean();
        }
        return $html;
    }

    private function page(array $overrides = []): array
    {
        return $overrides + ['id' => 7, 'title' => 'Draft', 'content' => '<p>SECRET-DRAFT-CONTENT</p>', 'embed' => '<div>SECRET-EMBED</div>', 'active' => 1, 'secure' => 0, 'is_default' => 0];
    }

    public function testActivePageIsShown(): void
    {
        $html = $this->render($this->page());
        $this->assertStringContainsString('SECRET-DRAFT-CONTENT', $html);
        $this->assertStringContainsString('SECRET-EMBED', $html);
        $this->assertStringNotContainsString('Page not found', $html);
    }

    public function testInactivePageIsNotShownToVisitorsOrOrdinaryUsers(): void
    {
        // The ways the supported databases report "off", plus missing/unknown.
        foreach ([0, '0', false, null, 'f', '', 2] as $off) {
            foreach ([[], ['id' => 3, 'email' => 'u@example.edu', 'level' => 'user']] as $session) {
                $_SESSION = $session;
                $html = $this->render($this->page(['active' => $off]));
                $this->assertStringContainsString('Page not found', $html, var_export($off, true));
                $this->assertStringNotContainsString('SECRET', $html, var_export($off, true));
            }
        }
    }

    public function testInactiveAndMissingPagesLookTheSame(): void
    {
        $inactive = $this->render($this->page(['active' => 0]));
        $missing = $this->render(false);
        $this->assertSame($missing, $inactive);
        $this->assertStringContainsString('Page not found', $missing);
    }

    public function testInactiveSecurePageDoesNotEvenOfferALogin(): void
    {
        $html = $this->render($this->page(['active' => 0, 'secure' => 1]));
        $this->assertStringContainsString('Page not found', $html);
        $this->assertStringNotContainsString('login.php', $html);
    }

    public function testAdminCanPreviewAnInactivePage(): void
    {
        $_SESSION = ['id' => 1, 'email' => 'a@example.edu', 'level' => 'admin'];
        $html = $this->render($this->page(['active' => 0]));
        $this->assertStringContainsString('SECRET-DRAFT-CONTENT', $html);
        $this->assertStringContainsString('not active', $html);
    }

    public function testSecurePageStillRequiresLogin(): void
    {
        foreach ([1, '1', true] as $on) {
            $html = $this->render($this->page(['secure' => $on, 'active' => $on]));
            $this->assertStringContainsString('You must be logged in', $html);
            $this->assertStringNotContainsString('SECRET', $html);
        }
        $_SESSION = ['id' => 3, 'email' => 'u@example.edu', 'level' => 'user'];
        $this->assertStringContainsString('SECRET-DRAFT-CONTENT', $this->render($this->page(['secure' => 1])));
    }

    public function testFetchPageEnforcesTheFlagEndToEnd(): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $pdo->exec('CREATE TABLE pages (id INTEGER PRIMARY KEY, title TEXT, parentid INTEGER, embed TEXT, content TEXT, active INTEGER, secure INTEGER, is_default INTEGER)');
        $pdo->exec("INSERT INTO pages VALUES (1, 'Home', NULL, '', '<p>HOME-CONTENT</p>', 1, 0, 1), (2, 'Draft', NULL, '', '<p>DRAFT-CONTENT</p>', 0, 0, 0)");
        $db = $this->createMock(dbModel::class);
        $db->method('getDB')->willReturn($pdo);
        $pages = new pages($db);

        foreach ([[1, 'HOME-CONTENT'], ['default', 'HOME-CONTENT'], [2, 'Page not found'], [999, 'Page not found']] as [$id, $expected]) {
            ob_start();
            $pages->fetchPage($id);
            $html = ob_get_clean();
            $this->assertStringContainsString($expected, $html, (string)$id);
            $this->assertStringNotContainsString('DRAFT-CONTENT', $html, (string)$id);
        }
    }

    public function testFlag(): void
    {
        foreach ([1, '1', true, 't', 'true'] as $on) {
            $this->assertTrue(helper::flag($on), var_export($on, true));
        }
        foreach ([0, '0', false, null, '', 'f', 'false', 2, 'yes', []] as $off) {
            $this->assertFalse(helper::flag($off), var_export($off, true));
        }
    }
}
