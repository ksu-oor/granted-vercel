<?php
/**
 * Container deployment: whether X-Forwarded-For is believed
 * (docker/proxy-config.php).
 *
 * @category Testing
 * @package Nsfproject\Tests
 */

namespace Nsfproject\Tests;

use PHPUnit\Framework\TestCase;

class ProxyTrustTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
        $file = $this->root . '/docker/proxy-config.php';
        if (!is_file($file)) {
            $this->markTestSkipped('docker/proxy-config.php is not part of this copy of the project.');
        }
        require_once $file;
    }

    private function trusts(array $env): bool
    {
        $result = \proxyTrust($env);
        $this->assertNotSame('', trim($result['reason']), 'the boot log always says which mode was chosen');
        return $result['trust'];
    }

    public function testOffUnlessSomethingSaysOtherwise(): void
    {
        // Anyone who can reach the container directly could otherwise send
        // the header themselves and pick a new address for every attempt.
        $this->assertFalse($this->trusts([]));
        $this->assertFalse($this->trusts(['APP_TRUST_PROXY' => '', 'VERCEL' => '']));
        $this->assertFalse($this->trusts(['VERCEL' => '0']));
        $this->assertFalse($this->trusts(['VERCEL' => 'true']), 'Vercel sets exactly 1');
        $this->assertStringContainsString('APP_TRUST_PROXY=1', \proxyTrust([])['reason'], 'says how to turn it on');
    }

    public function testVercelTurnsItOnWhenUnset(): void
    {
        $this->assertTrue($this->trusts(['VERCEL' => '1']));
        $this->assertTrue($this->trusts(['VERCEL' => '1', 'APP_TRUST_PROXY' => '']));
    }

    public function testExplicitSettingWins(): void
    {
        foreach (['1', 'true', 'on', 'yes', ' 1 '] as $on) {
            $this->assertTrue($this->trusts(['APP_TRUST_PROXY' => $on]), var_export($on, true));
        }
        foreach (['0', 'false', 'off', 'no', 'maybe'] as $off) {
            $this->assertFalse($this->trusts(['APP_TRUST_PROXY' => $off, 'VERCEL' => '1']), var_export($off, true));
        }
    }

    public function testImageNoLongerTurnsItOnByItself(): void
    {
        $dockerfile = file_get_contents($this->root . '/Dockerfile.vercel');
        $this->assertDoesNotMatchRegularExpression('/^\s*ENV\s+APP_TRUST_PROXY\b/m', $dockerfile);
        $this->assertStringContainsString('COPY docker/proxy-config.php', $dockerfile, 'generate-config.php requires it at boot');

        $boot = file_get_contents($this->root . '/docker/generate-config.php');
        $this->assertStringContainsString('proxyTrust(getenv())', $boot);
        $this->assertStringContainsString("'trustProxy' => \$proxy['trust']", $boot);
        $this->assertStringContainsString("\$proxy['reason']", $boot, 'the chosen mode is printed at start');
    }
}
