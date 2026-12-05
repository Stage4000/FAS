<?php
declare(strict_types=1);

/** Shared settings for this contact form only. The override is outside httpdocs. */
function fas_contact_turnstile_settings(array $siteConfig): array
{
    $legacy = $siteConfig['turnstile'] ?? [];
    $path = dirname(__DIR__, 2) . '/fas-private/contact-turnstile.json';
    if (is_file($path)) {
        $raw = @file_get_contents($path);
        $values = is_string($raw) ? json_decode($raw, true) : null;
        return [
            'enabled'=>true,
            'site_key'=>is_array($values) && is_string($values['site_key'] ?? null) ? $values['site_key'] : '',
            'secret_key'=>is_array($values) && is_string($values['secret_key'] ?? null) ? $values['secret_key'] : '',
        ];
    }
    return [
        'enabled'=>!empty($legacy['enabled']),
        'site_key'=>is_string($legacy['site_key'] ?? null) ? $legacy['site_key'] : '',
        'secret_key'=>is_string($legacy['secret_key'] ?? null) ? $legacy['secret_key'] : '',
    ];
}

function fas_contact_turnstile_accepts(mixed $response): bool
{
    return is_array($response) && ($response['success'] ?? null) === true
        && ($response['action'] ?? null) === 'contact'
        && in_array($response['hostname'] ?? null, ['flipandstrip.com', 'www.flipandstrip.com'], true);
}

/** Never sends mail; returns a status for the owning contact handler. */
function fas_contact_turnstile_status(array $settings, mixed $token, ?callable $transport = null): int
{
    if (empty($settings['enabled'])) return 200;
    if ($settings['site_key'] === '' || $settings['secret_key'] === '') return 503;
    if (!is_string($token) || $token === '' || strlen($token) > 2048) return 400;
    try {
        $response = $transport === null
            ? fas_contact_turnstile_call($settings['secret_key'], $token)
            : $transport($settings['secret_key'], $token);
    } catch (Throwable) {
        return 503;
    }
    if (!is_array($response) || !is_bool($response['success'] ?? null)) return 503;
    return fas_contact_turnstile_accepts($response) ? 200 : 403;
}

function fas_contact_turnstile_call(string $secret, string $token): ?array
{
    $curl = curl_init('https://challenges.cloudflare.com/turnstile/v0/siteverify');
    if ($curl === false) return null;
    try {
        curl_setopt_array($curl,[
            CURLOPT_POST=>true, CURLOPT_RETURNTRANSFER=>true, CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_POSTFIELDS=>http_build_query(['secret'=>$secret,'response'=>$token]),
            CURLOPT_CONNECTTIMEOUT=>3, CURLOPT_TIMEOUT=>6, CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
        ]);
        $body=curl_exec($curl);
        return curl_getinfo($curl,CURLINFO_HTTP_CODE)===200 && is_string($body) ? json_decode($body,true) : null;
    } finally {
        curl_close($curl);
    }
}


/** Destination selection is independent of other storefront email settings. */
function fas_contact_recipient(): ?string
{
    $path = dirname(__DIR__, 2) . '/fas-private/contact-turnstile.json';
    $raw = is_file($path) ? @file_get_contents($path) : false;
    $settings = is_string($raw) ? json_decode($raw, true) : null;
    $recipient = is_array($settings) ? ($settings['recipient'] ?? null) : null;
    return in_array($recipient, ['support@flipandstrip.com', 'paul@flipandstrip.com'], true) ? $recipient : null;
}
