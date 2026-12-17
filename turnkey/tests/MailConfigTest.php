<?php
/**
 * Container deployment: the msmtp configuration built from the SMTP_*
 * environment variables (docker/mail-config.php).
 *
 * @category Testing
 * @package Nsfproject\Tests
 */

namespace Nsfproject\Tests;

use PHPUnit\Framework\TestCase;

class MailConfigTest extends TestCase
{
    private const BASE = ['SMTP_HOST' => 'smtp.example.edu', 'APP_EMAIL_SENDER' => 'oor@example.edu'];

    protected function setUp(): void
    {
        $file = dirname(__DIR__, 2) . '/docker/mail-config.php';
        if (!is_file($file)) {
            $this->markTestSkipped('docker/mail-config.php is not part of this copy of the project.');
        }
        require_once $file;
    }

    /** @return string[] the settings, one per line */
    private function lines(array $env): array
    {
        $result = \msmtpConfig($env);
        $this->assertSame([], $result['problems']);
        $this->assertNotNull($result['config']);
        return explode("\n", $result['config']);
    }

    private function assertRejected(array $env, string $because): void
    {
        $result = \msmtpConfig($env);
        $this->assertNull($result['config'], $because);
        $this->assertNotEmpty($result['problems'], $because);
    }

    public function testNothingIsConfiguredWithoutAHost(): void
    {
        $result = \msmtpConfig(['APP_EMAIL_SENDER' => 'oor@example.edu', 'SMTP_USER' => 'u', 'SMTP_PASSWORD' => 'p']);
        $this->assertNull($result['config']);
        $this->assertSame(['SMTP_HOST is not set.'], $result['problems']);
    }

    public function testDefaultsToSubmissionPortWithStartTlsAndCertificateChecks(): void
    {
        $lines = $this->lines(self::BASE + ['SMTP_USER' => 'mailer@example.edu', 'SMTP_PASSWORD' => 'secret']);
        foreach (['host smtp.example.edu', 'port 587', 'tls on', 'tls_starttls on', 'tls_certcheck on', 'timeout 15',
                     'from oor@example.edu', 'domain example.edu', 'auth on', 'user "mailer@example.edu"', 'password "secret"'] as $expected) {
            $this->assertContains($expected, $lines);
        }
    }

    public function testPort465MeansTlsFromTheStart(): void
    {
        $lines = $this->lines(self::BASE + ['SMTP_PORT' => '465']);
        $this->assertContains('tls on', $lines);
        $this->assertContains('tls_starttls off', $lines);

        $lines = $this->lines(self::BASE + ['SMTP_TLS' => 'tls']);
        $this->assertContains('port 465', $lines, 'implicit TLS defaults to its usual port');

        $lines = $this->lines(self::BASE + ['SMTP_PORT' => '465', 'SMTP_TLS' => 'starttls']);
        $this->assertContains('tls_starttls on', $lines, 'an explicit choice wins over the port');
    }

    public function testRelayWithoutLogin(): void
    {
        $lines = $this->lines(self::BASE + ['SMTP_PORT' => '25', 'SMTP_TLS' => 'off']);
        $this->assertContains('tls off', $lines);
        $this->assertContains('auth off', $lines);
        $this->assertSame([], preg_grep('/^(user|password) /', $lines));
    }

    public function testPasswordIsNeverSentWithoutTls(): void
    {
        $this->assertRejected(self::BASE + ['SMTP_TLS' => 'off', 'SMTP_USER' => 'u', 'SMTP_PASSWORD' => 'p'], 'login over an unencrypted connection');
    }

    public function testAwkwardPasswordsAreKeptExactly(): void
    {
        $password = ' p@ss "w0rd" #1 \\ $x% ';
        $lines = $this->lines(self::BASE + ['SMTP_USER' => 'u', 'SMTP_PASSWORD' => $password]);
        $this->assertContains('password "' . $password . '"', $lines);
    }

    public function testValuesCannotAddSettingsOfTheirOwn(): void
    {
        foreach (["secret\nhost evil.example", "secret\r\ntls_certcheck off", "a\0b"] as $password) {
            $this->assertRejected(self::BASE + ['SMTP_USER' => 'u', 'SMTP_PASSWORD' => $password], 'control character in the password');
        }
        $this->assertRejected(self::BASE + ['SMTP_USER' => "u\ntls off", 'SMTP_PASSWORD' => 'p'], 'control character in the user');
        $this->assertRejected(['SMTP_HOST' => "smtp.example.edu\ntls_certcheck off", 'APP_EMAIL_SENDER' => 'oor@example.edu'], 'line break in the host');
        $this->assertRejected(['SMTP_HOST' => 'smtp.example.edu tls_certcheck off', 'APP_EMAIL_SENDER' => 'oor@example.edu'], 'space in the host');
        $this->assertRejected(self::BASE + ['SMTP_PORT' => "587\ntls off"], 'line break in the port');
    }

    public function testInvalidSettingsAreRejectedWithAReason(): void
    {
        $this->assertRejected(['SMTP_HOST' => 'smtp.example.edu'], 'no sender');
        $this->assertRejected(['SMTP_HOST' => 'smtp.example.edu', 'APP_EMAIL_SENDER' => 'not-an-address'], 'bad sender');
        $this->assertRejected(self::BASE + ['SMTP_PORT' => '0'], 'port 0');
        $this->assertRejected(self::BASE + ['SMTP_PORT' => '70000'], 'port too large');
        $this->assertRejected(self::BASE + ['SMTP_PORT' => 'smtp'], 'port not a number');
        $this->assertRejected(self::BASE + ['SMTP_TLS' => 'maybe'], 'unknown TLS mode');
        $this->assertRejected(self::BASE + ['SMTP_PASSWORD' => 'p'], 'password without a user');
    }

    public function testImageRoutesMailThroughMsmtpAndBootWritesItsConfig(): void
    {
        $root = dirname(__DIR__, 2);
        $dockerfile = file_get_contents("$root/Dockerfile.vercel");
        $this->assertMatchesRegularExpression('/apk add[^\n]*\bmsmtp\b/', $dockerfile);
        $this->assertStringContainsString('sendmail_path = "/usr/bin/msmtp -t -i"', $dockerfile);
        $this->assertStringContainsString('COPY docker/mail-config.php', $dockerfile);
        $boot = file_get_contents("$root/docker/generate-config.php");
        $this->assertStringContainsString('msmtpConfig(getenv())', $boot);
        $this->assertStringContainsString('chmod($msmtpPath, 0600)', $boot);
    }
}
