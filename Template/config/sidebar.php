<li <?= $this->app->checkMenuSelection('StewardSettingsController', 'show', 'Steward') ?>>
    <?= $this->url->link('Steward', 'StewardSettingsController', 'show', ['plugin' => 'Steward']) ?>
</li>
<li <?= $this->app->checkMenuSelection('StewardAuditController', 'index', 'Steward') ?>>
    <?= $this->url->link(t('Steward · Audit log'), 'StewardAuditController', 'index', ['plugin' => 'Steward']) ?>
</li>
<?php if ($this->app->stewardFeatures->isEnabled('branding')): ?>
<li <?= $this->app->checkMenuSelection('StewardBrandingController', 'show', 'Steward') ?>>
    <?= $this->url->link(t('Steward · Branding'), 'StewardBrandingController', 'show', ['plugin' => 'Steward']) ?>
</li>
<?php endif ?>
<?php if ($this->app->stewardFeatures->isEnabled('banner')): ?>
<li <?= $this->app->checkMenuSelection('StewardBannerController', 'show', 'Steward') ?>>
    <?= $this->url->link(t('Steward · Banner'), 'StewardBannerController', 'show', ['plugin' => 'Steward']) ?>
</li>
<?php endif ?>
