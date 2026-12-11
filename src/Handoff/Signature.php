<?php

namespace STS\ZipStream\Handoff;

class Signature
{
    public const TIMESTAMP_HEADER = 'X-Zipstream-Timestamp';

    public const SIGNATURE_HEADER = 'X-Zipstream-Signature';

    public const MAX_SKEW = 300;

    public static function sign(string $secret, int $timestamp, string $body): string
    {
        return hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    public static function verify(string $secret, ?string $timestamp, ?string $signature, string $body, ?int $now = null): bool
    {
        if ($timestamp === null || $signature === null || !ctype_digit($timestamp)) {
            return false;
        }

        if (abs(($now ?? time()) - (int) $timestamp) > self::MAX_SKEW) {
            return false;
        }

        return hash_equals(self::sign($secret, (int) $timestamp, $body), $signature);
    }

    public static function headers(string $secret, string $body): array
    {
        $timestamp = time();

        return [
            self::TIMESTAMP_HEADER => (string) $timestamp,
            self::SIGNATURE_HEADER => self::sign($secret, $timestamp, $body),
        ];
    }
}
