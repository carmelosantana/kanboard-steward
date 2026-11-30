<?php
$images = [
    'logo' => [
        'url' => $logo_url,
        'title' => t('Logo'),
        'upload' => t('Upload a logo'),
        'description' => t('PNG, JPEG, WebP or GIF, up to 2 MB. Scaled to fit 512×128.'),
        'current' => t('Current logo'),
        'remove' => t('Remove the logo'),
        'remove_desc' => t('Clear the saved logo when you save. Upload a new logo to replace it.'),
    ],
    'favicon' => [
        'url' => $favicon_url,
        'title' => t('Favicon'),
        'upload' => t('Upload a favicon'),
        'description' => t('PNG, JPEG, WebP or GIF, up to 2 MB. Cropped to a square, 32×32 and 180×180. SVG and ICO are not accepted.'),
        'current' => t('Current favicon'),
        'remove' => t('Remove the favicon'),
        'remove_desc' => t('Restore Kanboard’s favicon when you save. Upload a new favicon to replace it.'),
    ],
];
?>
<div class="page-header">
    <h2><?= t('Branding') ?></h2>
</div>

<div data-slot="settings-page" data-layout="split">
    <form method="post" enctype="multipart/form-data" action="<?= $this->url->href('StewardBrandingController', 'save', ['plugin' => 'Steward']) ?>" autocomplete="off" data-settings-form>
        <?= $this->form->csrf() ?>

        <section data-slot="settings-section" id="steward-branding-site">
            <header><h3><?= t('Site identity') ?></h3></header>
            <div data-part="body">
                <div data-slot="setting" data-width="md">
                    <?= $this->form->label(t('Site name'), 'steward_site_name') ?>
                    <p class="form-help" data-part="desc" id="steward-site-name-desc"><?= t('Plain text, up to %d characters. Leave empty to keep "Kanboard".', (int) $max_length) ?></p>
                    <div data-part="control">
                        <?= $this->form->text('steward_site_name', $values, [], ['maxlength="'.(int) $max_length.'"', 'aria-describedby="steward-site-name-desc"']) ?>
                        <p data-part="error" hidden></p>
                    </div>
                </div>
            </div>
        </section>

        <?php foreach ($images as $slot => $image): ?>
            <section data-slot="settings-section" id="steward-branding-<?= $slot ?>">
                <header><h3><?= $image['title'] ?></h3></header>
                <div data-part="body">
                    <div data-slot="setting" data-width="lg">
                        <?= $this->form->label($image['upload'], $slot) ?>
                        <p class="form-help" data-part="desc" id="steward-<?= $slot ?>-desc"><?= $image['description'] ?></p>
                        <div data-part="control">
                            <?php if ($image['url'] !== ''): ?>
                                <p><img src="<?= $this->text->e($image['url']) ?>" alt="<?= $image['current'] ?>"
                                        <?php if ($slot === 'logo'): ?>class="steward-branding-preview"<?php else: ?>width="32" height="32"<?php endif ?>></p>
                            <?php endif ?>
                            <input type="file" name="<?= $slot ?>" id="form-<?= $slot ?>" aria-describedby="steward-<?= $slot ?>-desc">
                            <p data-part="error" hidden></p>
                        </div>
                    </div>
                    <?php if ($image['url'] !== ''): ?>
                        <div data-slot="setting" data-kind="toggle" data-width="sm">
                            <?= $this->form->label($image['remove'], $slot.'_remove') ?>
                            <p class="form-help" data-part="desc" id="steward-<?= $slot ?>-remove-desc"><?= $image['remove_desc'] ?></p>
                            <div data-part="control">
                                <input type="checkbox" name="<?= $slot ?>_remove" id="form-<?= $slot ?>_remove" value="1" role="switch" data-slot="switch"
                                       aria-describedby="steward-<?= $slot ?>-remove-desc">
                            </div>
                        </div>
                    <?php endif ?>
                </div>
            </section>
        <?php endforeach ?>

        <div class="form-actions" data-slot="save-bar">
            <span data-part="state" role="status"><?= t('All changes saved') ?></span>
            <button type="reset" class="btn" data-action="discard"><?= t('Discard') ?></button>
            <button type="submit" class="btn btn-blue"><?= t('Save') ?></button>
        </div>
    </form>

    <?php if (! empty($shadcn_import)): ?>
        <section data-slot="settings-section" id="steward-branding-import" data-own-actions>
            <header><h3><?= t('Import existing branding') ?></h3></header>
            <div data-part="body">
                <form method="post" action="<?= $this->url->href('StewardBrandingController', 'import', ['plugin' => 'Steward']) ?>">
                    <?= $this->form->csrf() ?>
                    <div data-slot="setting" data-kind="action" data-width="full">
                        <span data-part="label"><?= t('ShadcnTheme') ?></span>
                        <p class="form-help" data-part="desc" id="steward-shadcn-import-desc"><?= t('Import the logo or favicon into an empty Steward slot. Importing converts images to PNG; SVG files cannot be imported.') ?></p>
                        <div data-part="control">
                            <button type="submit" class="btn" aria-describedby="steward-shadcn-import-desc"><?= t('Import from ShadcnTheme') ?></button>
                        </div>
                    </div>
                </form>
            </div>
        </section>
    <?php endif ?>
</div>
