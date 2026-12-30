<?php

declare(strict_types=1);

namespace Paymos\ConcreteCms;

defined('C5_EXECUTE') or die('Access Denied.');

use Concrete\Core\Controller\Controller;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\EventDispatcher\GenericEvent;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Concrete CMS 9 route controller for /paymos/webhook (POST-only).
 */
class WebhookController extends Controller
{
    public function handle(): JsonResponse
    {
        $config = $this->app->make('config');
        /** @var EventDispatcherInterface $dispatcher */
        $dispatcher = $this->app->make(EventDispatcherInterface::class);
        $logger = $this->resolveLogger();

        $method = $this->request->getMethod();
        if (strtoupper($method) !== 'POST') {
            return $this->buildJsonResponse(
                ProblemDetails::body(405, 'method_not_allowed', 'Method not allowed.'),
                405,
                ProblemDetails::headers(['Allow' => 'POST'])
            );
        }

        $contentLength = $this->request->headers->get('Content-Length');
        if (is_string($contentLength) && ctype_digit(trim($contentLength)) && (int) trim($contentLength) > WebhookHandler::MAX_BODY_BYTES) {
            return $this->buildJsonResponse(
                ProblemDetails::body(413, 'payload_too_large', 'Payload too large.'),
                413,
                ProblemDetails::headers()
            );
        }

        $rawBody = $this->readRawBody();
        $signatureHeader = (string) $this->request->headers->get('X-Webhook-Signature', '');
        $webhookSecret = (string) $config->get('paymos_payments.webhook_secret', '');
        $apiKey = (string) $config->get('paymos_payments.api_key', '');

        $handler = new WebhookHandler(
            $webhookSecret,
            static function (string $eventName, array $eventData) use ($dispatcher): void {
                $event = new GenericEvent($eventData['payload'] ?? null, $eventData);
                $dispatcher->dispatch($event, $eventName);
            },
            $logger,
            WebhookVerifier::DEFAULT_TOLERANCE_SECONDS,
            $apiKey
        );

        $result = $handler->handle($method, $rawBody, $signatureHeader);

        return $this->buildJsonResponse($result['body'], $result['status'], $result['headers']);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     */
    private function buildJsonResponse(array $body, int $status, array $headers): JsonResponse
    {
        $response = new JsonResponse($body, $status, $headers);
        if (method_exists($response, 'getEncodingOptions') && method_exists($response, 'setEncodingOptions')) {
            $response->setEncodingOptions($response->getEncodingOptions() | JSON_UNESCAPED_SLASHES);
        }
        if (isset($headers['Content-Type']) && method_exists($response->headers, 'set')) {
            $response->headers->set('Content-Type', $headers['Content-Type']);
        }
        return $response;
    }

    /**
     * Read at most MAX_BODY_BYTES + 1 bytes from the request stream so chunked
     * or missing-Content-Length oversized payloads cannot exhaust PHP memory.
     */
    protected function readRawBody(): string
    {
        $maxRead = WebhookHandler::MAX_BODY_BYTES + 1;
        $content = $this->request->getContent(true);

        if (is_resource($content)) {
            $buffer = '';
            $remaining = $maxRead;
            while ($remaining > 0 && !feof($content)) {
                $chunk = fread($content, min(8192, $remaining));
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $buffer .= $chunk;
                $remaining -= strlen($chunk);
            }
            return $buffer;
        }

        if (is_string($content)) {
            return substr($content, 0, $maxRead);
        }

        return '';
    }

    /**
     * @return callable(string, string): void|null
     */
    private function resolveLogger(): ?callable
    {
        if (!$this->app->bound('log/application')) {
            return null;
        }

        $log = $this->app->make('log/application');
        if (!is_object($log)) {
            return null;
        }

        return static function (string $level, string $message) use ($log): void {
            if ($level === 'error' && method_exists($log, 'error')) {
                $log->error($message);
            } elseif (method_exists($log, 'warning')) {
                $log->warning($message);
            }
        };
    }
}
