<?php

declare(strict_types=1);

namespace Concrete\Package\PaymosPayments\Controller\SinglePage\Dashboard\System;

defined('C5_EXECUTE') or die('Access Denied.');

use Concrete\Core\Page\Controller\DashboardPageController;

/**
 * Redirects /dashboard/system/paymos to /dashboard/system/paymos/settings.
 */
class Paymos extends DashboardPageController
{
    public function view()
    {
        return $this->buildRedirect('/dashboard/system/paymos/settings');
    }
}
