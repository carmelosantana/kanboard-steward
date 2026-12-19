<?php
namespace Kanboard\Plugin\Steward\Model;

use Kanboard\Core\Base;

/** Saves the feature switches and numbers of Settings → Steward, and audits which ones changed. */
class SettingsWriter extends Base
{
    /** Keys that SettingsSchema::filter() does not pass are ignored. False when the save fails. */
    public function save(array $values): bool
    {
        $clean = SettingsSchema::filter($values);
        $defaults = SettingsSchema::defaults();
        $changed = [];
        foreach ($clean as $key => $value) {
            if ((string) $this->configModel->get($key, $defaults[$key]) !== $value) {
                $changed[] = $key;
            }
        }
        if (! $this->configModel->save($clean)) {
            return false;
        }
        // Key names only, never values. Written after save() has closed its transaction.
        if ($changed !== []) {
            $this->container['stewardAudit']->logInternal('settings.changed', (int) $this->userSession->getId(), null, ['keys' => $changed]);
        }
        return true;
    }
}
