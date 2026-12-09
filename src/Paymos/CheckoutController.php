<?php

declare(strict_types=1);

namespace Paymos\ConcreteCms;

defined('C5_EXECUTE') or die('Access Denied.');

use Concrete\Core\Controller\Controller;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Concrete CMS 9 route controller for POST /paymos/checkout.
 */
class CheckoutController extends Controller
{
    public function create(): Response
    {
        $config = $this->app->make('config');
        $token = $this->app->make('token');
        $logger = $this->resolveLogger();

        $apiKey = (string) $config->get('paymos_payments.api_key', '');
        $apiSecret = (string) $config->get('paymos_payments.api_secret', '');
        $projectId = (string) $config->get('paymos_payments.project_id', '');
        $timeoutSeconds = (int) $config->get('paymos_payments.timeout_seconds', 15);

        $handler = new CheckoutHandler(
            fn (): PaymosClient => $this->buildClient($apiKey, $apiSecret, $projectId, $timeoutSeconds),
            $apiSecret,
            static fn (string $action, string $value): bool => (bool) $token->validate($action, $value),
            $logger
        );

        $result = $handler->handle(
            $this->request->getMethod(),
            $this->request->request->all()
        );

        if ($result['type'] === 'redirect') {
            return new RedirectResponse($result['location'], $result['status'], $result['headers']);
        }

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

    protected function buildClient(string $apiKey, string $apiSecret, string $projectId, int $timeoutSeconds): PaymosClient
    {
        return new PaymosClient($apiKey, $apiSecret, $projectId, $timeoutSeconds);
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
