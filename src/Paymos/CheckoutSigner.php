<?php

declare(strict_types=1);

namespace Paymos\ConcreteCms;

defined('C5_EXECUTE') or die('Access Denied.');

use JsonException;
use RuntimeException;

/**
 * Computes and verifies server-side HMAC-SHA256 signatures for Paymos
 * checkout button parameters so visitors cannot tamper with hidden inputs
 * (amount, currency, order_id, network, description) before invoice creation.
 */
final class CheckoutSigner
{
    public const DOMAIN_PREFIX = 'paymos-concretecms-checkout-v1|';

    public const MAX_DESCRIPTION_LENGTH = 200;

    public const MAX_ORDER_ID_LENGTH = 128;

    private const SIGNED_KEYS = ['amount', 'currency', 'order_id', 'network', 'description'];

    public static function isValidUtf8(string $value): bool
    {
        return $value === '' || preg_match('//u', $value) === 1;
    }

    public static function stripLineBreaks(string $value): string
    {
        $cleaned = preg_replace('/[\r\n]+/', ' ', $value);
        return trim(is_string($cleaned) ? $cleaned : $value);
    }

    public static function truncateUtf8(string $value, int $maxLength): string
    {
        if (!self::isValidUtf8($value)) {
            throw new RuntimeException('Checkout input contains invalid UTF-8 bytes.');
        }

        return function_exists('mb_substr')
            ? mb_substr($value, 0, $maxLength, 'UTF-8')
            : substr($value, 0, $maxLength);
    }

    /**
     * Validate UTF-8 strictly BEFORE line-break normalization and truncation,
     * normalize currency/network casing, clear network for fiat currencies,
     * and enforce canonical field length bounds.
     *
     * @param array<string, mixed> $rawFields
     * @return array{amount:string, currency:string, order_id:string, network:string, description:string}
     */
    public static function prepareFields(array $rawFields): array
    {
        $extracted = [];
        foreach (self::SIGNED_KEYS as $key) {
            if (!array_key_exists($key, $rawFields) || $rawFields[$key] === null) {
                $extracted[$key] = '';
                continue;
            }
            if (!is_string($rawFields[$key])) {
                throw new RuntimeException("Checkout field '{$key}' must be a string.");
            }
            if (!self::isValidUtf8($rawFields[$key])) {
                throw new RuntimeException("Checkout field '{$key}' contains invalid UTF-8 bytes.");
            }
            $extracted[$key] = self::stripLineBreaks($rawFields[$key]);
        }

        $currency = strtoupper($extracted['currency']);
        $network = strtoupper($extracted['network']);
        if (!PaymosClient::isCryptoCurrency($currency)) {
            $network = '';
        }

        return [
            'amount' => $extracted['amount'],
            'currency' => $currency,
            'order_id' => self::truncateUtf8($extracted['order_id'], self::MAX_ORDER_ID_LENGTH),
            'network' => $network,
            'description' => self::truncateUtf8($extracted['description'], self::MAX_DESCRIPTION_LENGTH),
        ];
    }

    /**
     * Canonicalize checkout fields into a deterministic, domain-separated JSON string.
     * Validates UTF-8 strictly on all fields before encoding.
     *
     * @param array<string, mixed> $fields
     */
    public static function canonicalPayload(array $fields): string
    {
        $normalized = [];
        foreach (self::SIGNED_KEYS as $key) {
            if (!array_key_exists($key, $fields) || $fields[$key] === null) {
                $normalized[$key] = '';
                continue;
            }
            if (!is_string($fields[$key])) {
                throw new RuntimeException("Checkout field '{$key}' must be a string.");
            }
            if (!self::isValidUtf8($fields[$key])) {
                throw new RuntimeException("Checkout field '{$key}' contains invalid UTF-8 bytes.");
            }
            $normalized[$key] = $fields[$key];
        }

        return self::DOMAIN_PREFIX . json_encode(
            $normalized,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );
    }

    /**
     * Sign checkout fields using the server-side API secret.
     * Fails closed on empty secret or malformed UTF-8.
     *
     * @param array<string, mixed> $fields
     */
    public static function sign(array $fields, string $secret): string
    {
        $cleanSecret = trim($secret);
        if ($cleanSecret === '') {
            throw new RuntimeException('Paymos api_secret must be configured to sign checkout buttons.');
        }

        return hash_hmac('sha256', self::canonicalPayload($fields), $cleanSecret);
    }

    /**
     * Verify a checkout button signature in constant time. Fails closed on
     * empty secret, missing/malformed signature, malformed UTF-8, non-string fields,
     * or any parameter mismatch.
     *
     * @param array<string, mixed> $fields
     */
    public static function verify(array $fields, string $signature, string $secret): bool
    {
        $cleanSecret = trim($secret);
        $cleanSig = strtolower(trim($signature));

        if ($cleanSecret === '' || preg_match('/\A[a-f0-9]{64}\z/', $cleanSig) !== 1) {
            return false;
        }

        try {
            $canonical = self::canonicalPayload($fields);
        } catch (JsonException | RuntimeException $e) {
            return false;
        }

        $expected = hash_hmac('sha256', $canonical, $cleanSecret);
        return hash_equals($expected, $cleanSig);
    }
}
