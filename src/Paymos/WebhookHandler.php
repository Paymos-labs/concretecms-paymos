<?php

declare(strict_types=1);

namespace Paymos\ConcreteCms;

defined('C5_EXECUTE') or die('Access Denied.');

/**
 * Testable webhook request service backing POST /paymos/webhook.
 *
 * Enforces POST-only (405 + Allow: POST), 1 MiB body limit (413), dual-v1
 * X-Webhook-Signature verification with replay protection (401), JSON body
 * validation (400), and dispatches the Concrete CMS on_paymos_webhook_verified
 * event on verified deliveries.
 */
final class WebhookHandler
{
    public const MAX_BODY_BYTES = 1048576;

    public const EVENT_NAME = 'on_paymos_webhook_verified';

    private string $webhookSecret;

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
        int $toleranceSeconds = WebhookVerifier::DEFAULT_TOLERANCE_SECONDS
    ) {
        $this->webhookSecret = $webhookSecret;
        $this->eventDispatcher = $eventDispatcher;
        $this->logger = $logger;
        $this->toleranceSeconds = $toleranceSeconds;
    }

    /**
     * @return array{status:int, body:array<string, mixed>, headers:array<string, string>}
     */
    public function handle(string $method, string $rawBody, string $signatureHeader, ?int $now = null): array
    {
        if (strtoupper($method) !== 'POST') {
            return $this->jsonResponse(405, ['error' => 'Method not allowed'], ['Allow' => 'POST']);
        }

        if (strlen($rawBody) > self::MAX_BODY_BYTES) {
            $this->log('warning', 'Paymos webhook rejected: request body exceeds 1 MiB limit.');
            return $this->jsonResponse(413, ['error' => 'Payload too large']);
        }

        if (!WebhookVerifier::verify($rawBody, $signatureHeader, $this->webhookSecret, $this->toleranceSeconds, $now)) {
            $this->log('warning', 'Paymos webhook rejected: invalid webhook signature.');
            return $this->jsonResponse(401, ['error' => 'Invalid webhook signature']);
        }

        $payload = json_decode($rawBody, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($payload)) {
            $this->log('warning', 'Paymos webhook rejected: invalid JSON payload.');
            return $this->jsonResponse(400, ['error' => 'Invalid webhook JSON payload']);
        }

        $rawEventType = $payload['event_type'] ?? $payload['eventType'] ?? '';
        $rawEventId = $payload['event_id'] ?? $payload['eventId'] ?? '';

        $eventData = [
            'payload' => $payload,
            'event_type' => is_string($rawEventType) ? $rawEventType : '',
            'event_id' => is_string($rawEventId) ? $rawEventId : '',
        ];

        ($this->eventDispatcher)(self::EVENT_NAME, $eventData);

        return $this->jsonResponse(200, ['received' => true]);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $extraHeaders
     * @return array{status:int, body:array<string, mixed>, headers:array<string, string>}
     */
    private function jsonResponse(int $status, array $body, array $extraHeaders = []): array
    {
        return [
            'status' => $status,
            'body' => $body,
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
