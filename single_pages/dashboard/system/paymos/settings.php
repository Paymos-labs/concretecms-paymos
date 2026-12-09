<?php

defined('C5_EXECUTE') or die('Access Denied.');

/**
 * @var \Concrete\Core\Page\View\PageView $view
 * @var \Concrete\Core\Validation\CSRF\Token $token
 * @var string $apiKey
 * @var string $projectId
 * @var bool $hasApiSecret
 * @var bool $hasWebhookSecret
 * @var string $defaultCurrency
 * @var int $timeoutSeconds
 * @var string $webhookUrl
 * @var list<string> $cryptoCurrencies
 * @var list<string> $fiatCurrencies
 */
?>

<form method="post" action="<?= h($view->action('save')) ?>">
    <?php $token->output('paymos_save_settings'); ?>

    <fieldset class="mb-4">
        <legend><?= h(t('Paymos API Credentials')) ?></legend>
        <p class="text-muted">
            <?= h(t('Accept 4 stablecoins (USDT, USDC, USD1, DAI) and gold-backed XAUT across 13 deposit networks (11 withdrawal networks; NEAR and SUI are deposit-only). Sandbox (pk_test_*) and Production (pk_live_*) share https://api.paymos.io.')) ?>
        </p>

        <div class="mb-3">
            <label for="paymos-api-key" class="form-label"><?= h(t('Payment API Key')) ?></label>
            <input
                type="text"
                id="paymos-api-key"
                name="api_key"
                class="form-control"
                value="<?= h($apiKey ?? '') ?>"
                placeholder="pk_live_... or pk_test_..."
                maxlength="255"
                autocomplete="off"
            >
            <div class="form-text">
                <?= h(t('Use a Payment key (pk_test_* for Sandbox or pk_live_* for Production) from your Paymos Merchant Dashboard.')) ?>
            </div>
        </div>

        <div class="mb-3">
            <label for="paymos-api-secret" class="form-label"><?= h(t('Payment API Secret')) ?></label>
            <input
                type="password"
                id="paymos-api-secret"
                name="api_secret"
                class="form-control"
                value=""
                placeholder="<?= h(!empty($hasApiSecret) ? t('Configured - leave blank to keep existing secret') : 'sk_live_... or sk_test_...') ?>"
                maxlength="255"
                autocomplete="new-password"
            >
            <div class="form-text">
                <?php if (!empty($hasApiSecret)): ?>
                    <span class="badge bg-success"><?= h(t('Configured')) ?></span>
                    <?= h(t('Leave blank to keep the currently saved API secret.')) ?>
                <?php else: ?>
                    <?= h(t('Required to sign API requests and Paymos Payment Button parameters.')) ?>
                <?php endif; ?>
            </div>
        </div>

        <div class="mb-3">
            <label for="paymos-project-id" class="form-label"><?= h(t('Project ID')) ?></label>
            <input
                type="text"
                id="paymos-project-id"
                name="project_id"
                class="form-control"
                value="<?= h($projectId ?? '') ?>"
                placeholder="prj_..."
                maxlength="128"
                autocomplete="off"
            >
        </div>
    </fieldset>

    <fieldset class="mb-4">
        <legend><?= h(t('Webhooks')) ?></legend>

        <div class="mb-3">
            <label for="paymos-webhook-url" class="form-label"><?= h(t('Webhook Endpoint URL')) ?></label>
            <input
                type="text"
                id="paymos-webhook-url"
                class="form-control"
                value="<?= h($webhookUrl ?? '') ?>"
                readonly
            >
            <div class="form-text">
                <?= h(t('Configure this HTTPS endpoint in your Paymos Merchant Dashboard. Verified deliveries dispatch the on_paymos_webhook_verified Concrete CMS event.')) ?>
            </div>
        </div>

        <div class="mb-3">
            <label for="paymos-webhook-secret" class="form-label"><?= h(t('Webhook Signing Secret')) ?></label>
            <input
                type="password"
                id="paymos-webhook-secret"
                name="webhook_secret"
                class="form-control"
                value=""
                placeholder="<?= h(!empty($hasWebhookSecret) ? t('Configured - leave blank to keep existing secret') : 'whsec_...') ?>"
                maxlength="255"
                autocomplete="new-password"
            >
            <div class="form-text">
                <?php if (!empty($hasWebhookSecret)): ?>
                    <span class="badge bg-success"><?= h(t('Configured')) ?></span>
                    <?= h(t('Leave blank to keep the currently saved webhook secret.')) ?>
                <?php else: ?>
                    <?= h(t('Used to verify X-Webhook-Signature headers with dual-v1 rotation and 300-second replay protection.')) ?>
                <?php endif; ?>
            </div>
        </div>
    </fieldset>

    <fieldset class="mb-4">
        <legend><?= h(t('Defaults & Transport')) ?></legend>

        <div class="mb-3">
            <label for="paymos-default-currency" class="form-label"><?= h(t('Default Currency')) ?></label>
            <select id="paymos-default-currency" name="default_currency" class="form-select">
                <optgroup label="<?= h(t('Fiat Currencies (45)')) ?>">
                    <?php foreach (($fiatCurrencies ?? []) as $code): ?>
                        <option value="<?= h($code) ?>" <?= (($defaultCurrency ?? 'USD') === $code) ? 'selected' : '' ?>>
                            <?= h($code) ?>
                        </option>
                    <?php endforeach; ?>
                </optgroup>
                <optgroup label="<?= h(t('Crypto Assets (4 Stablecoins + Gold-Backed XAUT)')) ?>">
                    <?php foreach (($cryptoCurrencies ?? []) as $code): ?>
                        <option value="<?= h($code) ?>" <?= (($defaultCurrency ?? 'USD') === $code) ? 'selected' : '' ?>>
                            <?= h($code) ?>
                        </option>
                    <?php endforeach; ?>
                </optgroup>
            </select>
        </div>

        <div class="mb-3">
            <label for="paymos-timeout-seconds" class="form-label"><?= h(t('API Timeout (Seconds)')) ?></label>
            <input
                type="number"
                id="paymos-timeout-seconds"
                name="timeout_seconds"
                class="form-control"
                value="<?= h((string) ($timeoutSeconds ?? 15)) ?>"
                min="5"
                max="60"
                required
            >
        </div>
    </fieldset>

    <div class="alert alert-info">
        <strong><?= h(t('Paymos Documentation')) ?>:</strong>
        <a href="https://paymos.io/docs/overview" target="_blank" rel="noopener noreferrer"><?= h(t('API Overview')) ?></a>
        &middot;
        <a href="https://paymos.io/docs/webhooks" target="_blank" rel="noopener noreferrer"><?= h(t('Webhooks')) ?></a>
        &middot;
        <a href="https://paymos.io/docs/server-sdks" target="_blank" rel="noopener noreferrer"><?= h(t('Server SDKs')) ?></a>
        &middot;
        <a href="https://paymos.io/pricing" target="_blank" rel="noopener noreferrer"><?= h(t('Pricing')) ?></a>
    </div>

    <div class="ccm-dashboard-form-actions-wrapper">
        <div class="ccm-dashboard-form-actions">
            <button type="submit" class="btn btn-primary float-end"><?= h(t('Save Settings')) ?></button>
        </div>
    </div>
</form>
