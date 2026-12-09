<?php

declare(strict_types=1);

namespace Concrete\Package\PaymosPayments;

defined('C5_EXECUTE') or die('Access Denied.');

use Concrete\Core\Block\BlockType\BlockType;
use Concrete\Core\Package\Package;
use Concrete\Core\Page\Page;
use Concrete\Core\Page\Single as SinglePage;

/**
 * Paymos Crypto Payments package controller for Concrete CMS 9.x.
 */
class Controller extends Package
{
    private const DEFAULT_CONFIG = [
        'paymos_payments.api_key' => '',
        'paymos_payments.api_secret' => '',
        'paymos_payments.project_id' => '',
        'paymos_payments.webhook_secret' => '',
        'paymos_payments.default_currency' => 'USD',
        'paymos_payments.timeout_seconds' => 15,
    ];

    protected $pkgHandle = 'paymos_payments';
    protected $appVersionRequired = '9.0.0';
    protected $pkgVersion = '1.0.0';
    protected $pkgAutoloaderMapCoreExtensions = true;

    /** @var array<string, string> */
    protected $pkgAutoloaderRegistries = [
        'src/Paymos' => '\Paymos\ConcreteCms',
    ];

    public function getPackageName(): string
    {
        return t('Paymos Crypto Payments');
    }

    public function getPackageDescription(): string
    {
        return t('Accept USDT, USDC, USD1, and DAI stablecoins plus gold-backed XAUT across 13 deposit networks (11 withdrawal networks) via HMAC-SHA256 signed Paymos hosted checkout and verified webhooks.');
    }

    public function install()
    {
        $pkg = parent::install();
        $this->installOrUpgrade($pkg);

        return $pkg;
    }

    public function upgrade(): void
    {
        parent::upgrade();
        $pkg = method_exists($this, 'getPackageEntity') ? ($this->getPackageEntity() ?? $this) : $this;
        $this->installOrUpgrade($pkg);
    }

    public function uninstall(): void
    {
        $config = $this->app->make('config');
        if (is_object($config)) {
            foreach (array_keys(self::DEFAULT_CONFIG) as $key) {
                $config->save($key, null);
                if (method_exists($config, 'clear')) {
                    $config->clear($key);
                }
            }
            if (method_exists($config, 'clear')) {
                $config->clear('paymos_payments');
            }
        }

        if (defined('DIR_CONFIG_SITE')) {
            $overrideFile = rtrim((string) DIR_CONFIG_SITE, '/\\') . '/generated_overrides/paymos_payments.php';
            if (is_file($overrideFile)) {
                if (function_exists('opcache_invalidate')) {
                    @opcache_invalidate($overrideFile, true);
                }
                @unlink($overrideFile);
            }
        }

        parent::uninstall();
    }

    public function on_start(): void
    {
        $router = $this->app->make('router');
        $router->all('/paymos/checkout', '\Paymos\ConcreteCms\CheckoutController::create');
        $router->all('/paymos/webhook', '\Paymos\ConcreteCms\WebhookController::handle');
    }

    /**
     * @param mixed $pkg
     */
    private function installOrUpgrade($pkg): void
    {
        $this->installBlockTypes($pkg);
        $this->installSinglePages($pkg);
        $this->registerDefaultConfig();
    }

    /**
     * @param mixed $pkg
     */
    private function installBlockTypes($pkg): void
    {
        if (!BlockType::getByHandle('paymos_payment_button')) {
            BlockType::installBlockType('paymos_payment_button', $pkg);
        }
    }

    /**
     * @param mixed $pkg
     */
    private function installSinglePages($pkg): void
    {
        $pages = [
            '/dashboard/system/paymos' => [
                'cName' => t('Paymos'),
                'cDescription' => t('Paymos Crypto Payments settings'),
            ],
            '/dashboard/system/paymos/settings' => [
                'cName' => t('Paymos Settings'),
                'cDescription' => t('Configure Paymos API credentials, webhook secret, and default currency.'),
            ],
        ];

        foreach ($pages as $path => $meta) {
            $existing = Page::getByPath($path);
            if (!is_object($existing) || (method_exists($existing, 'isError') && $existing->isError())) {
                $page = SinglePage::add($path, $pkg);
                if (is_object($page) && method_exists($page, 'update')) {
                    $page->update($meta);
                }
            }
        }
    }

    private function registerDefaultConfig(): void
    {
        $config = $this->app->make('config');
        foreach (self::DEFAULT_CONFIG as $key => $value) {
            if ($config->get($key) === null) {
                $config->save($key, $value);
            }
        }
    }
}
