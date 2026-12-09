<?php

declare(strict_types=1);

namespace Paymos\ConcreteCms;

defined('C5_EXECUTE') or die('Access Denied.');

use Throwable;

/**
 * Testable checkout request service backing /paymos/checkout (POST-only).
 *
 * Enforces POST-only (405 + Allow: POST), Concrete CSRF token validation (403),
 * constant-time HMAC-SHA256 button parameter verification (403 before API call),
 * canonical amount/currency/network validation (400), and HTTPS-only redirects (502 on invalid URL).
 */
final class CheckoutHandler
{
    public const CSRF_ACTION = 'paymos_checkout';

    /** @var callable(): PaymosClient */
    private $clientFactory;

    private string $apiSecret;

    /** @var callable(string, string): bool */
    private $csrfValidator;

    /** @var callable(string, string): void|null */
    private $logger;

    /**
     * @param callable(): PaymosClient $clientFactory
     * @param callable(string, string): bool $csrfValidator
     * @param callable(string, string): void|null $logger
     */
    public function __construct(
        callable $clientFactory,
        string $apiSecret,
        callable $csrfValidator,
        ?callable $logger = null
    ) {
        $this->clientFactory = $clientFactory;
        $this->apiSecret = trim($apiSecret);
        $this->csrfValidator = $csrfValidator;
        $this->logger = $logger;
    }

    /**
     * @param array<string, mixed> $postParams
     * @return array{type:'redirect', status:int, location:string, headers:array<string, string>}|array{type:'json', status:int, body:array<string, mixed>, headers:array<string, string>}
     */
    public function handle(string $method, array $postParams): array
    {
        if (strtoupper($method) !== 'POST') {
            return $this->jsonError(405, 'Method not allowed', ['Allow' => 'POST']);
        }

        $csrfToken = $postParams['ccm_token'] ?? null;
        if (!is_string($csrfToken) || trim($csrfToken) === '' || !($this->csrfValidator)(self::CSRF_ACTION, $csrfToken)) {
            return $this->jsonError(403, 'Invalid security token');
        }

        foreach (['amount', 'currency', 'network', 'description', 'order_id', 'paymos_sig'] as $fieldKey) {
            if (array_key_exists($fieldKey, $postParams) && !is_string($postParams[$fieldKey])) {
                $this->log('warning', "Paymos checkout rejected: non-string POST parameter '{$fieldKey}'.");
                return $this->jsonError(403, 'Invalid checkout signature');
            }
        }

        $postedAmount = (string) ($postParams['amount'] ?? '');
        $postedCurrency = (string) ($postParams['currency'] ?? '');
        $postedNetwork = (string) ($postParams['network'] ?? '');
        $postedDescription = (string) ($postParams['description'] ?? '');
        $postedOrderId = (string) ($postParams['order_id'] ?? '');
        $postedSignature = (string) ($postParams['paymos_sig'] ?? '');

        $signedFields = [
            'amount' => $postedAmount,
            'currency' => $postedCurrency,
            'order_id' => $postedOrderId,
            'network' => $postedNetwork,
            'description' => $postedDescription,
        ];

        if ($this->apiSecret === '' || !CheckoutSigner::verify($signedFields, $postedSignature, $this->apiSecret)) {
            $this->log('warning', 'Paymos checkout rejected: missing or invalid HMAC signature.');
            return $this->jsonError(403, 'Invalid checkout signature');
        }

        $amount = trim($postedAmount);
        if (!PaymosClient::isValidAmount($amount)) {
            return $this->jsonError(400, 'Invalid payment amount');
        }

        $currency = strtoupper(trim($postedCurrency));
        if (!PaymosClient::isSupportedCurrency($currency)) {
            return $this->jsonError(400, 'Unsupported currency');
        }

        $description = CheckoutSigner::truncateUtf8(CheckoutSigner::stripLineBreaks($postedDescription), CheckoutSigner::MAX_DESCRIPTION_LENGTH);
        $rawOrderId = CheckoutSigner::stripLineBreaks($postedOrderId);
        $orderId = $rawOrderId !== ''
            ? CheckoutSigner::truncateUtf8($rawOrderId, CheckoutSigner::MAX_ORDER_ID_LENGTH)
            : ('concrete-' . bin2hex(random_bytes(8)));

        $invoiceParams = [
            'amount' => $amount,
            'currency' => $currency,
            'external_order_id' => $orderId,
        ];

        if (PaymosClient::isCryptoCurrency($currency) && trim($postedNetwork) !== '') {
            $cleanNetwork = strtoupper(trim($postedNetwork));
            if (!PaymosClient::isSupportedNetwork($cleanNetwork)) {
                return $this->jsonError(400, 'Unsupported network');
            }
            $invoiceParams['network'] = $cleanNetwork;
        }

        if ($description !== '') {
            $invoiceParams['products'] = [[
                'title' => $description,
                'quantity' => 1,
                'unit_amount' => $amount,
            ]];
        }

        try {
            $client = ($this->clientFactory)();
            $invoice = $client->createInvoice($invoiceParams);
            $paymentUrlRaw = $invoice['payment_url'] ?? $invoice['paymentUrl'] ?? '';
            if (!is_string($paymentUrlRaw) || !PaymosClient::isValidHttpsUrl($paymentUrlRaw)) {
                $this->log('error', 'Paymos checkout rejected invalid payment_url from API.');
                return $this->jsonError(502, 'Invalid payment URL received');
            }

            return [
                'type' => 'redirect',
                'status' => 303,
                'location' => $paymentUrlRaw,
                'headers' => [
                    'X-Content-Type-Options' => 'nosniff',
                    'Cache-Control' => 'no-store',
                ],
            ];
        } catch (Throwable $e) {
            $this->log('error', 'Paymos checkout error: ' . $e->getMessage());
            return $this->jsonError(400, 'Could not create Paymos invoice');
        }
    }

    /**
     * @param array<string, string> $extraHeaders
     * @return array{type:'json', status:int, body:array{error:string}, headers:array<string, string>}
     */
    private function jsonError(int $status, string $message, array $extraHeaders = []): array
    {
        return [
            'type' => 'json',
            'status' => $status,
            'body' => ['error' => $message],
            'headers' => array_merge([
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'no-store',
            ], $extraHeaders),
        ];
    }

    private function log(string $level, string $message): void
    {
        if ($this->logger !== null) {
            ($this->logger)($level, $message);
        }
    }
}
