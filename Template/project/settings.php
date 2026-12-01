<?php
use Kanboard\Plugin\Steward\Model\ProjectPageSettings;

$panelLabels = [
    'header' => t('Header (name, tagline, links)'),
    'description' => t('Description'),
    'progress' => t('Progress'),
    'board' => t('Board snapshot'),
    'activity' => t('Recent activity'),
    'completed' => t('Recently completed'),
    'files' => t('Files'),
];
// Ticked panels first in their order, then the rest in the default order; the position column follows the rows.
$rows = array_merge($values['panels'], array_values(array_diff($home_panels, $values['panels'])));
$corePublic = ! empty($project['is_public']);
$toggles = [
    'public' => [
        t('Public page'),
        $corePublic
            ? t('The public page needs this project\'s public access, which also publishes the read-only board (with assignees), the RSS and iCal feeds and task pages (with comments and subtasks) to anyone who has its link. The public page never shows that link, but whoever already has it sees all of that.')
            : t('Turn on this project\'s public access first (Public access in this sidebar).'),
    ],
    'listed' => [t('Listed in the project directory'), t('Needs the public page and a project identifier.')],
    'show_names' => [t('Show names in public activity'), t('Shows each person\'s display name, never a username or email address.')],
];

$fieldErrors = array_diff_key($errors, ['form' => true]);
if (isset($fieldErrors['public_panels'])) {
    // Both panel selections are edited in the same table.
    $fieldErrors['panels'] = trim(($fieldErrors['panels'] ?? '').' '.$fieldErrors['public_panels']);
    unset($fieldErrors['public_panels']);
}
$invalidHomePanels = isset($errors['panels']) ? array_diff($values['panels'], $home_panels) : [];
$invalidLink = null;
if (isset($errors['links']) && count($values['links']) <= $links_max) {
    // The model reports the first rejected link. Find its editable field in the submitted rows.
    foreach ($values['links'] as $i => $link) {
        $label = is_string($link['label']) ? trim($link['label']) : '';
        if ($label === '' || preg_match('/^[^\x00-\x1F\x7F]*$/uD', $label) !== 1 || mb_strlen($label, 'UTF-8') > $label_max) {
            $invalidLink = [$i, 'label'];
            break;
        }
        $url = is_string($link['url']) ? trim($link['url']) : '';
        $parts = parse_url($url);
        if (strlen($url) > ProjectPageSettings::URL_MAX || preg_match('/[\s\x00-\x1F\x7F]/u', $url) !== 0
            || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || ($parts['host'] ?? '') === '') {
            $invalidLink = [$i, 'url'];
            break;
        }
    }
}
$fieldAttributes = static function (string $field) use ($fieldErrors): string {
    $id = 'steward-project-'.$field;
    return isset($fieldErrors[$field])
        ? 'aria-describedby="'.$id.'-desc '.$id.'-error" aria-invalid="true"'
        : 'aria-describedby="'.$id.'-desc"';
};
$errorPart = function (string $field) use ($fieldErrors): string {
    $error = $fieldErrors[$field] ?? '';
    return '<p class="form-errors" data-part="error" id="steward-project-'.$field.'-error"'
        .($error === '' ? ' hidden' : '').'>'.$this->text->e($error).'</p>';
};
$saveState = match (count($fieldErrors)) {
    0 => $errors === [] ? t('All changes saved') : t('Unsaved changes'),
    1 => t('1 field needs fixing'),
    default => t('%d fields need fixing', count($fieldErrors)),
};
?>
<div class="page-header">
    <h2><?= t('Project page') ?></h2>
</div>

<div data-slot="settings-page" data-layout="split" data-scope="project">
    <?php if ($errors !== []): ?>
        <p class="alert alert-error" role="alert"><?= t('Nothing was saved. Fix the fields below and save again.') ?></p>
    <?php endif ?>

    <form method="post" action="<?= $this->url->href('StewardProjectSettingsController', 'save', ['plugin' => 'Steward', 'project_id' => $project['id']]) ?>" autocomplete="off" data-settings-form>
        <?= $this->form->csrf() ?>
        <?= $this->form->hidden('project_id', ['project_id' => $project['id']]) ?>
        <?php if (isset($errors['form'])): ?>
            <p class="form-errors"><?= $this->text->e($errors['form']) ?></p>
        <?php endif ?>

        <section data-slot="settings-section" id="steward-project-header">
            <header><h3><?= t('Header') ?></h3></header>
            <div data-part="body">
                <div data-slot="setting" data-width="lg">
                    <?= $this->form->label(t('Tagline'), 'tagline') ?>
                    <p class="form-help" data-part="desc" id="steward-project-tagline-desc"><?= t('Plain text, one line, up to %d characters.', $tagline_max) ?></p>
                    <div data-part="control">
                        <?= $this->form->text('tagline', ['tagline' => is_string($values['tagline']) ? $values['tagline'] : ''], [], ['maxlength="'.$tagline_max.'"', $fieldAttributes('tagline')]) ?>
                        <?= $errorPart('tagline') ?>
                    </div>
                </div>

                <div data-slot="setting" data-width="full">
                    <span data-part="label" id="steward-project-links-label"><?= t('Links') ?></span>
                    <p class="form-help" data-part="desc" id="steward-project-links-desc"><?= t('Up to %d links, each with a label (up to %d characters) and an http:// or https:// address. Leave a row empty to drop it.', $links_max, $label_max) ?></p>
                    <div data-part="control" role="group" aria-labelledby="steward-project-links-label" aria-describedby="steward-project-links-desc">
                        <?php for ($i = 0; $i < $links_max; $i++): ?>
                            <?php $link = $values['links'][$i] ?? ['label' => '', 'url' => ''] ?>
                            <div class="steward-link-row">
                                <input type="text" name="link_label[<?= $i ?>]" id="form-link_label_<?= $i ?>" value="<?= $this->text->e(is_string($link['label'] ?? null) ? $link['label'] : '') ?>" maxlength="<?= $label_max ?>" placeholder="<?= t('Label') ?>" aria-label="<?= t('Link %d label', $i + 1) ?>"
                                    <?= $invalidLink === [$i, 'label'] ? $fieldAttributes('links') : '' ?>>
                                <input type="url" name="link_url[<?= $i ?>]" id="form-link_url_<?= $i ?>" value="<?= $this->text->e(is_string($link['url'] ?? null) ? $link['url'] : '') ?>" placeholder="https://" aria-label="<?= t('Link %d address', $i + 1) ?>"
                                    <?= $invalidLink === [$i, 'url'] ? $fieldAttributes('links') : '' ?>>
                            </div>
                        <?php endfor ?>
                        <?= $errorPart('links') ?>
                    </div>
                </div>
            </div>
        </section>

        <section data-slot="settings-section" id="steward-project-panels">
            <header><h3><?= t('Panels') ?></h3></header>
            <div data-part="body">
                <div data-slot="setting" data-width="full">
                    <span data-part="label" id="steward-project-panels-label"><?= t('Panels') ?></span>
                    <p class="form-help" data-part="desc" id="steward-project-panels-desc"><?= t('Panels show in position order, lowest first, on Home and on the public page.') ?></p>
                    <div data-part="control" role="group" aria-labelledby="steward-project-panels-label" aria-describedby="steward-project-panels-desc">
                        <table class="table-small">
                            <thead>
                                <tr>
                                    <th><?= t('Panel') ?></th>
                                    <th><?= t('Home') ?></th>
                                    <th><?= t('Public page') ?></th>
                                    <th><?= t('Position') ?></th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($rows as $position => $panel): ?>
                                <?php $name = $this->text->e($panel) ?>
                                <tr>
                                    <td><?= $this->text->e($panelLabels[$panel] ?? $panel) ?></td>
                                    <td><input type="checkbox" name="panels[<?= $name ?>]" value="1" aria-label="<?= t('Show on Home') ?>" <?= in_array($panel, $values['panels'], true) ? 'checked' : '' ?>
                                        <?= in_array($panel, $invalidHomePanels, true) ? $fieldAttributes('panels') : '' ?>></td>
                                    <td>
                                        <?php if (in_array($panel, $public_panels, true)): ?>
                                            <input type="checkbox" name="public_panels[<?= $name ?>]" value="1" aria-label="<?= t('Show on the public page') ?>" <?= in_array($panel, $values['public_panels'], true) ? 'checked' : '' ?>>
                                        <?php else: ?>
                                            <span class="form-help"><?= t('Never public') ?></span>
                                        <?php endif ?>
                                    </td>
                                    <td><input type="number" name="order[<?= $name ?>]" value="<?= $position + 1 ?>" min="1" max="<?= count($rows) ?>" aria-label="<?= t('Position') ?>"></td>
                                </tr>
                            <?php endforeach ?>
                            </tbody>
                        </table>
                        <?= $errorPart('panels') ?>
                    </div>
                </div>
            </div>
        </section>

        <section data-slot="settings-section" id="steward-project-public-page">
            <header><h3><?= t('Public page') ?></h3></header>
            <div data-part="body">
                <?php foreach ($toggles as $name => [$label, $description]): ?>
                    <?php $disabled = $name === 'public' && ! $corePublic ?>
                    <div data-slot="setting" data-kind="toggle">
                        <?= $this->form->label($label, $name) ?>
                        <p class="form-help" data-part="desc" id="steward-project-<?= $name ?>-desc"><?= $description ?></p>
                        <div data-part="control">
                            <input type="checkbox" role="switch" data-slot="switch" name="<?= $name ?>" id="form-<?= $name ?>" value="1"
                                <?= $fieldAttributes($name) ?> <?= $disabled ? 'disabled' : ($values[$name] === true ? 'checked' : '') ?>>
                            <?php if ($disabled && ! empty($public_returns)): ?>
                                <p class="alert alert-info"><?= t('The public page will come back if public access is turned on again.') ?></p>
                            <?php endif ?>
                            <?= $errorPart($name) ?>
                        </div>
                    </div>
                <?php endforeach ?>
            </div>
        </section>

        <div class="form-actions" data-slot="save-bar">
            <span data-part="state" role="status"><?= $saveState ?></span>
            <button type="reset" class="btn" data-action="discard"><?= t('Discard') ?></button>
            <button type="submit" class="btn btn-blue"><?= t('Save') ?></button>
        </div>
    </form>
</div>
