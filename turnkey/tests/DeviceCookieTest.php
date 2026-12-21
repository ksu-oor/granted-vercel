<?php
/**
 * The cookie that marks a browser as having logged in to an account before
 * (helper/deviceCookie.php). How it changes login limits is covered in
 * ThrottleTest.
 *
 * @category Testing
 * @package Nsfproject\Tests
 */

namespace Nsfproject\Tests;

use PHPUnit\Framework\TestCase;
use Nsfproject\helper\deviceCookie;
use Nsfproject\helper\helper;

class DeviceCookieTest extends TestCase
{
    /** Same value tests/bootstrap.php sets. */
    private const PEPPER = 'test-pepper-test-pepper-test-pepper-test-pepper-';
    private int $now = 1_800_000_000;
    /** @var array<int, array{string, string, array}> every cookie "sent" */
    private array $sent = [];

    protected function setUp(): void
    {
        $this->sent = [];
        deviceCookie::$setter = function (string $name, string $value, array $options): bool {
            $this->sent[] = [$name, $value, $options];
            return true;
        };
    }

    protected function tearDown(): void
    {
        deviceCookie::$setter = null;
        helper::setPepper(self::PEPPER);
        unset($_COOKIE[deviceCookie::NAME]);
    }

    public function testCookieIsRecognisedForItsOwnAccountOnly(): void
    {
        $cookie = deviceCookie::mint(7, $this->now);
        $this->assertMatchesRegularExpression('/^v1\.\d{10}\.[0-9a-f]{32}\.[0-9a-f]{64}$/', $cookie);

        $nonce = deviceCookie::verify($cookie, 7, $this->now);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (string)$nonce);
        $this->assertSame(explode('.', $cookie)[2], $nonce);

        $this->assertNull(deviceCookie::verify($cookie, 8, $this->now), 'another account');
        $this->assertNotSame($cookie, deviceCookie::mint(7, $this->now), 'every cookie has its own nonce');
    }

    public function testForgedExpiredOrMalformedCookieIsIgnored(): void
    {
        $cookie = deviceCookie::mint(7, $this->now);
        [$version, $expires, $nonce, $mac] = explode('.', $cookie);

        $this->assertNotNull(deviceCookie::verify($cookie, 7, $this->now + deviceCookie::LIFETIME));
        $this->assertNull(deviceCookie::verify($cookie, 7, $this->now + deviceCookie::LIFETIME + 1), 'expired');

        $later = (int)$expires + 86400;
        $forged = [
            'longer life' => "$version.$later.$nonce.$mac",
            'another nonce' => "$version.$expires." . str_repeat('0', 32) . ".$mac",
            'another mac' => "$version.$expires.$nonce." . str_repeat('0', 64),
            'unsigned' => "$version.$expires.$nonce.",
            'version' => "v2.$expires.$nonce.$mac",
            'upper case' => strtoupper($cookie),
            'trailing data' => $cookie . 'x',
            'trailing newline' => $cookie . "\n",
            'empty' => '',
            'junk' => 'not a cookie',
        ];
        foreach ($forged as $what => $value) {
            $this->assertNull(deviceCookie::verify($value, 7, $this->now), $what);
        }
        $this->assertNull(deviceCookie::verify(null, 7, $this->now));
    }

    public function testCookieDoesNotSurviveAPepperChange(): void
    {
        $cookie = deviceCookie::mint(7, $this->now);
        helper::setPepper(str_repeat('another-pepper-', 4));
        $this->assertNull(deviceCookie::verify($cookie, 7, $this->now));
        helper::setPepper(self::PEPPER);
        $this->assertNotNull(deviceCookie::verify($cookie, 7, $this->now));
    }

    public function testKeyIsNotThePepperItself(): void
    {
        $key = helper::deriveKey('device-cookie');
        $this->assertNotSame(self::PEPPER, $key);
        $this->assertNotSame($key, helper::deriveKey('something-else'));
        $this->assertSame($key, helper::deriveKey('device-cookie'));
    }

    public function testNoCookieWithoutAPepper(): void
    {
        $cookie = deviceCookie::mint(7, $this->now);
        helper::setPepper(null);

        $this->assertNull(deviceCookie::verify($cookie, 7, $this->now), 'nothing can be verified, so no browser is known');
        deviceCookie::issue(7);
        $this->assertSame([], $this->sent);
        $this->expectException(\RuntimeException::class);
        deviceCookie::mint(7, $this->now);
    }

    public function testIssuedCookieIsHiddenFromScriptsAndOtherSites(): void
    {
        deviceCookie::issue(7);
        $this->assertCount(1, $this->sent);
        [$name, $value, $options] = $this->sent[0];

        $this->assertSame('nsf_device', $name);
        $this->assertNotNull(deviceCookie::verify($value, 7));
        $this->assertTrue($options['httponly']);
        $this->assertSame('Strict', $options['samesite']);
        $this->assertSame('/', $options['path']);
        $this->assertSame(session_get_cookie_params()['secure'], $options['secure'], 'HTTPS-only whenever the session cookie is');
        $this->assertEqualsWithDelta(time() + deviceCookie::LIFETIME, $options['expires'], 5);
    }

    public function testCookieIsReadFromTheRequest(): void
    {
        $this->assertNull(deviceCookie::fromRequest());
        $_COOKIE[deviceCookie::NAME] = 'abc';
        $this->assertSame('abc', deviceCookie::fromRequest());
        $_COOKIE[deviceCookie::NAME] = ['abc'];
        $this->assertNull(deviceCookie::fromRequest(), 'nsf_device[]=... is not a cookie value');
    }
}
