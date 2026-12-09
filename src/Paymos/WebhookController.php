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
            return new JsonResponse(
                ['error' => 'Method not allowed'],
                405,
                [
                    'Allow' => 'POST',
                    'X-Content-Type-Options' => 'nosniff',
                    'Cache-Control' => 'no-store',
                ]
            );
        }

        $contentLength = $this->request->headers->get('Content-Length');
        if (is_string($contentLength) && ctype_digit(trim($contentLength)) && (int) trim($contentLength) > WebhookHandler::MAX_BODY_BYTES) {
            return new JsonResponse(
                ['error' => 'Payload too large'],
                413,
                [
                    'X-Content-Type-Options' => 'nosniff',
                    'Cache-Control' => 'no-store',
                ]
            );
        }

        $rawBody = $this->readRawBody();
        $signatureHeader = (string) $this->request->headers->get('X-Webhook-Signature', '');
        $webhookSecret = (string) $config->get('paymos_payments.webhook_secret', '');

        $handler = new WebhookHandler(
            $webhookSecret,
            static function (string $eventName, array $eventData) use ($dispatcher): void {
                $event = new GenericEvent($eventData['payload'] ?? null, $eventData);
                $dispatcher->dispatch($event, $eventName);
            },
            $logger
        );

        $result = $handler->handle($method, $rawBody, $signatureHeader);

        return new JsonResponse($result['body'], $result['status'], $result['headers']);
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
