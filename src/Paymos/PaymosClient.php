<?php

declare(strict_types=1);

namespace Paymos\ConcreteCms;

defined('C5_EXECUTE') or die('Access Denied.');

use RuntimeException;

/**
 * HTTP client for the Paymos Merchant API (https://api.paymos.io).
 *
 * Uses canonical Paymos HMAC-SHA256 request signing:
 *   Authorization: HMAC-SHA256 {api_key}:{base64_hmac_sha256}
 *   X-Request-Timestamp: {unix_seconds}
 * Sandbox (pk_test_*) and Production (pk_live_*) share https://api.paymos.io.
 */
final class PaymosClient
{
    public const PLUGIN_VERSION = '1.0.2';

    public const DEFAULT_BASE_URL = 'https://api.paymos.io';

    public const ALLOWED_CHECKOUT_HOSTS = [
        'checkout.paymos.io',
        'pay.paymos.io',
    ];

    public const USER_AGENT = 'paymos-concretecms/' . self::PLUGIN_VERSION;

    /**
     * 13 mainnet networks supported for deposits.
     * NEAR and SUI are deposit-only (withdrawals support 11 networks).
     */
    public const SUPPORTED_NETWORKS = [
        'TRC20', 'ERC20', 'BEP20', 'POLYGON', 'ARBITRUM',
        'OPTIMISM', 'BASE', 'TON', 'AVAX', 'SOL', 'NEAR', 'SUI', 'PLASMA',
    ];

    /**
     * 11 mainnet networks supported for merchant withdrawals (NEAR and SUI are deposit-only).
     */
    public const SUPPORTED_WITHDRAWAL_NETWORKS = [
        'TRC20', 'ERC20', 'BEP20', 'POLYGON', 'ARBITRUM',
        'OPTIMISM', 'BASE', 'TON', 'AVAX', 'SOL', 'PLASMA',
    ];

    /**
     * 5 supported crypto assets: 4 stablecoins (USDT, USDC, USD1, DAI) and gold-backed XAUT.
     */
    public const SUPPORTED_CRYPTO_CURRENCIES = [
        'USDT', 'USDC', 'USD1', 'DAI', 'XAUT',
    ];

    /**
     * 45 supported fiat currencies (ISO-4217 codes matching Paymos Merchant API).
     */
    public const SUPPORTED_FIAT_CURRENCIES = [
        'USD', 'EUR', 'GBP', 'CHF', 'CAD', 'AUD', 'NZD', 'JPY',
        'PLN', 'CZK', 'DKK', 'SEK', 'NOK', 'HUF',
        'RUB', 'UAH', 'GEL',
        'CNY', 'HKD', 'KRW', 'INR', 'IDR', 'MYR', 'PHP', 'THB', 'VND', 'PKR', 'SGD',
        'BRL', 'MXN', 'ARS', 'CLP',
        'TRY', 'AED', 'ILS', 'NGN', 'ZAR',
        'BDT', 'BHD', 'BMD', 'KWD', 'LKR', 'MMK', 'SAR', 'TWD',
    ];

    private string $apiKey;
    private string $apiSecret;
    private string $projectId;
    private string $baseUrl;
    private int $timeoutSeconds;
    /** @var callable|null */
    private $transport;

    /**
     * @param callable|null $transport Optional test transport: fn(string $method, string $url, list<string> $headers, ?string $body): array{status:int, body:string}
     */
    public function __construct(
        string $apiKey,
        string $apiSecret,
        string $projectId,
        int $timeoutSeconds = 15,
        ?callable $transport = null,
        ?string $baseUrlOverride = null
    ) {
        if (preg_match('/[\r\n\0]/', $apiKey) === 1) {
            throw new RuntimeException('Paymos apiKey contains invalid control characters.');
        }

        $this->apiKey = trim($apiKey);
        $this->apiSecret = trim($apiSecret);
        $this->projectId = trim($projectId);
        $this->timeoutSeconds = max(5, min(60, $timeoutSeconds));
        $this->transport = $transport;
        $this->baseUrl = ($baseUrlOverride !== null && $baseUrlOverride !== '')
            ? self::validateBaseUrl($baseUrlOverride)
            : self::DEFAULT_BASE_URL;
    }

    public function getBaseUrl(): string
    {
        return $this->baseUrl;
    }

    public static function isCryptoCurrency(string $currency): bool
    {
        return in_array(strtoupper(trim($currency)), self::SUPPORTED_CRYPTO_CURRENCIES, true);
    }

    public static function isFiatCurrency(string $currency): bool
    {
        return in_array(strtoupper(trim($currency)), self::SUPPORTED_FIAT_CURRENCIES, true);
    }

    public static function isSupportedCurrency(string $currency): bool
    {
        return self::isCryptoCurrency($currency) || self::isFiatCurrency($currency);
    }

    public static function isSupportedNetwork(string $network): bool
    {
        return in_array(strtoupper(trim($network)), self::SUPPORTED_NETWORKS, true);
    }

    /**
     * Validate a strictly positive finite decimal amount (1..20 integer digits, 0..18 fractional digits).
     */
    public static function isValidAmount(string $amount): bool
    {
        $trimmed = trim($amount);
        if (!preg_match('/\A\d{1,20}(?:\.\d{1,18})?\z/', $trimmed)) {
            return false;
        }
        if (!preg_match('/[1-9]/', $trimmed)) {
            return false;
        }
        $asFloat = (float) $trimmed;
        return is_finite($asFloat) && $asFloat > 0.0;
    }

    /**
     * Build a canonical RFC 3986 query string with sorted keys and sorted repeated values.
     * Returns empty string when no parameters are present, otherwise starts with '?'.
     *
     * @param array<string, string|int|float|list<string|int|float>> $params
     */
    public static function buildQuery(array $params): string
    {
        if ($params === []) {
            return '';
        }

        ksort($params, SORT_STRING);
        $pairs = [];

        foreach ($params as $key => $value) {
            $encodedKey = rawurlencode((string) $key);
            if (is_array($value)) {
                $stringValues = array_map(static fn ($v): string => (string) $v, $value);
                sort($stringValues, SORT_STRING);
                foreach ($stringValues as $item) {
                    $pairs[] = $encodedKey . '=' . rawurlencode($item);
                }
            } else {
                $pairs[] = $encodedKey . '=' . rawurlencode((string) $value);
            }
        }

        return $pairs === [] ? '' : '?' . implode('&', $pairs);
    }

    public static function stringToSign(
        string $timestamp,
        string $method,
        string $path,
        string $query = '',
        string $body = ''
    ): string {
        $bodyHash = $body === '' ? '' : hash('sha256', $body);
        return $timestamp . "\n" . strtoupper($method) . "\n" . $path . "\n" . $query . "\n" . $bodyHash;
    }

    public static function authorizationHeader(
        string $apiKey,
        string $apiSecret,
        string $timestamp,
        string $method,
        string $path,
        string $query = '',
        string $body = ''
    ): string {
        if (preg_match('/[\r\n\0]/', $apiKey) === 1) {
            throw new RuntimeException('Paymos apiKey contains invalid control characters.');
        }

        $stringToSign = self::stringToSign($timestamp, $method, $path, $query, $body);
        $signature = base64_encode(hash_hmac('sha256', $stringToSign, $apiSecret, true));
        return "HMAC-SHA256 {$apiKey}:{$signature}";
    }

    /**
     * Create a hosted Paymos checkout invoice via POST /v1/invoices.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function createInvoice(array $params): array
    {
        if ($this->apiKey === '' || $this->apiSecret === '' || $this->projectId === '') {
            throw new RuntimeException('Paymos apiKey, apiSecret, and projectId must be configured.');
        }

        $amount = trim((string) ($params['amount'] ?? ''));
        if (!self::isValidAmount($amount)) {
            throw new RuntimeException('Invoice amount must be a positive decimal string (1-20 integer digits, 0-18 fractional digits).');
        }

        $currency = strtoupper(trim((string) ($params['currency'] ?? 'USD')));
        if (!self::isSupportedCurrency($currency)) {
            throw new RuntimeException("Unsupported currency: {$currency}");
        }

        $externalOrderId = trim((string) ($params['external_order_id'] ?? $params['externalOrderId'] ?? ''));
        $orderIdLen = function_exists('mb_strlen') ? mb_strlen($externalOrderId, 'UTF-8') : strlen($externalOrderId);
        if ($externalOrderId === '' || $orderIdLen > 128) {
            throw new RuntimeException('external_order_id is required (1-128 chars).');
        }

        $payload = [
            'project_id' => $this->projectId,
            'amount' => $amount,
            'currency' => $currency,
            'external_order_id' => $externalOrderId,
        ];

        // Fiat invoices never include a blockchain network; only supported crypto assets may specify one.
        if (
            self::isCryptoCurrency($currency)
            && isset($params['network'])
            && is_string($params['network'])
            && trim($params['network']) !== ''
        ) {
            $net = strtoupper(trim($params['network']));
            if (!self::isSupportedNetwork($net)) {
                throw new RuntimeException("Unsupported Paymos network: {$net}");
            }
            $payload['network'] = $net;
        }

        if (isset($params['client_id']) && is_string($params['client_id']) && trim($params['client_id']) !== '') {
            $cid = trim($params['client_id']);
            $payload['client_id'] = function_exists('mb_substr') ? mb_substr($cid, 0, 200, 'UTF-8') : substr($cid, 0, 200);
        }

        if (isset($params['customer_fee_percent']) && is_numeric($params['customer_fee_percent'])) {
            $feePct = (int) $params['customer_fee_percent'];
            if ($feePct < 0 || $feePct > 100) {
                throw new RuntimeException('customer_fee_percent must be between 0 and 100.');
            }
            $payload['customer_fee_percent'] = $feePct;
        }

        if (isset($params['products']) && is_array($params['products']) && $params['products'] !== []) {
            $payload['products'] = array_values($params['products']);
        }

        return $this->request('POST', '/v1/invoices', $payload);
    }

    /**
     * Fetch an invoice by ID via GET /v1/invoices/{id}.
     *
     * @return array<string, mixed>
     */
    public function getInvoice(string $invoiceId): array
    {
        if ($this->apiKey === '' || $this->apiSecret === '') {
            throw new RuntimeException('Paymos apiKey and apiSecret must be configured.');
        }

        $clean = trim($invoiceId);
        if (!preg_match('/\A[a-zA-Z0-9_-]{4,128}\z/', $clean)) {
            throw new RuntimeException('Invalid invoice ID format.');
        }

        return $this->request('GET', '/v1/invoices/' . rawurlencode($clean), null);
    }

    /**
     * Validate that a URL uses strictly https:// with a non-empty host,
     * no embedded credentials, and no control characters or whitespace.
     */
    public static function isValidHttpsUrl(string $url): bool
    {
        if ($url === '' || preg_match('/[\x00-\x1F\x7F\s]/', $url) === 1) {
            return false;
        }

        $parsed = parse_url($url);
        if (!is_array($parsed)) {
            return false;
        }

        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        $host = (string) ($parsed['host'] ?? '');
        if ($scheme !== 'https' || $host === '') {
            return false;
        }

        if (isset($parsed['user']) || isset($parsed['pass'])) {
            return false;
        }

        return filter_var($url, FILTER_VALIDATE_URL) !== false;
    }

    /**
     * Validate that a hosted checkout payment_url uses strictly https://, targets an
     * allowlisted Paymos checkout host (checkout.paymos.io or pay.paymos.io), has no
     * userinfo, no non-443 port, no backslashes, and no control characters or whitespace.
     */
    public static function isAllowedPaymentUrl(string $url): bool
    {
        if (!self::isValidHttpsUrl($url) || str_contains($url, '\\')) {
            return false;
        }

        if (preg_match('/\Ahttps:\/\/([A-Za-z0-9.-]+)(?::(443))?(?:\/|\?|#|\z)/i', $url, $matches) !== 1) {
            return false;
        }

        $parsed = parse_url($url);
        if (!is_array($parsed) || isset($parsed['user']) || isset($parsed['pass'])) {
            return false;
        }
        if (isset($parsed['port']) && (int) $parsed['port'] !== 443) {
            return false;
        }

        $host = strtolower($matches[1]);
        $parsedHost = strtolower((string) ($parsed['host'] ?? ''));
        if ($host !== $parsedHost) {
            return false;
        }

        return in_array($host, self::ALLOWED_CHECKOUT_HOSTS, true);
    }

    /**
     * Validate a base URL override: strictly HTTPS, public FQDN, no query/fragment,
     * rejecting cleartext http://, raw IP literals, localhost, and internal hostnames (SSRF guard).
     */
    public static function validateBaseUrl(string $url): string
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $url) === 1) {
            throw new RuntimeException('Paymos base_url must not contain control characters.');
        }

        $trimmed = rtrim(trim($url), '/');
        if (!self::isValidHttpsUrl($trimmed)) {
            throw new RuntimeException('Paymos base_url must be a valid https:// URL.');
        }

        $parsed = parse_url($trimmed);
        if (!is_array($parsed) || isset($parsed['query']) || isset($parsed['fragment'])) {
            throw new RuntimeException('Paymos base_url must not contain a query string or fragment.');
        }

        $path = (string) ($parsed['path'] ?? '');
        if ($path !== '' && $path !== '/') {
            throw new RuntimeException('Paymos base_url must not contain a path prefix.');
        }

        $rawHost = strtolower((string) ($parsed['host'] ?? ''));
        if (str_ends_with($rawHost, '.')) {
            throw new RuntimeException('Paymos base_url host must not end with a trailing dot.');
        }

        $bareHost = trim($rawHost, '[]');

        if (filter_var($bareHost, FILTER_VALIDATE_IP) !== false) {
            throw new RuntimeException('Paymos base_url must use a public hostname, not an IP address.');
        }

        if (!preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\z/', $bareHost)) {
            throw new RuntimeException('Paymos base_url must use a valid public domain name.');
        }

        $blockedSuffixes = ['.localhost', '.local', '.internal', '.localdomain', '.home.arpa'];
        foreach ($blockedSuffixes as $suffix) {
            if (str_ends_with($bareHost, $suffix)) {
                throw new RuntimeException('Paymos base_url cannot target local or internal hosts.');
            }
        }

        if ($bareHost === 'localhost' || $bareHost === 'metadata.google.internal') {
            throw new RuntimeException('Paymos base_url cannot target local or internal hosts.');
        }

        return $trimmed;
    }

    /**
     * @param array<string, mixed>|null $payload
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, ?array $payload, string $query = ''): array
    {
        $url = $this->baseUrl . $path . $query;
        $body = $payload !== null ? json_encode($payload, JSON_THROW_ON_ERROR) : '';
        $timestamp = (string) time();
        $authHeader = self::authorizationHeader($this->apiKey, $this->apiSecret, $timestamp, $method, $path, $query, $body);

        $headers = [
            'Authorization: ' . $authHeader,
            'X-Request-Timestamp: ' . $timestamp,
            'Accept: application/json',
            'User-Agent: ' . self::USER_AGENT,
        ];
        if ($body !== '') {
            $headers[] = 'Content-Type: application/json';
        }

        if ($this->transport !== null) {
            $res = ($this->transport)($method, $url, $headers, $body === '' ? null : $body);
        } else {
            $res = $this->curlRequest($method, $url, $headers, $body === '' ? null : $body);
        }

        $status = (int) ($res['status'] ?? 0);
        $rawBody = (string) ($res['body'] ?? '');
        $decoded = $rawBody !== '' ? json_decode($rawBody, true) : null;

        if ($status < 200 || $status >= 300) {
            $detail = is_array($decoded)
                ? (string) ($decoded['detail'] ?? $decoded['message'] ?? $decoded['title'] ?? 'API request failed')
                : 'API request failed';
            throw new RuntimeException("Paymos API HTTP {$status}: {$detail}");
        }

        if (!is_array($decoded)) {
            throw new RuntimeException('Paymos API returned invalid JSON.');
        }

        return $decoded;
    }

    /**
     * @param list<string> $headers
     * @return array{status:int, body:string}
     */
    private function curlRequest(string $method, string $url, array $headers, ?string $body): array
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('PHP cURL extension is required by paymos_payments.');
        }

        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Failed to initialize cURL.');
        }

        $opts = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => min(10, $this->timeoutSeconds),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $opts[CURLOPT_PROTOCOLS_STR] = 'https';
        } else {
            $opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
        }
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }

        curl_setopt_array($ch, $opts);
        $response = curl_exec($ch);
        $err = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($response === false) {
            throw new RuntimeException('Paymos HTTP transport error: ' . $err);
        }

        return ['status' => $status, 'body' => (string) $response];
    }
}
