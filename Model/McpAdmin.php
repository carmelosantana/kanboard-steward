<?php
namespace Kanboard\Plugin\Steward\Model;

use DateTimeImmutable;
use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Model\UserModel;

/** MCP handlers for steward_status and steward_site: app admins only, like the settings pages they mirror. */
class McpAdmin extends McpHandlers
{
    /**
     * Features an agent may switch. The others stay with a person: they let someone act as another user, sign in
     * without a password, or put pages on the internet. Checked here, not only by the manifest's enum.
     */
    private const FEATURES = ['markdown', 'branding', 'project_pages', 'test_email', 'banner'];

    /** Argument => SettingsSchema::BANNER key. */
    private const BANNER = [
        'message' => 'steward_banner_message',
        'level' => 'steward_banner_level',
        'start' => 'steward_banner_start',
        'end' => 'steward_banner_end',
        'dismissible' => 'steward_banner_dismissible',
        'show_on_login' => 'steward_banner_login',
        'show_on_public' => 'steward_banner_public',
    ];
    /** Banner fields that decide what people read and when. */
    private const BANNER_TEXT = ['steward_banner_message', 'steward_banner_level', 'steward_banner_start', 'steward_banner_end'];

    private const ROWS = 25;
    private const ROWS_MAX = 100;
    private const EVENTS_MAX = 200;
    private const DETAILS_MAX = 1000;

    public function settings(): array
    {
        $this->requireAdmin();
        $features = $this->container['stewardFeatures'];
        $branding = $this->container['stewardBranding'];
        $retention = 'steward_audit_retention_days';
        return [
            'features' => array_combine(SettingsSchema::FEATURES, array_map($features->isEnabled(...), SettingsSchema::FEATURES)),
            'forced_off' => array_values(array_filter(SettingsSchema::FEATURES, $features->forcedOff(...))),
            'site_name' => $this->hideTokens($branding->siteName()),
            'has_logo' => $branding->imageUrl('logo') !== '',
            'has_favicon' => $branding->imageUrl('favicon32') !== '',
            'banner' => $this->banner(),
            'audit_retention_days' => (int) $this->configModel->get($retention, SettingsSchema::defaults()[$retention]),
            'settings_url' => $this->pageUrl('StewardSettingsController', 'show'),
        ];
    }

    public function audit(array $args): array
    {
        $this->requireAdmin();
        $this->timezoneModel->setCurrentTimezone();
        $from = $this->day($args, 'start_date');
        $to = $this->day($args, 'end_date');
        if ($from !== null && $to !== null && $to < $from) {
            throw new InvalidArgumentException('end_date is before start_date.');
        }
        $filters = [
            'event' => $args['event'] ?? '',
            'user_id' => $args['user_id'] ?? '',
            'from' => $from?->getTimestamp() ?? '',
            'to' => $to !== null ? $to->modify('+1 day')->getTimestamp() - 1 : '',
        ];
        $limit = max(1, min(self::ROWS_MAX, $args['limit'] ?? self::ROWS));
        $offset = max(0, $args['offset'] ?? 0);

        $audit = $this->container['stewardAudit'];
        $total = $audit->count($filters);
        $rows = $audit->find($filters, $limit, $offset);
        // AuditLog answers a failed read with an empty list, which must not pass for "nothing happened".
        if ($rows === [] && $offset < $total) {
            throw new InvalidArgumentException('The audit log could not be read. Try again, or look in the server log.');
        }
        $users = $this->usernames($rows);
        $next = $offset + count($rows);
        return [
            'rows' => array_map(fn (array $row) => $this->auditRow($row, $users), $rows),
            'total' => $total,
            'events' => array_slice($audit->events(), 0, self::EVENTS_MAX),
            'next_offset' => $rows !== [] && $next < $total ? $next : null,
        ];
    }

    public function setSiteName(array $args): array
    {
        $this->requireAdmin();
        $this->requireFeature('branding', 'Branding');
        $this->container['stewardBranding']->setSiteName($args['site_name']);
        return ['site_name' => $this->hideTokens($this->container['stewardBranding']->siteName())];
    }

    public function setBanner(array $args): array
    {
        $this->requireAdmin();
        $this->requireFeature('banner', 'Announcement banner');
        $args = array_intersect_key($args, self::BANNER);
        if ($args === []) {
            throw new InvalidArgumentException('Send at least one banner field to change.');
        }
        $stored = $this->container['stewardBanner']->settings();
        $values = $stored;
        foreach ($args as $name => $value) {
            $values[self::BANNER[$name]] = match (true) {
                $name === 'start' || $name === 'end' => self::timestamp($name, $value),
                is_bool($value) => $value ? '1' : '0',
                default => trim($value),
            };
        }
        // People who are not signed in read the login page and public pages, so what they see there is a person's decision.
        $text = array_flip(self::BANNER_TEXT);
        if (($args['show_on_login'] ?? false) || ($args['show_on_public'] ?? false)
            || (self::showsToStrangers($values) && array_intersect_key($values, $text) !== array_intersect_key($stored, $text))) {
            throw new InvalidArgumentException('Only a person can show a banner on the login page or public pages, or change one that is set to show there: '
                .$this->pageUrl('StewardBannerController', 'show'));
        }
        // The stored times and the parsed ones are Unix timestamps already.
        $error = $this->container['stewardBanner']->change($values, fn (string $time) => (int) $time);
        if ($error !== null) {
            throw new InvalidArgumentException($error);
        }
        $this->memoryCache->flush();
        return $this->banner();
    }

    public function setFeature(array $args): array
    {
        $this->requireAdmin();
        ['feature' => $feature, 'enabled' => $enabled] = $args;
        if (! in_array($feature, self::FEATURES, true)) {
            throw new InvalidArgumentException('An agent can switch '.implode(', ', self::FEATURES)
                .'. A person switches the other features in '.$this->pageUrl('StewardSettingsController', 'show'));
        }
        $features = $this->container['stewardFeatures'];
        if ($feature === 'banner' && $enabled && ! $features->isEnabled('banner')) {
            $banner = $this->container['stewardBanner']->settings();
            if (trim($banner['steward_banner_message']) !== '' && self::showsToStrangers($banner)) {
                throw new InvalidArgumentException('The stored banner is set to show on the login page or public pages, so a person turns it on: '
                    .$this->pageUrl('StewardSettingsController', 'show'));
            }
        }
        if (! (new SettingsWriter($this->container))->save([SettingsSchema::featureKey($feature) => $enabled])) {
            throw new InvalidArgumentException('Kanboard could not save the setting.');
        }
        $this->memoryCache->flush();
        return ['feature' => $feature, 'enabled' => $features->isEnabled($feature)];
    }

    public function sendTestEmail(): array
    {
        $this->requireAdmin();
        $this->requireFeature('test_email', 'Test email');
        return (new TestEmail($this->container))->sendToSelf();
    }

    private function requireAdmin(): void
    {
        $this->requireSession();
        if (! $this->userSession->isAdmin()) {
            throw new AccessDeniedException('Access denied');
        }
    }

    private function banner(): array
    {
        $this->timezoneModel->setCurrentTimezone();
        $stored = $this->container['stewardBanner']->settings();
        $time = fn (string $key) => (int) $stored[$key] > 0 ? date('c', (int) $stored[$key]) : null;
        return [
            'message' => $this->hideTokens($stored['steward_banner_message']),
            'level' => $stored['steward_banner_level'],
            'start' => $time('steward_banner_start'),
            'end' => $time('steward_banner_end'),
            'dismissible' => $stored['steward_banner_dismissible'] === '1',
            'show_on_login' => $stored['steward_banner_login'] === '1',
            'show_on_public' => $stored['steward_banner_public'] === '1',
            'showing_now' => $this->container['stewardBanner']->current() !== null,
        ];
    }

    private static function showsToStrangers(array $banner): bool
    {
        return $banner['steward_banner_login'] === '1' || $banner['steward_banner_public'] === '1';
    }

    /** A Unix timestamp as Banner stores it, '' for no limit. */
    private static function timestamp(string $name, string $value): string
    {
        if ($value === '') {
            return '';
        }
        if (preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d(:\d\d)?(?:Z|[+-]\d\d:\d\d)$/D', $value, $m) === 1) {
            $time = DateTimeImmutable::createFromFormat(isset($m[1]) ? '!Y-m-d\TH:i:sP' : '!Y-m-d\TH:iP', $value);
            // getLastErrors() is false only without warnings: 30 February parses, with one.
            if ($time !== false && DateTimeImmutable::getLastErrors() === false && $time->getTimestamp() > 0) {
                return (string) $time->getTimestamp();
            }
        }
        throw new InvalidArgumentException($name.' must be ISO 8601 with an offset, like 2026-12-24T18:00:00+01:00, or empty.');
    }

    private function day(array $args, string $name): ?DateTimeImmutable
    {
        if (($args[$name] ?? '') === '') {
            return null;
        }
        return AuditLog::day($args[$name]) ?? throw new InvalidArgumentException($name.' must be a day like 2026-12-24.');
    }

    /** @return array<int,string> */
    private function usernames(array $rows): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval',
            [...array_column($rows, 'actor_user_id'), ...array_column($rows, 'subject_user_id')]))));
        return $ids === [] ? [] : $this->db->hashtable(UserModel::TABLE)->in('id', $ids)->getAll('id', 'username');
    }

    /** One row without its IP address, user agent and switch id. */
    private function auditRow(array $row, array $users): array
    {
        $person = fn (mixed $id) => (int) $id > 0 ? ['id' => (int) $id, 'username' => $users[(int) $id] ?? null] : null;
        $subject = $person($row['subject_user_id']);
        $details = (string) $row['details'];
        if ($row['event'] === 'login.failure') {
            // The stored username is whatever was typed, and people type passwords there. The matched user is enough.
            $subject ??= ['id' => null, 'username' => '[not a known user]'];
            $fields = json_decode($details, true);
            unset($fields['username']);
            $details = is_array($fields) ? (string) json_encode($fields, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : '';
        }
        return [
            'id' => (int) $row['id'],
            'at' => date('c', (int) $row['created_at']),
            'event' => $row['event'],
            'actor' => $person($row['actor_user_id']),
            'subject' => $subject,
            // Redact first: a cut through a secret would leave its beginning behind.
            'details' => mb_substr($this->hideTokens((new Redactor())->redact($details)), 0, self::DETAILS_MAX, 'UTF-8'),
        ];
    }
}
