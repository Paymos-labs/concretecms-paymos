<?php

defined('C5_EXECUTE') or die('Access Denied.');

/**
 * @var \Concrete\Core\Form\Service\Form $form
 * @var string $amount
 * @var string $currency
 * @var string $network
 * @var string $description
 * @var string $orderIdPrefix
 * @var string $buttonLabel
 * @var string $buttonClass
 * @var array<string, string> $cryptoCurrencies
 * @var array<string, string> $fiatCurrencies
 * @var array<string, string> $networkOptions
 */
?>

<div class="mb-3">
    <label for="paymos-amount" class="form-label"><?= h(t('Amount')) ?> <span class="text-danger">*</span></label>
    <?= $form->text('amount', $amount ?? '', [
        'id' => 'paymos-amount',
        'required' => 'required',
        'placeholder' => '49.00',
        'maxlength' => 40,
    ]) ?>
    <div class="form-text"><?= h(t('Positive decimal amount (for example 49.00 or 0.25).')) ?></div>
</div>

<div class="mb-3">
    <label for="paymos-currency" class="form-label"><?= h(t('Currency')) ?> <span class="text-danger">*</span></label>
    <select id="paymos-currency" name="currency" class="form-select">
        <optgroup label="<?= h(t('Fiat Currencies (45)')) ?>">
            <?php foreach (($fiatCurrencies ?? []) as $code => $label): ?>
                <option value="<?= h($code) ?>" <?= (($currency ?? 'USD') === $code) ? 'selected' : '' ?>>
                    <?= h($label) ?>
                </option>
            <?php endforeach; ?>
        </optgroup>
        <optgroup label="<?= h(t('Crypto Assets (4 Stablecoins + Gold-Backed XAUT)')) ?>">
            <?php foreach (($cryptoCurrencies ?? []) as $code => $label): ?>
                <option value="<?= h($code) ?>" <?= (($currency ?? 'USD') === $code) ? 'selected' : '' ?>>
                    <?= h($label) ?>
                </option>
            <?php endforeach; ?>
        </optgroup>
    </select>
</div>

<div class="mb-3">
    <label for="paymos-network" class="form-label"><?= h(t('Deposit Network (Crypto Only)')) ?></label>
    <?= $form->select('network', $networkOptions ?? ['' => t('Customer chooses at checkout')], $network ?? '', [
        'id' => 'paymos-network',
    ]) ?>
    <div class="form-text">
        <?= h(t('Optional for crypto assets (13 deposit networks; NEAR and SUI are deposit-only). Automatically omitted for fiat invoices.')) ?>
    </div>
</div>

<div class="mb-3">
    <label for="paymos-description" class="form-label"><?= h(t('Item Description')) ?></label>
    <?= $form->text('description', $description ?? '', [
        'id' => 'paymos-description',
        'placeholder' => t('Pro License'),
        'maxlength' => 200,
    ]) ?>
</div>

<div class="mb-3">
    <label for="paymos-order-prefix" class="form-label"><?= h(t('Order ID Prefix')) ?></label>
    <?= $form->text('orderIdPrefix', $orderIdPrefix ?? 'concrete-', [
        'id' => 'paymos-order-prefix',
        'placeholder' => 'concrete-',
        'maxlength' => 64,
    ]) ?>
    <div class="form-text"><?= h(t('A unique random suffix is appended server-side and signed on each page render.')) ?></div>
</div>

<div class="mb-3">
    <label for="paymos-button-label" class="form-label"><?= h(t('Button Label')) ?> <span class="text-danger">*</span></label>
    <?= $form->text('buttonLabel', $buttonLabel ?? t('Pay with Paymos'), [
        'id' => 'paymos-button-label',
        'required' => 'required',
        'maxlength' => 120,
    ]) ?>
</div>

<div class="mb-3">
    <label for="paymos-button-class" class="form-label"><?= h(t('Button CSS Classes')) ?></label>
    <?= $form->text('buttonClass', $buttonClass ?? 'btn btn-primary paymos-pay-btn', [
        'id' => 'paymos-button-class',
        'maxlength' => 120,
    ]) ?>
</div>
