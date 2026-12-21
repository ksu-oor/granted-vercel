<?php
/**
 * Marks a browser that has logged in to an account before.
 *
 * Failed logins for an account are limited, and without this anyone who
 * knows an administrator's email address could keep that limit used up and
 * so keep the administrator out. A browser that carries this cookie for the
 * account is counted on its own instead (throttle rule login_device), so
 * other people's failures don't block it. This is the "device cookie" scheme
 * described by OWASP.
 *
 * The cookie is not a login: it only decides which counter a login attempt
 * is checked against. The password is still required.
 *
 * Value: v1.<expires>.<nonce>.<mac>, where mac is an HMAC over the user id,
 * the expiry and the nonce. It is tied to the user id rather than the email
 * address, so two accounts whose addresses differ only in letter case can't
 * use each other's cookie.
 *
 * @category
 * @package  Nsfproject\helper
 **/

namespace Nsfproject\helper;

class deviceCookie
{
    public const NAME = 'nsf_device';
    /** 180 days. A fresh cookie is issued at every login. */
    public const LIFETIME = 15552000;

    private const PATTERN = '/^v1\.(\d{10})\.([0-9a-f]{32})\.([0-9a-f]{64})$/D';

    /** @var callable|null replaces setcookie() in tests: fn(string $name, string $value, array $options) */
    public static $setter = null;

    /** The cookie sent with this request, if any. */
    public static function fromRequest(): ?string
    {
        $value = $_COOKIE[self::NAME] ?? null;
        return is_string($value) ? $value : null;
    }

    /**
     * A new cookie value for $userId.
     *
     * @throws \RuntimeException if no pepper is configured to sign it with
     */
    public static function mint(int $userId, ?int $now = null): string
    {
        $expires = ($now ?? time()) + self::LIFETIME;
        $nonce = bin2hex(random_bytes(16));
        return "v1.$expires.$nonce." . self::mac($userId, $expires, $nonce);
    }

    /**
     * The nonce of $cookie if it is a genuine, unexpired cookie for $userId;
     * null otherwise. Never throws.
     */
    public static function verify(?string $cookie, int $userId, ?int $now = null): ?string
    {
        if ($cookie === null || !preg_match(self::PATTERN, $cookie, $part)) {
            return null;
        }
        [, $expires, $nonce, $mac] = $part;
        if ((int)$expires < ($now ?? time())) {
            return null;
        }
        try {
            $expected = self::mac($userId, (int)$expires, $nonce);
        } catch (\RuntimeException $e) {
            // No pepper: nothing can be verified, so no browser is known.
            return null;
        }
        return hash_equals($expected, $mac) ? $nonce : null;
    }

    /**
     * Give this browser a cookie for $userId. Call after a successful login.
     */
    public static function issue(int $userId): void
    {
        if (self::$setter === null && headers_sent()) {
            error_log('Device cookie not set: output had already started.');
            return;
        }
        try {
            $value = self::mint($userId);
        } catch (\RuntimeException $e) {
            return;
        }
        (self::$setter ?? 'setcookie')(self::NAME, $value, [
            'expires' => time() + self::LIFETIME,
            'path' => '/',
            // Same rule as the session cookie (assets/nsfproject/start/init.php).
            'secure' => (bool)(session_get_cookie_params()['secure'] ?? false),
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
    }

    private static function mac(int $userId, int $expires, string $nonce): string
    {
        return hash_hmac('sha256', "v1|$userId|$expires|$nonce", helper::deriveKey('device-cookie'));
    }
}
