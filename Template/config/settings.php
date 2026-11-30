<?php
$featuresInfo = [
    'markdown' => [t('Markdown'), t('Enable heading links, task lists, code highlighting and Mermaid diagrams in Markdown.')],
    'switching' => [t('User switching'), t('Allow administrators to switch into an active non-admin user’s session for troubleshooting.')],
    'branding' => [t('Branding'), t('Use a custom site name, logo and favicon in Kanboard.')],
    'project_pages' => [t('Project pages'), t('Give project managers a configurable Home page for their project.')],
    'public_pages' => [t('Public pages'), t('Let project managers publish a read-only project page when public access is enabled.')],
    'explore' => [t('Explore'), t('Show a public directory of projects that opt into being listed.')],
    'test_email' => [t('Test email'), t('Let administrators send a test message to their profile email address.')],
    'banner' => [t('Announcement banner'), t('Show a scheduled announcement to signed-in users and optionally on public pages.')],
    'login_links' => [t('Sign-in links'), t('Admins can create a one-time link that signs a user in once, within %d minutes.',
        intdiv(\Kanboard\Plugin\Steward\Model\LoginLinks::LIFETIME, 60))],
];
$sources = [
    'switching' => $switching_forced_off
        ? t('Switching is disabled by STEWARD_DISABLE_SWITCHING or reverse-proxy authentication, whatever this switch says.') : '',
    'login_links' => $login_links_forced_off
        ? t('Sign-in links are disabled by STEWARD_DISABLE_LOGIN_LINKS or reverse-proxy authentication, whatever this switch says.') : '',
];
?>
<div class="page-header">
    <h2>Steward</h2>
</div>

<div data-slot="settings-page" data-layout="indexed">
    <div data-slot="settings-intro">
        <p><?= t('Choose the Steward features and audit retention for this Kanboard instance.') ?></p>
    </div>
    <nav data-slot="settings-index" aria-label="<?= t('Steward settings sections') ?>"></nav>

    <form method="post" action="<?= $this->url->href('StewardSettingsController', 'save', ['plugin' => 'Steward']) ?>" autocomplete="off" data-settings-form>
        <?= $this->form->csrf() ?>

        <?php foreach ($features as $feature): ?>
            <?php
            $key = 'steward_'.$feature;
            $field = $this->text->e($key);
            [$label, $description] = $featuresInfo[$feature] ?? [$feature, ''];
            $source = $sources[$feature] ?? '';
            ?>
            <section data-slot="settings-section" id="steward-feature-<?= $this->text->e($feature) ?>">
                <header><h3><?= $this->text->e($label) ?></h3></header>
                <div data-part="body">
                    <div data-slot="setting" data-kind="toggle" data-width="sm">
                        <?= $this->form->label($label, $field) ?>
                        <p class="form-help" data-part="desc" id="<?= $field ?>-desc">
                            <?= $description ?>
                            <?php if ($source !== ''): ?>
                                <span data-part="source"><?= $source ?></span>
                            <?php endif ?>
                        </p>
                        <div data-part="control">
                            <input type="hidden" name="<?= $field ?>" value="0">
                            <input type="checkbox" name="<?= $field ?>" id="form-<?= $field ?>" value="1" role="switch" data-slot="switch"
                                   aria-describedby="<?= $field ?>-desc" <?= ($values[$key] ?? '0') === '1' ? 'checked' : '' ?>>
                        </div>
                    </div>

                    <?php if ($feature === 'switching'): ?>
                        <div data-slot="setting" data-width="xs">
                            <?= $this->form->label(t('Idle timeout'), 'steward_switch_idle_minutes') ?>
                            <p class="form-help" data-part="desc" id="steward-idle-desc"><?= t('End a switched session after this much inactivity. 5 to 480.') ?></p>
                            <div data-part="control">
                                <span data-part="with-unit">
                                    <?= $this->form->number('steward_switch_idle_minutes', $values, [], ['min="5"', 'max="480"', 'aria-describedby="steward-idle-desc"']) ?>
                                    <?= t('minutes') ?>
                                </span>
                                <p data-part="error" hidden></p>
                            </div>
                        </div>
                    <?php endif ?>
                </div>
            </section>
        <?php endforeach ?>

        <section data-slot="settings-section" id="steward-audit-retention">
            <header><h3><?= t('Audit log') ?></h3></header>
            <div data-part="body">
                <div data-slot="setting" data-width="xs">
                    <?= $this->form->label(t('Retention'), 'steward_audit_retention_days') ?>
                    <p class="form-help" data-part="desc" id="steward-retention-desc"><?= t('Keep audit entries for this long. 7 to 3650.') ?></p>
                    <div data-part="control">
                        <span data-part="with-unit">
                            <?= $this->form->number('steward_audit_retention_days', $values, [], ['min="7"', 'max="3650"', 'aria-describedby="steward-retention-desc"']) ?>
                            <?= t('days') ?>
                        </span>
                        <p data-part="error" hidden></p>
                    </div>
                </div>
            </div>
        </section>

        <div class="form-actions" data-slot="save-bar">
            <span data-part="state" role="status"><?= t('All changes saved') ?></span>
            <button type="reset" class="btn" data-action="discard"><?= t('Discard') ?></button>
            <button type="submit" class="btn btn-blue"><?= t('Save') ?></button>
        </div>
    </form>

    <?php if ($this->app->stewardFeatures->isEnabled('test_email')): ?>
        <section data-slot="settings-section" id="steward-email-delivery-check" data-own-actions>
            <header><h3><?= t('Email delivery check') ?></h3></header>
            <div data-part="body">
                <form id="steward-test-email-form" method="post" action="<?= $this->url->href('StewardTestEmailController', 'send', ['plugin' => 'Steward']) ?>">
                    <input type="hidden" name="csrf_token" value="<?= $this->text->e($this->app->token->getReusableCSRFToken()) ?>">
                    <?= $this->render('Steward:config/test_email', [
                        'steward_test_email_to' => $steward_test_email_to ?? '',
                        'steward_test_email_kit' => true,
                    ]) ?>
                </form>
            </div>
        </section>
    <?php endif ?>
</div>
