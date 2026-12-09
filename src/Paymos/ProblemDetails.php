<?php

declare(strict_types=1);

namespace Paymos\ConcreteCms;

defined('C5_EXECUTE') or die('Access Denied.');

/**
 * Builds canonical Paymos RFC 9457 Problem Details HTTP error payloads and
 * headers, and sanitizes/redacts server-side log messages.
 */
final class ProblemDetails
{
    public const CONTENT_TYPE = 'application/problem+json; charset=utf-8';

    public const DOCS_BASE_URI = 'https://paymos.io/docs/errors/codes#';

    private const MAX_LOG_MESSAGE_LENGTH = 500;

    /** @var array<int, string> */
    private const STATUS_TITLES = [
        400 => 'Bad Request',
        401 => 'Unauthorized',
        403 => 'Forbidden',
        405 => 'Method Not Allowed',
        413 => 'Payload Too Large',
        500 => 'Internal Server Error',
        502 => 'Bad Gateway',
    ];

    /**
     * @return array{type:string, title:string, status:int, detail:string, code:string}
     */
    public static function body(int $status, string $code, string $detail, ?string $title = null): array
    {
        return [
            'type' => self::DOCS_BASE_URI . $code,
            'title' => $title ?? (self::STATUS_TITLES[$status] ?? 'Internal Server Error'),
            'status' => $status,
            'detail' => $detail,
            'code' => $code,
        ];
    }

    /**
     * @param array<string, string> $extraHeaders
     * @return array<string, string>
     */
    public static function headers(array $extraHeaders = []): array
    {
        return array_merge([
            'Content-Type' => self::CONTENT_TYPE,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store',
        ], $extraHeaders);
    }

    /**
     * Sanitize control characters and redact sensitive secrets/signatures before
     * writing error messages to server-side application logs.
     *
     * @param list<string> $knownSecrets
     */
    public static function redactForLog(string $message, array $knownSecrets = []): string
    {
        $sanitized = preg_replace('/[\r\n\0]+/', ' ', $message);
        $sanitized = is_string($sanitized) ? $sanitized : '';

        foreach ($knownSecrets as $secret) {
            $trimmed = trim($secret);
            if ($trimmed !== '') {
                $sanitized = str_replace($trimmed, '[REDACTED]', $sanitized);
            }
        }

        $sanitized = (string) preg_replace(
            '/(?:sk_live_|sk_test_|whsec_)[A-Za-z0-9._-]+/',
            '[REDACTED]',
            $sanitized
        );
        $sanitized = (string) preg_replace(
            '/\bHMAC-SHA256\s+[^\s,;"\']+/i',
            'HMAC-SHA256 [REDACTED]',
            $sanitized
        );

        $sanitized = trim($sanitized);
        if (strlen($sanitized) > self::MAX_LOG_MESSAGE_LENGTH) {
            $sanitized = substr($sanitized, 0, self::MAX_LOG_MESSAGE_LENGTH) . '...';
        }

        return $sanitized;
    }
}
