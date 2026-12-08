<?php

namespace App\Pixelforge;

/**
 * Verifies "Pixelforge-Signature: t=<unix>,v1=<hex>":
 * HMAC-SHA256 of "<t>.<raw body>" with the whsec_ secret.
 */
final class WebhookSignature
{
    public const TOLERANCE_SECONDS = 300;

    public function __construct(private readonly string $secret) {}

    public function isValid(?string $header, string $payload): bool
    {
        if ($header === null || $this->secret === '') {
            return false; // no secret configured = accept nothing
        }

        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');

            if ($key === 't' && ctype_digit($value)) {
                $timestamp = (int) $value;
            } elseif ($key === 'v1') {
                $signatures[] = $value;
            }
        }

        if ($timestamp === null || $signatures === []) {
            return false;
        }

        // Replay protection: a captured request stops working after 5 minutes.
        if (abs(now()->getTimestamp() - $timestamp) > self::TOLERANCE_SECONDS) {
            return false;
        }

        $expected = hash_hmac('sha256', "{$timestamp}.{$payload}", $this->secret);

        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) { // constant time
                return true;
            }
        }

        return false;
    }
}
