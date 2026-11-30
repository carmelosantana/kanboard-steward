<?php
$schedule = [
    'steward_banner_start' => [t('Start'), t('Date and time in your timezone. Leave empty to start now.')],
    'steward_banner_end' => [t('End'), t('Date and time in your timezone. Leave empty to keep the banner visible indefinitely.')],
];
$dateFormat = $this->app->dateParser->getUserDateTimeFormat();
$formatted = $this->app->dateParser->format($values, array_keys($schedule), $dateFormat);
$visibility = [
    'steward_banner_login' => [t('Show on the login page'), t('Display the announcement above the sign-in form.')],
    'steward_banner_public' => [t('Show on public pages'), t('Display the announcement on Steward’s public project pages and directory.')],
    'steward_banner_dismissible' => [t('Allow dismissal'), t('Signed-in users can dismiss the banner. Editing its message, level or schedule shows it again.')],
];
?>
<div class="page-header">
    <h2><?= t('Announcement banner') ?></h2>
</div>

<div data-slot="settings-page" data-layout="split">
    <div data-slot="settings-intro">
        <p><?= t('The announcement appears on signed-in pages during its scheduled time.') ?></p>
    </div>
    <form method="post" action="<?= $this->url->href('StewardBannerController', 'save', ['plugin' => 'Steward']) ?>" autocomplete="off" data-settings-form>
        <?= $this->form->csrf() ?>

        <section data-slot="settings-section" id="steward-banner-content">
            <header><h3><?= t('Message') ?></h3></header>
            <div data-part="body">
                <div data-slot="setting" data-width="full">
                    <?= $this->form->label(t('Message'), 'steward_banner_message') ?>
                    <p class="form-help" data-part="desc" id="steward-banner-message-desc"><?= t('One line, up to %d characters. Allowed: *emphasis*, **strong**, `code` and [links](https://example.com) to http or https addresses; anything else shows as typed. Leave empty to show no banner.', (int) $max_length) ?></p>
                    <div data-part="control">
                        <?= $this->form->textarea('steward_banner_message', $values, [], ['maxlength="'.(int) $max_length.'"', 'rows="3"', 'aria-describedby="steward-banner-message-desc"']) ?>
                        <p data-part="error" hidden></p>
                    </div>
                </div>
                <div data-slot="setting" data-width="sm">
                    <?= $this->form->label(t('Level'), 'steward_banner_level') ?>
                    <p class="form-help" data-part="desc" id="steward-banner-level-desc"><?= t('Use Information for routine notices or Warning for issues that need attention.') ?></p>
                    <div data-part="control">
                        <?= $this->form->select('steward_banner_level', $levels, $values, [], ['aria-describedby="steward-banner-level-desc"']) ?>
                        <p data-part="error" hidden></p>
                    </div>
                </div>
            </div>
        </section>

        <section data-slot="settings-section" id="steward-banner-schedule">
            <header><h3><?= t('Schedule') ?></h3></header>
            <div data-part="body">
                <?php foreach ($schedule as $key => [$label, $description]): ?>
                    <div data-slot="setting" data-width="md">
                        <?= $this->form->label($label, $key) ?>
                        <p class="form-help" data-part="desc" id="<?= $key ?>-desc"><?= $description ?></p>
                        <div data-part="control">
                            <?= $this->form->text($key, $formatted, [], [
                                'placeholder="'.$this->text->e(date($dateFormat)).'"',
                                'aria-describedby="'.$key.'-desc"',
                            ], 'form-datetime') ?>
                            <p data-part="error" hidden></p>
                        </div>
                    </div>
                <?php endforeach ?>
            </div>
        </section>

        <section data-slot="settings-section" id="steward-banner-visibility">
            <header><h3><?= t('Where it shows') ?></h3></header>
            <div data-part="body">
                <?php foreach ($visibility as $key => [$label, $description]): ?>
                    <div data-slot="setting" data-kind="toggle" data-width="sm">
                        <?= $this->form->label($label, $key) ?>
                        <p class="form-help" data-part="desc" id="<?= $key ?>-desc"><?= $description ?></p>
                        <div data-part="control">
                            <input type="hidden" name="<?= $key ?>" value="0">
                            <input type="checkbox" name="<?= $key ?>" id="form-<?= $key ?>" value="1" role="switch" data-slot="switch"
                                   aria-describedby="<?= $key ?>-desc" <?= $values[$key] === '1' ? 'checked' : '' ?>>
                        </div>
                    </div>
                <?php endforeach ?>
            </div>
        </section>

        <div class="form-actions" data-slot="save-bar">
            <span data-part="state" role="status"><?= t('All changes saved') ?></span>
            <button type="reset" class="btn" data-action="discard"><?= t('Discard') ?></button>
            <button type="submit" class="btn btn-blue"><?= t('Save') ?></button>
        </div>
    </form>
</div>
