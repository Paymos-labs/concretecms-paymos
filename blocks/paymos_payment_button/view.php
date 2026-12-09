<?php

defined('C5_EXECUTE') or die('Access Denied.');

/**
 * @var bool $canRender
 * @var bool $isEditMode
 * @var string $editModeNotice
 * @var string $checkoutUrl
 * @var string $amount
 * @var string $currency
 * @var string $network
 * @var string $description
 * @var string $orderId
 * @var string $paymosSig
 * @var string $buttonLabel
 * @var string $buttonClass
 * @var \Concrete\Core\Validation\CSRF\Token|null $token
 */

if (empty($canRender) || empty($paymosSig)) {
    if (!empty($isEditMode)) {
        $notice = isset($editModeNotice) && is_string($editModeNotice) && $editModeNotice !== ''
            ? $editModeNotice
            : t('Paymos Payment Button: configure API credentials in Dashboard -> System & Settings -> Paymos Settings.');
        ?>
        <div class="ccm-edit-mode-disabled-item paymos-payment-button-placeholder">
            <?= h($notice) ?>
        </div>
        <?php
    }
    return;
}
?>
<form method="post" action="<?= h($checkoutUrl) ?>" class="paymos-checkout-form">
    <?php
    if (isset($token) && is_object($token) && method_exists($token, 'output')) {
        $token->output('paymos_checkout');
    }
    ?>
    <input type="hidden" name="amount" value="<?= h($amount) ?>">
    <input type="hidden" name="currency" value="<?= h($currency) ?>">
    <?php if ($network !== ''): ?>
        <input type="hidden" name="network" value="<?= h($network) ?>">
    <?php endif; ?>
    <?php if ($description !== ''): ?>
        <input type="hidden" name="description" value="<?= h($description) ?>">
    <?php endif; ?>
    <?php if ($orderId !== ''): ?>
        <input type="hidden" name="order_id" value="<?= h($orderId) ?>">
    <?php endif; ?>
    <input type="hidden" name="paymos_sig" value="<?= h($paymosSig) ?>">
    <button type="submit" class="<?= h($buttonClass) ?>">
        <?= h($buttonLabel) ?>
    </button>
</form>
