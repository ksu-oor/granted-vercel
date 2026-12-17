<?php
/**
 * Outgoing mail for the container deployment.
 *
 * The image has no mail server, so PHP's mail() cannot deliver anything on
 * its own. Instead the image points mail() at msmtp (see Dockerfile.vercel),
 * a small sendmail replacement that relays each message to the SMTP server
 * named by the SMTP_* environment variables. This file turns those variables
 * into msmtp's configuration; docker/generate-config.php writes the result
 * to /etc/msmtprc when the container starts.
 */

/**
 * Build the msmtp configuration from environment values.
 *
 * $env keys: SMTP_HOST, SMTP_PORT, SMTP_USER, SMTP_PASSWORD, SMTP_TLS,
 * APP_EMAIL_SENDER (missing and '' are the same).
 *
 * @return array{config: ?string, problems: string[]} config is null when
 *         mail can't be set up; problems says why, in words for the boot log
 */
function msmtpConfig(array $env): array
{
    $get = fn(string $name): string => trim((string)($env[$name] ?? ''));
    $problems = [];

    $host = $get('SMTP_HOST');
    if ($host === '') {
        return ['config' => null, 'problems' => ['SMTP_HOST is not set.']];
    }
    if (!preg_match('/^([A-Za-z0-9.-]+|\[[0-9A-Fa-f:.]+\])$/', $host)) {
        $problems[] = 'SMTP_HOST is not a host name.';
    }

    $tls = strtolower($get('SMTP_TLS'));
    if (!in_array($tls, ['', 'starttls', 'tls', 'off'], true)) {
        $problems[] = 'SMTP_TLS must be starttls, tls or off.';
    }
    $port = $get('SMTP_PORT');
    if ($port === '') {
        $port = $tls === 'tls' ? '465' : '587';
    }
    if (!ctype_digit($port) || (int)$port < 1 || (int)$port > 65535) {
        $problems[] = 'SMTP_PORT is not a port number.';
    }
    if ($tls === '') {
        // 465 is TLS from the first byte; everything else upgrades with STARTTLS.
        $tls = $port === '465' ? 'tls' : 'starttls';
    }

    // The envelope sender. The app puts the same address in the From header.
    $sender = $get('APP_EMAIL_SENDER');
    if (!filter_var($sender, FILTER_VALIDATE_EMAIL)) {
        $problems[] = 'APP_EMAIL_SENDER must be the email address messages are sent from.';
    }

    $user = $get('SMTP_USER');
    // Not trimmed: a password may begin or end with a space.
    $password = (string)($env['SMTP_PASSWORD'] ?? '');
    foreach (['SMTP_USER' => $user, 'SMTP_PASSWORD' => $password] as $name => $value) {
        // One setting per line in msmtprc, so a line break (or other control
        // character) in a value would start a setting of its own.
        if (preg_match('/[\x00-\x1f\x7f]/', $value)) {
            $problems[] = "$name contains a control character.";
        }
    }
    if ($user === '' && $password !== '') {
        $problems[] = 'SMTP_PASSWORD is set but SMTP_USER is not.';
    }
    if ($user !== '' && $tls === 'off') {
        $problems[] = 'SMTP_TLS=off cannot be combined with SMTP_USER: the password would cross the network unencrypted.';
    }

    if ($problems) {
        return ['config' => null, 'problems' => $problems];
    }

    // msmtp takes a quoted value literally up to the closing quote at the end
    // of the line, so any character except a line break is safe inside one.
    $quote = fn(string $value): string => '"' . $value . '"';
    $lines = [
        '# Written at container start from the SMTP_* environment variables',
        '# (docker/mail-config.php). Changes made here are lost on restart.',
        'defaults',
        // Never wait on a mail server for longer than a web request can last.
        'timeout 15',
        'tls ' . ($tls === 'off' ? 'off' : 'on'),
        'tls_starttls ' . ($tls === 'starttls' ? 'on' : 'off'),
        // The server's certificate must be valid for SMTP_HOST.
        'tls_certcheck on',
        'tls_trust_file system',
        // PHP's mail() adds neither of these headers.
        'set_date_header auto',
        'set_msgid_header auto',
        '',
        'account default',
        'host ' . $host,
        'port ' . (int)$port,
        'from ' . $sender,
        // Name used to greet the server and in generated Message-IDs.
        'domain ' . substr($sender, strrpos($sender, '@') + 1),
    ];
    if ($user !== '') {
        $lines[] = 'auth on';
        $lines[] = 'user ' . $quote($user);
        $lines[] = 'password ' . $quote($password);
    } else {
        $lines[] = 'auth off';
    }

    return ['config' => implode("\n", $lines) . "\n", 'problems' => []];
}
