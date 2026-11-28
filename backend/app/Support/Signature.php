<?php

namespace App\Support;

/**
 * Request signing between NexusLMS and NexusDMZ (intent/32 "Security";
 * docs/api/intake.md). The signature is HMAC-SHA256, hex, over:
 *
 *   <timestamp>\n<nonce>\n<METHOD>\n<path>\n<body>
 *
 * sent as X-NexusDMZ-Key, X-NexusDMZ-Timestamp (unix seconds),
 * X-NexusDMZ-Nonce and X-NexusDMZ-Signature. The same code signs on the
 * NexusLMS side.
 */
final class Signature
{
    public const WINDOW_SECONDS = 300;

    public static function make(string $secret, string $timestamp, string $nonce, string $method, string $path, string $body): string
    {
        return hash_hmac('sha256', implode("\n", [$timestamp, $nonce, strtoupper($method), '/'.ltrim($path, '/'), $body]), $secret);
    }

    /** @return array<string, string> the headers for a request */
    public static function headers(string $keyId, string $secret, string $method, string $path, string $body): array
    {
        $timestamp = (string) time();
        $nonce = bin2hex(random_bytes(16));

        return [
            'X-NexusDMZ-Key' => $keyId,
            'X-NexusDMZ-Timestamp' => $timestamp,
            'X-NexusDMZ-Nonce' => $nonce,
            'X-NexusDMZ-Signature' => self::make($secret, $timestamp, $nonce, $method, $path, $body),
        ];
    }
}
