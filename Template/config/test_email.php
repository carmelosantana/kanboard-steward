<?php
// On core Email, the button submits the form at the bottom of the layout.
$kit = ! empty($steward_test_email_kit);
$to = (string) ($steward_test_email_to ?? '');
?>
<?php if (!$kit): ?>
<fieldset class="steward-test-email">
    <legend><?= t('Test email') ?></legend>
<?php endif ?>
<div<?= $kit ? ' data-slot="test-action"' : '' ?>>
    <?php if ($to === ''): ?>
        <button type="button" class="btn" aria-describedby="steward-test-email-desc" disabled><?= t('Send test email') ?></button>
    <?php else: ?>
        <button type="submit" class="btn" form="steward-test-email-form" aria-describedby="steward-test-email-desc"
            <?php if ($kit): ?>data-test-url="<?= $this->url->href('StewardTestEmailController', 'sendJson', ['plugin' => 'Steward']) ?>"<?php endif ?>><?= t('Send test email') ?></button>
    <?php endif ?>
    <p class="form-help" data-part="desc" id="steward-test-email-desc">
        <?= $to === '' ? t('Add an email address to your profile first')
            : t('Sends a short message to %s through the active email transport.', $this->text->e($to)) ?>
    </p>
    <?php if ($kit): ?><output role="status"></output><?php endif ?>
</div>
<?php if (!$kit): ?>
</fieldset>
<?php endif ?>
