<?php

namespace App\Services\Youpi;

class YoupiWebhookVerifier
{
    /**
     * HMAC-SHA256 over the raw body. Header form: sha256=<64 hex chars>.
     */
    public static function matches(string $rawBody, ?string $header, string $secret): bool
    {
        $header = trim((string) $header);
        if ($secret === '' || $header === '') {
            return false;
        }
        if (! preg_match('/^sha256=([a-fA-F0-9]{64})$/i', $header, $matches)) {
            return false;
        }

        $expected = hash_hmac('sha256', $rawBody, $secret);

        return hash_equals($expected, strtolower($matches[1]));
    }
}
