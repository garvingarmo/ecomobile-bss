<?php

namespace App\Channels;

/**
 * How a channel signs a request to the BSS API. The portal uses the same recipe.
 *
 * Headers:
 *   X-Key-Id:    the channel's key ID
 *   X-Timestamp: Unix time in seconds (must be within 5 minutes of the BSS clock)
 *   X-Signature: hex HMAC-SHA256 of the string below, with the channel's secret
 *
 * String to sign (lines joined by "\n"):
 *   timestamp
 *   HTTP method in capitals
 *   path with query, e.g. /api/v1/ping?x=1
 *   hex SHA-256 of the raw body ("" for no body)
 */
final class Signature
{
    public const WINDOW_SECONDS = 300;

    public static function make(string $secret, string $timestamp, string $method, string $pathWithQuery, string $body): string
    {
        $toSign = implode("\n", [$timestamp, strtoupper($method), $pathWithQuery, hash('sha256', $body)]);

        return hash_hmac('sha256', $toSign, $secret);
    }
}
