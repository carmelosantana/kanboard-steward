<?php
// On core Email, the button submits the form at the bottom of the layout.
$kit = ! empty($steward_test_email_kit);
$to = (string) ($steward_test_email_to ?? '');
?>
<fieldset class="steward-test-email">
    <legend><?= t('Test email') ?></legend>
    <div<?= $kit ? ' data-slot="test-action"' : '' ?>>
    <?php if ($to === ''): ?>
        <button type="button" class="btn" disabled><?= t('Send test email') ?></button>
        <p class="form-help"><?= t('Add an email address to your profile first') ?></p>
    <?php else: ?>
        <button type="submit" class="btn" form="steward-test-email-form"
            <?php if ($kit): ?>data-test-url="<?= $this->url->href('StewardTestEmailController', 'sendJson', ['plugin' => 'Steward']) ?>"<?php endif ?>><?= t('Send test email') ?></button>
        <p class="form-help"><?= t('Sends a short message to %s through the active email transport.', $this->text->e($to)) ?></p>
    <?php endif ?>
    <?php if ($kit): ?><output role="status"></output><?php endif ?>
    </div>
</fieldset>
