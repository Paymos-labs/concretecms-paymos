<?php

declare(strict_types=1);

namespace Concrete\Package\PaymosPayments\Block\PaymosPaymentButton;

defined('C5_EXECUTE') or die('Access Denied.');

use Concrete\Core\Block\BlockController;
use Concrete\Core\Error\ErrorList\ErrorList;
use Paymos\ConcreteCms\CheckoutSigner;
use Paymos\ConcreteCms\PaymosClient;
use Throwable;

/**
 * Concrete CMS 9 block controller for the signed Paymos Payment Button.
 */
class Controller extends BlockController
{
    protected $btTable = 'btPaymosPaymentButton';
    protected $btInterfaceWidth = 560;
    protected $btInterfaceHeight = 540;
    protected $btDefaultSet = 'basic';
    protected $btCacheBlockRecord = true;
    protected $btCacheBlockOutput = false;
    protected $btCacheBlockOutputOnPost = false;
    protected $btCacheBlockOutputForRegisteredUsers = false;

    public ?string $amount = '';
    public ?string $currency = 'USD';
    public ?string $network = '';
    public ?string $description = '';
    public ?string $orderIdPrefix = 'concrete-';
    public ?string $buttonLabel = 'Pay with Paymos';
    public ?string $buttonClass = 'btn btn-primary paymos-pay-btn';

    public function getBlockTypeName(): string
    {
        return t('Paymos Payment Button');
    }

    public function getBlockTypeDescription(): string
    {
        return t('Adds a signed Paymos crypto checkout button for stablecoins (USDT, USDC, USD1, DAI) and gold-backed XAUT.');
    }

    public function add(): void
    {
        $config = $this->app->make('config');
        $defaultCurrency = strtoupper(trim((string) $config->get('paymos_payments.default_currency', 'USD')));
        if (!PaymosClient::isSupportedCurrency($defaultCurrency)) {
            $defaultCurrency = 'USD';
        }

        $this->set('amount', '');
        $this->set('currency', $defaultCurrency);
        $this->set('network', '');
        $this->set('description', '');
        $this->set('orderIdPrefix', 'concrete-');
        $this->set('buttonLabel', t('Pay with Paymos'));
        $this->set('buttonClass', 'btn btn-primary paymos-pay-btn');
        $this->setFormChoices();
    }

    public function edit(): void
    {
        $currency = (string) ($this->currency ?? '');
        $buttonLabel = (string) ($this->buttonLabel ?? '');
        $buttonClass = (string) ($this->buttonClass ?? '');

        $this->set('amount', (string) ($this->amount ?? ''));
        $this->set('currency', $currency !== '' ? $currency : 'USD');
        $this->set('network', (string) ($this->network ?? ''));
        $this->set('description', (string) ($this->description ?? ''));
        $this->set('orderIdPrefix', (string) ($this->orderIdPrefix ?? ''));
        $this->set('buttonLabel', $buttonLabel !== '' ? $buttonLabel : t('Pay with Paymos'));
        $this->set('buttonClass', $buttonClass !== '' ? $buttonClass : 'btn btn-primary paymos-pay-btn');
        $this->setFormChoices();
    }

    /**
     * @param array<string, mixed> $args
     */
    public function validate($args): ErrorList
    {
        /** @var ErrorList $error */
        $error = $this->app->make('helper/validation/error');
        if (!is_array($args)) {
            $error->add(t('Invalid block submission.'));
            return $error;
        }

        $fieldsToCheck = ['amount', 'currency', 'network', 'description', 'orderIdPrefix', 'buttonLabel', 'buttonClass'];
        foreach ($fieldsToCheck as $key) {
            if (array_key_exists($key, $args) && $args[$key] !== null && !is_string($args[$key])) {
                $error->add(t('Invalid value provided for %s.', $key));
                return $error;
            }
            $val = (string) ($args[$key] ?? '');
            if (!CheckoutSigner::isValidUtf8($val)) {
                $error->add(t('Field %s contains invalid UTF-8 characters.', $key));
                return $error;
            }
        }

        $amount = CheckoutSigner::stripLineBreaks((string) ($args['amount'] ?? ''));
        if (!PaymosClient::isValidAmount($amount)) {
            $error->add(t('Amount must be a positive decimal value (for example 49.00).'));
        }

        $currency = strtoupper(CheckoutSigner::stripLineBreaks((string) ($args['currency'] ?? 'USD')));
        if (!PaymosClient::isSupportedCurrency($currency)) {
            $error->add(t('Selected currency is not supported by Paymos.'));
        }

        $network = strtoupper(CheckoutSigner::stripLineBreaks((string) ($args['network'] ?? '')));
        if ($network !== '' && PaymosClient::isCryptoCurrency($currency) && !PaymosClient::isSupportedNetwork($network)) {
            $error->add(t('Selected blockchain network is not supported by Paymos.'));
        }

        $description = CheckoutSigner::stripLineBreaks((string) ($args['description'] ?? ''));
        if ($this->utf8Len($description) > CheckoutSigner::MAX_DESCRIPTION_LENGTH) {
            $error->add(t('Description must be 200 characters or fewer.'));
        }

        $prefix = CheckoutSigner::stripLineBreaks((string) ($args['orderIdPrefix'] ?? ''));
        if ($this->utf8Len($prefix) > 64) {
            $error->add(t('Order ID prefix must be 64 characters or fewer.'));
        }

        $label = CheckoutSigner::stripLineBreaks((string) ($args['buttonLabel'] ?? ''));
        if ($label === '' || $this->utf8Len($label) > 120) {
            $error->add(t('Button label is required and must be 120 characters or fewer.'));
        }

        $cssClass = CheckoutSigner::stripLineBreaks((string) ($args['buttonClass'] ?? ''));
        if ($this->utf8Len($cssClass) > 120 || ($cssClass !== '' && preg_match('/\A[a-zA-Z0-9 _-]+\z/', $cssClass) !== 1)) {
            $error->add(t('Button CSS class may only contain letters, numbers, spaces, hyphens, and underscores (max 120 chars).'));
        }

        return $error;
    }

    /**
     * @param array<string, mixed> $args
     */
    public function save($args): void
    {
        $amount = CheckoutSigner::stripLineBreaks((string) ($args['amount'] ?? ''));
        $currency = strtoupper(CheckoutSigner::stripLineBreaks((string) ($args['currency'] ?? 'USD')));
        if (!PaymosClient::isSupportedCurrency($currency)) {
            $currency = 'USD';
        }

        $network = strtoupper(CheckoutSigner::stripLineBreaks((string) ($args['network'] ?? '')));
        if (!PaymosClient::isCryptoCurrency($currency) || !PaymosClient::isSupportedNetwork($network)) {
            $network = '';
        }

        $description = CheckoutSigner::truncateUtf8(
            CheckoutSigner::stripLineBreaks((string) ($args['description'] ?? '')),
            CheckoutSigner::MAX_DESCRIPTION_LENGTH
        );
        $prefix = CheckoutSigner::truncateUtf8(
            CheckoutSigner::stripLineBreaks((string) ($args['orderIdPrefix'] ?? 'concrete-')),
            64
        );
        $label = CheckoutSigner::truncateUtf8(
            CheckoutSigner::stripLineBreaks((string) ($args['buttonLabel'] ?? '')),
            120
        );
        if ($label === '') {
            $label = 'Pay with Paymos';
        }
        $cssClass = CheckoutSigner::truncateUtf8(
            CheckoutSigner::stripLineBreaks((string) ($args['buttonClass'] ?? '')),
            120
        );
        if ($cssClass === '' || preg_match('/\A[a-zA-Z0-9 _-]+\z/', $cssClass) !== 1) {
            $cssClass = 'btn btn-primary paymos-pay-btn';
        }

        $data = [
            'amount' => $amount,
            'currency' => $currency,
            'network' => $network,
            'description' => $description,
            'orderIdPrefix' => $prefix,
            'buttonLabel' => $label,
            'buttonClass' => $cssClass,
        ];

        parent::save($data);
    }

    public function view(): void
    {
        $config = $this->app->make('config');
        $apiSecret = trim((string) $config->get('paymos_payments.api_secret', ''));
        $apiKey = trim((string) $config->get('paymos_payments.api_key', ''));
        $projectId = trim((string) $config->get('paymos_payments.project_id', ''));

        $page = $this->getCollectionObject();
        $isEditMode = is_object($page) && method_exists($page, 'isEditMode') && (bool) $page->isEditMode();

        $this->set('isEditMode', $isEditMode);
        $this->set('canRender', false);
        $this->set('paymosSig', '');
        $this->set('editModeNotice', '');
        $this->set('checkoutUrl', $this->resolveCheckoutUrl());

        if ($apiSecret === '' || $apiKey === '' || $projectId === '') {
            $this->set(
                'editModeNotice',
                t('Paymos Payment Button: configure API credentials in Dashboard -> System & Settings -> Paymos Settings.')
            );
            return;
        }

        $invalidConfigNotice = t('Paymos Payment Button: invalid block configuration (check amount, currency, network, and text fields).');

        $rawAmount = (string) ($this->amount ?? '');
        $rawCurrency = (string) ($this->currency ?? '');
        $rawNetwork = (string) ($this->network ?? '');
        $rawDescription = (string) ($this->description ?? '');
        $rawPrefix = (string) ($this->orderIdPrefix ?? '');
        $rawLabel = (string) ($this->buttonLabel ?? '');
        $rawClass = (string) ($this->buttonClass ?? '');

        // Strict UTF-8 validation BEFORE any line-break stripping or truncation.
        foreach ([$rawAmount, $rawCurrency, $rawNetwork, $rawDescription, $rawPrefix, $rawLabel, $rawClass] as $rawValue) {
            if (!CheckoutSigner::isValidUtf8($rawValue)) {
                $this->set('editModeNotice', $invalidConfigNotice);
                return;
            }
        }

        $cleanPrefix = CheckoutSigner::truncateUtf8(CheckoutSigner::stripLineBreaks($rawPrefix), 64);
        $randomSuffix = bin2hex(random_bytes(8));
        if ($cleanPrefix === '') {
            $generatedOrderId = 'concrete-' . $randomSuffix;
        } elseif (str_ends_with($cleanPrefix, '-') || str_ends_with($cleanPrefix, '_')) {
            $generatedOrderId = $cleanPrefix . $randomSuffix;
        } else {
            $generatedOrderId = $cleanPrefix . '-' . $randomSuffix;
        }

        try {
            $signedFields = CheckoutSigner::prepareFields([
                'amount' => $rawAmount,
                'currency' => $rawCurrency,
                'order_id' => $generatedOrderId,
                'network' => $rawNetwork,
                'description' => $rawDescription,
            ]);

            if (!PaymosClient::isValidAmount($signedFields['amount'])) {
                $this->set('editModeNotice', $invalidConfigNotice);
                return;
            }
            if (!PaymosClient::isSupportedCurrency($signedFields['currency'])) {
                $this->set('editModeNotice', $invalidConfigNotice);
                return;
            }
            if ($signedFields['network'] !== '' && !PaymosClient::isSupportedNetwork($signedFields['network'])) {
                $this->set('editModeNotice', $invalidConfigNotice);
                return;
            }

            $signature = CheckoutSigner::sign($signedFields, $apiSecret);
        } catch (Throwable $e) {
            $this->set('editModeNotice', $invalidConfigNotice);
            return;
        }

        $label = CheckoutSigner::stripLineBreaks($rawLabel);
        if ($label === '') {
            $label = t('Pay with Paymos');
        }
        $cssClass = CheckoutSigner::stripLineBreaks($rawClass);
        if ($cssClass === '' || preg_match('/\A[a-zA-Z0-9 _-]+\z/', $cssClass) !== 1) {
            $cssClass = 'btn btn-primary paymos-pay-btn';
        }

        $this->set('canRender', true);
        $this->set('amount', $signedFields['amount']);
        $this->set('currency', $signedFields['currency']);
        $this->set('network', $signedFields['network']);
        $this->set('description', $signedFields['description']);
        $this->set('orderId', $signedFields['order_id']);
        $this->set('paymosSig', $signature);
        $this->set('buttonLabel', $label);
        $this->set('buttonClass', $cssClass);
        $this->set('token', $this->app->make('token'));
    }

    private function setFormChoices(): void
    {
        $crypto = [];
        foreach (PaymosClient::SUPPORTED_CRYPTO_CURRENCIES as $code) {
            $crypto[$code] = $code;
        }
        $fiat = [];
        foreach (PaymosClient::SUPPORTED_FIAT_CURRENCIES as $code) {
            $fiat[$code] = $code;
        }
        $networks = ['' => t('Customer chooses at checkout (recommended)')];
        foreach (PaymosClient::SUPPORTED_NETWORKS as $net) {
            $networks[$net] = $net;
        }

        $this->set('cryptoCurrencies', $crypto);
        $this->set('fiatCurrencies', $fiat);
        $this->set('networkOptions', $networks);
    }

    private function resolveCheckoutUrl(): string
    {
        if ($this->app->bound('url/manager')) {
            $urlManager = $this->app->make('url/manager');
            if (is_object($urlManager) && method_exists($urlManager, 'resolve')) {
                return (string) $urlManager->resolve(['/paymos/checkout']);
            }
        }

        return '/paymos/checkout';
    }

    private function utf8Len(string $value): int
    {
        return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
    }
}
