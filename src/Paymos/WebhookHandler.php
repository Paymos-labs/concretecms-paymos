<?php

declare(strict_types=1);

namespace Paymos\ConcreteCms;

defined('C5_EXECUTE') or die('Access Denied.');

/**
 * Testable webhook request service backing POST /paymos/webhook.
 *
 * Enforces POST-only (405 + Allow: POST), 1 MiB body limit (413), dual-v1
 * X-Webhook-Signature verification with replay protection (401), JSON body
 * validation (400), RFC 9457 ProblemDetails error responses, and dispatches
 * the Concrete CMS on_paymos_webhook_verified event on verified deliveries.
 */
final class WebhookHandler
{
    public const MAX_BODY_BYTES = 1048576;

    public const EVENT_NAME = 'on_paymos_webhook_verified';

    private string $webhookSecret;

    private string $apiKey;

    /** @var callable(string, array<string, mixed>): void */
    private $eventDispatcher;

    /** @var callable(string, string): void|null */
    private $logger;

    private int $toleranceSeconds;

    /**
     * @param callable(string, array<string, mixed>): void $eventDispatcher
     * @param callable(string, string): void|null $logger
     */
    public function __construct(
        string $webhookSecret,
        callable $eventDispatcher,
        ?callable $logger = null,
        int $toleranceSeconds = WebhookVerifier::DEFAULT_TOLERANCE_SECONDS,
        string $apiKey = ''
    ) {
        $this->webhookSecret = $webhookSecret;
        $this->eventDispatcher = $eventDispatcher;
        $this->logger = $logger;
        $this->toleranceSeconds = $toleranceSeconds;
        $this->apiKey = $apiKey;
    }

    /**
     * @return array{status:int, body:array{received:bool}|array{type:string, title:string, status:int, detail:string, code:string}, headers:array<string, string>}
     */
    public function handle(string $method, string $rawBody, string $signatureHeader, ?int $now = null): array
    {
        if (strtoupper($method) !== 'POST') {
            return $this->problemResponse(405, 'method_not_allowed', 'Method not allowed.', ['Allow' => 'POST']);
        }

        if (strlen($rawBody) > self::MAX_BODY_BYTES) {
            $this->log('warning', 'Paymos webhook rejected: request body exceeds 1 MiB limit.');
            return $this->problemResponse(413, 'payload_too_large', 'Payload too large.');
        }

        if (!WebhookVerifier::verify($rawBody, $signatureHeader, $this->webhookSecret, $this->toleranceSeconds, $now)) {
            $this->log('warning', 'Paymos webhook rejected: invalid webhook signature.');
            return $this->problemResponse(401, 'invalid_signature', 'Invalid webhook signature.');
        }

        $payload = json_decode($rawBody, true);
        if (
            json_last_error() !== JSON_ERROR_NONE
            || !is_array($payload)
            || ($payload !== [] && array_keys($payload) === range(0, count($payload) - 1))
        ) {
            $this->log('warning', 'Paymos webhook rejected: invalid JSON payload.');
            return $this->problemResponse(400, 'invalid_payload', 'Invalid webhook JSON payload.');
        }

        try {
            WebhookVerifier::assertEnvironmentParity($payload, $this->webhookSecret, $this->apiKey);
        } catch (\RuntimeException) {
            $this->log('warning', 'Paymos webhook rejected: environment mismatch.');
            return $this->problemResponse(
                403,
                'environment_mismatch',
                'Webhook environment does not match configured Paymos credentials.'
            );
        }

        $rawEventType = $payload['event_type'] ?? $payload['eventType'] ?? '';
        $rawEventId = $payload['event_id'] ?? $payload['eventId'] ?? '';

        $eventData = [
            'payload' => $payload,
            'event_type' => is_string($rawEventType) ? $rawEventType : '',
            'event_id' => is_string($rawEventId) ? $rawEventId : '',
        ];

        ($this->eventDispatcher)(self::EVENT_NAME, $eventData);

        return [
            'status' => 200,
            'body' => ['received' => true],
            'headers' => [
                'Content-Type' => 'application/json',
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'no-store',
            ],
        ];
    }

    /**
     * @param array<string, string> $extraHeaders
     * @return array{status:int, body:array{type:string, title:string, status:int, detail:string, code:string}, headers:array<string, string>}
     */
    private function problemResponse(int $status, string $code, string $detail, array $extraHeaders = []): array
    {
        return [
            'status' => $status,
            'body' => ProblemDetails::body($status, $code, $detail),
            'headers' => ProblemDetails::headers($extraHeaders),
        ];
    }

    private function log(string $level, string $message): void
    {
        if ($this->logger !== null) {
            ($this->logger)($level, $message);
        }
    }
}
