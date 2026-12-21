<?php
/**
 * Whether the container should believe the X-Forwarded-For header.
 *
 * Login and password-reset limits are counted per client address. Behind a
 * proxy that address has to come from X-Forwarded-For, because every request
 * reaches PHP from the proxy. But a client that connects directly can put
 * anything in that header, so believing it without a proxy in front lets a
 * visitor pick a new address for every attempt and never reach a limit.
 *
 * The image therefore does not trust the header on its own. It is trusted
 * when the operator says so, or when the container is running on Vercel,
 * whose proxy overwrites the header with the visitor's address.
 */

/**
 * Decide from environment values.
 *
 * $env keys: APP_TRUST_PROXY, VERCEL (missing and '' are the same).
 *
 * @return array{trust: bool, reason: string} reason is a sentence for the
 *         boot log
 */
function proxyTrust(array $env): array
{
    $explicit = trim((string)($env['APP_TRUST_PROXY'] ?? ''));
    if ($explicit !== '') {
        $trust = filter_var($explicit, FILTER_VALIDATE_BOOLEAN);
        return [
            'trust' => $trust,
            'reason' => $trust
                ? 'Client addresses for login limits are read from X-Forwarded-For (APP_TRUST_PROXY is on). This is only safe if every request reaches the container through a proxy that sets that header itself.'
                : 'Client addresses for login limits are taken from the connection (APP_TRUST_PROXY is off). If a proxy is in front of the container, all visitors share one limit.',
        ];
    }
    if (trim((string)($env['VERCEL'] ?? '')) === '1') {
        return [
            'trust' => true,
            'reason' => 'Client addresses for login limits are read from X-Forwarded-For (running on Vercel, whose proxy sets it).',
        ];
    }
    return [
        'trust' => false,
        'reason' => 'Client addresses for login limits are taken from the connection: APP_TRUST_PROXY is not set and this does not look like Vercel. If the container is behind Vercel or another proxy that sets X-Forwarded-For, set APP_TRUST_PROXY=1, or all visitors will share one limit.',
    ];
}
