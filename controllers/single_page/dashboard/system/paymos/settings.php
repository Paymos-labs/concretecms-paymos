<?php

declare(strict_types=1);

namespace Concrete\Package\PaymosPayments\Controller\SinglePage\Dashboard\System\Paymos;

defined('C5_EXECUTE') or die('Access Denied.');

use Concrete\Core\Page\Controller\DashboardPageController;
use Paymos\ConcreteCms\CheckoutSigner;
use Paymos\ConcreteCms\PaymosClient;

/**
 * Concrete CMS 9 Dashboard settings controller for /dashboard/system/paymos/settings.
 */
class Settings extends DashboardPageController
{
    public const CSRF_ACTION = 'paymos_save_settings';

    public function view(): void
    {
        $config = $this->app->make('config');

        $apiKey = (string) $config->get('paymos_payments.api_key', '');
        $apiSecret = (string) $config->get('paymos_payments.api_secret', '');
        $projectId = (string) $config->get('paymos_payments.project_id', '');
        $webhookSecret = (string) $config->get('paymos_payments.webhook_secret', '');
        $defaultCurrency = strtoupper(trim((string) $config->get('paymos_payments.default_currency', 'USD')));
        if (!PaymosClient::isSupportedCurrency($defaultCurrency)) {
            $defaultCurrency = 'USD';
        }
        $timeoutSeconds = (int) $config->get('paymos_payments.timeout_seconds', 15);
        $timeoutSeconds = max(5, min(60, $timeoutSeconds));

        $this->set('apiKey', $apiKey);
        $this->set('projectId', $projectId);
        // Never expose api_secret or webhook_secret values to the view; expose only booleans.
        $this->set('hasApiSecret', trim($apiSecret) !== '');
        $this->set('hasWebhookSecret', trim($webhookSecret) !== '');
        $this->set('defaultCurrency', $defaultCurrency);
        $this->set('timeoutSeconds', $timeoutSeconds);
        $this->set('webhookUrl', $this->resolveWebhookUrl());
        $this->set('cryptoCurrencies', PaymosClient::SUPPORTED_CRYPTO_CURRENCIES);
        $this->set('fiatCurrencies', PaymosClient::SUPPORTED_FIAT_CURRENCIES);
        $this->set('token', $this->token);
    }

    public function save()
    {
        if (strtoupper($this->request->getMethod()) !== 'POST') {
            $this->error->add(t('Invalid request method.'));
            $this->view();
            return null;
        }

        // Use request->all() instead of InputBag::get() so array POST payloads fail cleanly without throwing.
        $post = $this->request->request->all();
        $postedToken = $post['ccm_token'] ?? null;
        if (!is_string($postedToken) || trim($postedToken) === '' || !$this->token->validate(self::CSRF_ACTION, $postedToken)) {
            $this->error->add($this->token->getErrorMessage());
            $this->view();
            return null;
        }

        $rawApiKey = $post['api_key'] ?? '';
        $rawApiSecret = $post['api_secret'] ?? '';
        $rawProjectId = $post['project_id'] ?? '';
        $rawWebhookSecret = $post['webhook_secret'] ?? '';
        $rawDefaultCurrency = $post['default_currency'] ?? 'USD';
        $rawTimeout = $post['timeout_seconds'] ?? '15';

        $inputs = [
            'api_key' => $rawApiKey,
            'api_secret' => $rawApiSecret,
            'project_id' => $rawProjectId,
            'webhook_secret' => $rawWebhookSecret,
            'default_currency' => $rawDefaultCurrency,
            'timeout_seconds' => $rawTimeout,
        ];

        foreach ($inputs as $name => $val) {
            if (!is_string($val) && !is_int($val)) {
                $this->error->add(t('Invalid input format for %s.', $name));
                $this->view();
                return null;
            }
            $strVal = (string) $val;
            if (!CheckoutSigner::isValidUtf8($strVal)) {
                $this->error->add(t('Invalid UTF-8 characters in %s.', $name));
                $this->view();
                return null;
            }
        }

        $apiKeyRawStr = (string) $rawApiKey;
        $apiSecretRawStr = (string) $rawApiSecret;
        $projectIdRawStr = (string) $rawProjectId;
        $webhookSecretRawStr = (string) $rawWebhookSecret;

        if (preg_match('/[\r\n\0]/', $apiKeyRawStr) === 1) {
            $this->error->add(t('API key contains invalid control characters.'));
        }
        if (preg_match('/[\r\n\0]/', $apiSecretRawStr) === 1) {
            $this->error->add(t('API secret contains invalid control characters.'));
        }
        if (preg_match('/[\r\n\0]/', $projectIdRawStr) === 1) {
            $this->error->add(t('Project ID contains invalid control characters.'));
        }
        if (preg_match('/[\r\n\0]/', $webhookSecretRawStr) === 1) {
            $this->error->add(t('Webhook secret contains invalid control characters.'));
        }

        $apiKey = trim($apiKeyRawStr);
        $apiSecret = trim($apiSecretRawStr);
        $projectId = trim($projectIdRawStr);
        $webhookSecret = trim($webhookSecretRawStr);
        $defaultCurrency = strtoupper(trim((string) $rawDefaultCurrency));
        $timeoutStr = trim((string) $rawTimeout);

        if (strlen($apiKey) > 255) {
            $this->error->add(t('API key must be 255 characters or fewer.'));
        }
        if (strlen($apiSecret) > 255) {
            $this->error->add(t('API secret must be 255 characters or fewer.'));
        }
        if (strlen($projectId) > 128) {
            $this->error->add(t('Project ID must be 128 characters or fewer.'));
        }
        if (strlen($webhookSecret) > 255) {
            $this->error->add(t('Webhook secret must be 255 characters or fewer.'));
        }
        if (!PaymosClient::isSupportedCurrency($defaultCurrency)) {
            $this->error->add(t('Default currency is not supported by Paymos.'));
        }
        if (!ctype_digit($timeoutStr) || (int) $timeoutStr < 5 || (int) $timeoutStr > 60) {
            $this->error->add(t('API timeout must be an integer between 5 and 60 seconds.'));
        }

        if ($this->error->has()) {
            $this->view();
            return null;
        }

        $config = $this->app->make('config');
        $config->save('paymos_payments.api_key', $apiKey);
        $config->save('paymos_payments.project_id', $projectId);
        $config->save('paymos_payments.default_currency', $defaultCurrency);
        $config->save('paymos_payments.timeout_seconds', (int) $timeoutStr);

        // Preserve existing secrets when blank password fields are submitted.
        if ($apiSecret !== '') {
            $config->save('paymos_payments.api_secret', $apiSecret);
        }
        if ($webhookSecret !== '') {
            $config->save('paymos_payments.webhook_secret', $webhookSecret);
        }

        $this->flash('success', t('Paymos settings saved.'));
        return $this->buildRedirect('/dashboard/system/paymos/settings');
    }

    private function resolveWebhookUrl(): string
    {
        if ($this->app->bound('url/manager')) {
            $urlManager = $this->app->make('url/manager');
            if (is_object($urlManager) && method_exists($urlManager, 'resolve')) {
                $resolved = (string) $urlManager->resolve(['/paymos/webhook']);
                if (str_starts_with($resolved, 'https://') || str_starts_with($resolved, 'http://')) {
                    return $resolved;
                }
            }
        }

        $host = '';
        if (is_object($this->request) && method_exists($this->request, 'getHttpHost')) {
            $host = trim((string) $this->request->getHttpHost());
        }
        if ($host !== '' && preg_match('/\A[a-zA-Z0-9._:-]+\z/', $host) === 1) {
            return 'https://' . $host . '/paymos/webhook';
        }

        return 'https://example.com/paymos/webhook';
    }
}
