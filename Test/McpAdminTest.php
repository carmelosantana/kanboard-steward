<?php
require_once __DIR__.'/support/StewardTestCase.php';
require_once __DIR__.'/support/StewardSchema.php';

use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Log\Logger;
use Kanboard\Core\Mail\ClientInterface;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Steward\Model\AclCheck;
use Kanboard\Plugin\Steward\Model\AuditLog;
use Kanboard\Plugin\Steward\Model\SettingsSchema;
use Kanboard\Plugin\Steward\Plugin;

class StewardMcpLogSink extends \Kanboard\Core\Log\Base
{
    public function log($level, $message, array $context = []): void {}
}

/** Reports its outcome, as Resend 1.2 does. */
class StewardMcpTransport implements ClientInterface
{
    public static array $to = [];
    public static ?array $result = null;

    public function __construct($container) {}

    public function sendEmail($recipientEmail, $recipientName, $subject, $html, $authorName, $authorEmail = '')
    {
        self::$to[] = $recipientEmail;
    }

    public function lastResult(): ?array
    {
        return self::$result;
    }
}

/** steward_status and steward_site, called the way McpServer calls them. */
class McpAdminTest extends StewardTestCase
{
    private const ADMIN = 1;
    private const READS = ['readSettings' => [], 'readAudit' => []];
    private const WRITES = [
        'setSiteName' => ['site_name' => 'Acme'],
        'setBanner' => ['message' => 'Hi'],
        'setFeature' => ['feature' => 'markdown', 'enabled' => false],
        'sendTestEmail' => [],
    ];

    private array $handlers;
    private int $manager;
    private int $user;
    private int $lead;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([1, 2, 3, 4] as $version) {
            ('\Kanboard\Plugin\Steward\Schema\version_'.$version)($this->container['db']->getConnection());
        }
        $plugin = new Plugin($this->container);
        $plugin->initialize();
        $this->handlers = $plugin->getMcpHandlers();

        $client = $this->getMockBuilder(\Kanboard\Core\Mail\Client::class)
            ->setConstructorArgs([$this->container])->onlyMethods(['send'])->getMock();
        $client->setTransport('stewardmcp', StewardMcpTransport::class);
        unset($this->container['emailClient'], $this->container['logger']);
        $this->container['emailClient'] = $client;
        $logger = new Logger();
        $logger->setLogger(new StewardMcpLogSink());
        $this->container['logger'] = $logger;
        StewardMcpTransport::$to = [];
        StewardMcpTransport::$result = null;

        $users = $this->container['userModel'];
        $this->manager = $users->create(['username' => 'boss', 'role' => Role::APP_MANAGER]);
        $this->user = $users->create(['username' => 'ana', 'role' => Role::APP_USER]);
        $this->lead = $users->create(['username' => 'lead', 'role' => Role::APP_USER]);
        $users->update(['id' => self::ADMIN, 'email' => 'admin@example.test']);
        $project = $this->container['projectModel']->create(['name' => 'One']);
        $this->container['projectUserRoleModel']->addUser($project, $this->lead, Role::PROJECT_MANAGER);
        $this->container['projectModel']->enablePublicAccess($project);
        $this->token = $this->container['projectModel']->getById($project)['token'];

        $this->config(['mail_transport' => 'stewardmcp', 'steward_branding' => '1', 'steward_banner' => '1', 'steward_test_email' => '1']);
        $this->loginAs(self::ADMIN);
    }

    protected function tearDown(): void
    {
        $this->logout();
        parent::tearDown();
    }

    private function config(array $values): void
    {
        $this->container['configModel']->save($values);
        $this->container['memoryCache']->flush();
    }

    private function loginAs(int $userId): void
    {
        $this->container['userSession']->initialize($this->container['userModel']->getById($userId));
        $this->container['memoryCache']->flush();
    }

    private function logout(): void
    {
        session_remove('user');
        $this->container['memoryCache']->flush();
    }

    private function call(string $handler, array $args = []): array
    {
        return ($this->handlers[$handler])($args);
    }

    private function refused(string $handler, array $args, string $pattern): void
    {
        $before = $this->stored();
        try {
            $this->call($handler, $args);
            $this->fail($handler.' was not refused');
        } catch (InvalidArgumentException $e) {
            $this->assertMatchesRegularExpression($pattern, $e->getMessage());
        }
        $this->assertSame($before, $this->stored(), $handler.' wrote something');
    }

    /** Everything a Steward call could write. */
    private function stored(): string
    {
        $tables = ['settings', AuditLog::TABLE, 'steward_project_page', 'steward_login_link', 'user_has_metadata'];
        return json_encode(array_map(fn ($table) => $this->container['db']->table($table)->findAll(), $tables));
    }

    private function auditRows(string $event): array
    {
        return $this->container['db']->table(AuditLog::TABLE)->eq('event', $event)->asc('id')->findAll();
    }

    // --- who may call -----------------------------------------------------------------------------------

    // Kills: dropping the admin check from any handler, or checking it after the write.
    public function testOnlyAnAppAdminMayCallAnything(): void
    {
        $before = $this->stored();
        foreach (['app manager' => $this->manager, 'app user' => $this->user, 'project manager' => $this->lead, 'signed out' => 0] as $who => $id) {
            $id === 0 ? $this->logout() : $this->loginAs($id);
            foreach (self::READS + self::WRITES as $handler => $args) {
                try {
                    $this->call($handler, $args);
                    $this->fail("$who reached $handler");
                } catch (AccessDeniedException) {
                }
            }
        }
        $this->assertSame($before, $this->stored());
        $this->assertSame([], StewardMcpTransport::$to);

        $this->loginAs(self::ADMIN);
        foreach (self::READS + self::WRITES as $handler => $args) {
            $this->assertNotSame([], $this->call($handler, $args), $handler);
        }
    }

    // Kills: handlers that answer while another plugin has replaced one of Steward's access rules.
    public function testABrokenAclRefusesEveryHandlerAndHidesTheProvider(): void
    {
        $plugin = new Plugin($this->container);
        $this->assertTrue($plugin->isMcpProviderEnabled());
        $this->container[AclCheck::FLAG] = true;
        $this->assertFalse($plugin->isMcpProviderEnabled());
        $before = $this->stored();
        foreach ($this->handlers as $name => $handler) {
            try {
                $handler((self::WRITES[$name] ?? []) + ['project_id' => 1, 'tagline' => 'x']);
                $this->fail($name.' answered');
            } catch (AccessDeniedException) {
            }
        }
        $this->assertSame($before, $this->stored());
    }

    // Kills: a write that works while its feature is off, which the web pages answer with a 404.
    public function testAFeatureThatIsOffRefusesItsWriteAfterThePermissionCheck(): void
    {
        $this->config(['steward_branding' => '0', 'steward_banner' => '0', 'steward_test_email' => '0']);
        foreach (['setSiteName', 'setBanner', 'sendTestEmail'] as $handler) {
            $this->refused($handler, self::WRITES[$handler], '/is off/');
            $this->loginAs($this->manager);
            try {
                $this->call($handler, self::WRITES[$handler]);
                $this->fail($handler);
            } catch (AccessDeniedException) {
            }
            $this->loginAs(self::ADMIN);
        }
        $this->assertSame([], StewardMcpTransport::$to);
    }

    // --- settings ---------------------------------------------------------------------------------------

    public function testSettingsReportsStatesAndNoSecretOrPath(): void
    {
        $this->config(['steward_site_name' => $this->token, 'steward_logo_path' => 'steward/branding/logo-abc.png', 'steward_logo_hash' => 'abc',
            'steward_banner_message' => 'See /public/board/'.$this->token, 'steward_banner_login' => '1', 'steward_audit_retention_days' => '30',
            'application_url' => 'https://kb.example.test/']);
        $settings = $this->call('readSettings');
        $this->assertSame(SettingsSchema::FEATURES, array_keys($settings['features']));
        $this->assertTrue($settings['features']['banner']);
        $this->assertFalse($settings['features']['switching']);
        $this->assertSame([], $settings['forced_off']);
        $this->assertSame('[hidden]', $settings['site_name']);
        $this->assertSame([true, false, 30], [$settings['has_logo'], $settings['has_favicon'], $settings['audit_retention_days']]);
        $this->assertSame([
            'message' => 'See /public/board/[hidden]', 'level' => 'info', 'start' => null, 'end' => null,
            'dismissible' => true, 'show_on_login' => true, 'show_on_public' => false, 'showing_now' => true,
        ], $settings['banner']);
        $this->assertStringStartsWith('https://kb.example.test/', $settings['settings_url']);
        $this->assertStringNotContainsString('logo-abc', json_encode($settings));
    }

    // Kills: a read that prunes, audits itself or stores anything.
    public function testReadsWriteNothing(): void
    {
        $this->container['stewardAudit']->logInternal('switch.start', 1, $this->user);
        $this->container['db']->table('settings')->eq('option', AuditLog::LAST_PRUNE)->remove();
        $before = $this->stored();
        $this->call('readSettings');
        $this->call('readAudit', ['event' => 'switch.start']);
        $this->assertSame($before, $this->stored());
    }

    // --- audit log --------------------------------------------------------------------------------------

    // Kills: returning the address, the browser or the switch id, and losing who did it to whom.
    public function testAuditRowsLeaveOutTheAddressBrowserAndSwitchId(): void
    {
        $this->container['stewardAudit']->logInternal('switch.start', self::ADMIN, $this->user, ['note' => 'x', 'password' => 'hunter2'], 'switch-secret');
        $this->container['db']->table(AuditLog::TABLE)->neq('id', 0)->update(['ip' => '203.0.113.9', 'user_agent' => 'Browser/1']);
        $result = $this->call('readAudit');
        $row = $result['rows'][0];
        $this->assertSame(['id', 'at', 'event', 'actor', 'subject', 'details'], array_keys($row));
        $this->assertSame(['id' => self::ADMIN, 'username' => 'admin'], $row['actor']);
        $this->assertSame(['id' => $this->user, 'username' => 'ana'], $row['subject']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d$/', $row['at']);
        foreach (['203.0.113.9', 'Browser/1', 'switch-secret', 'hunter2'] as $hidden) {
            $this->assertStringNotContainsString($hidden, json_encode($result));
        }
    }

    // Kills: returning what someone typed into the username box, which is often a password.
    public function testATypedPasswordInAFailedSignInIsNotReturned(): void
    {
        $audit = $this->container['stewardAudit'];
        $audit->logInternal('login.failure', null, null, ['username' => 'correct horse "battery" staple', 'source' => 'web']);
        $audit->logInternal('login.failure', null, $this->user, ['username' => 'ana', 'source' => 'api']);
        $this->container['db']->table(AuditLog::TABLE)->insert(['created_at' => time(), 'event' => 'login.failure', 'details' => '{"username":"cut off hor']);
        [$cut, $known, $typed] = $this->call('readAudit', ['event' => 'login.failure'])['rows'];
        $this->assertSame(['id' => null, 'username' => '[not a known user]'], $typed['subject']);
        $this->assertSame('{"source":"web"}', $typed['details']);
        $this->assertSame(['id' => $this->user, 'username' => 'ana'], $known['subject']);
        $this->assertSame('', $cut['details']);
    }

    // Kills: cutting before redacting, no cut at all, and a project token written by another plugin.
    public function testDetailsAreRedactedThenCut(): void
    {
        $audit = $this->container['stewardAudit'];
        $audit->log('plugin.x.long', 1, null, ['a' => str_repeat('a', 975), 'token' => 'TOPSECRETVALUE', 'b' => str_repeat('b', 900)]);
        $audit->log('plugin.x.url', 1, null, ['path' => '/public/board/'.$this->token]);
        [$url, $long] = $this->call('readAudit')['rows'];
        $this->assertSame('{"path":"/public/board/[hidden]"}', $url['details']);
        $this->assertSame(1000, mb_strlen($long['details']));
        $this->assertStringNotContainsString('TOP', $long['details']);
    }

    public function testAuditFiltersAndPages(): void
    {
        $audit = $this->container['stewardAudit'];
        for ($i = 0; $i < 30; $i++) {
            $audit->logInternal($i % 10 === 0 ? 'switch.end' : 'switch.start', self::ADMIN, $i === 3 ? $this->user : null, ['n' => $i]);
        }
        $first = $this->call('readAudit');
        $this->assertSame([25, 30, 25], [count($first['rows']), $first['total'], $first['next_offset']]);
        $this->assertSame(['switch.end', 'switch.start'], $first['events']);
        $this->assertStringContainsString('29', $first['rows'][0]['details'], 'newest first');
        $last = $this->call('readAudit', ['offset' => 25]);
        $this->assertSame([5, null], [count($last['rows']), $last['next_offset']]);
        $this->assertCount(30, $this->call('readAudit', ['limit' => 1000])['rows'], 'capped at 100');
        $this->assertSame(3, $this->call('readAudit', ['event' => 'switch.end'])['total']);
        $this->assertSame(1, $this->call('readAudit', ['user_id' => $this->user])['total']);
        $this->assertSame([], $this->call('readAudit', ['offset' => 30])['rows']);
    }

    // Kills: reading days in UTC or the server's zone instead of the caller's, and an end day that stops at midnight.
    public function testDaysFollowTheCallersTimezone(): void
    {
        $zone = date_default_timezone_get();
        try {
            $this->container['userModel']->update(['id' => self::ADMIN, 'timezone' => 'Pacific/Auckland']);
            $this->loginAs(self::ADMIN);
            $noon = (new DateTimeImmutable('2026-03-10 23:30', new DateTimeZone('Pacific/Auckland')))->getTimestamp();
            $this->container['db']->table(AuditLog::TABLE)->insert(['created_at' => $noon, 'event' => 'switch.start', 'details' => '{}']);
            $day = fn (string $from, string $to) => $this->call('readAudit', ['start_date' => $from, 'end_date' => $to])['total'];
            $this->assertSame([1, 0, 0], [$day('2026-03-10', '2026-03-10'), $day('2026-03-11', '2026-03-11'), $day('2026-03-09', '2026-03-09')]);
            $this->assertStringStartsWith('2026-03-10T23:30:00+13:00', $this->call('readAudit')['rows'][0]['at']);
        } finally {
            date_default_timezone_set($zone);
        }
    }

    public function testBadDatesAreRefused(): void
    {
        $this->refused('readAudit', ['start_date' => '10/03/2026'], '/start_date/');
        $this->refused('readAudit', ['end_date' => '2026-02-30'], '/end_date/');
        $this->refused('readAudit', ['start_date' => '2026-03-02', 'end_date' => '2026-03-01'], '/before/');
    }

    // Kills: an empty page passed off as "no entries" when the read failed.
    public function testAFailedReadIsAnError(): void
    {
        unset($this->container['stewardAudit']);
        $this->container['stewardAudit'] = new class($this->container) extends AuditLog {
            public function count(array $filters): int { return 3; }
            public function find(array $filters, int $limit, int $offset): array { return []; }
        };
        $this->assertSame([], $this->call('readAudit', ['offset' => 3])['rows']);
        $this->expectException(InvalidArgumentException::class);
        $this->call('readAudit');
    }

    // --- site name --------------------------------------------------------------------------------------

    public function testSiteNameIsStoredTrimmedAndAuditedOnce(): void
    {
        $this->assertSame(['site_name' => 'Acme'], $this->call('setSiteName', ['site_name' => ' Acme ']));
        $this->call('setSiteName', ['site_name' => 'Acme']);
        $this->assertSame(['{"keys":["steward_site_name"]}'], array_column($this->auditRows('settings.changed'), 'details'));
        $this->refused('setSiteName', ['site_name' => str_repeat('é', 61)], '/too long/');
        $this->assertSame(['site_name' => ''], $this->call('setSiteName', ['site_name' => '']));
    }

    // --- banner -----------------------------------------------------------------------------------------

    // Kills: passing only the sent fields, which would switch dismissible off and blank the rest.
    public function testAChangedFieldLeavesTheOthersAlone(): void
    {
        $banner = $this->call('setBanner', ['message' => ' Down at *ten* ', 'level' => 'warning', 'start' => '2026-01-01T10:00:00+02:00', 'end' => '2099-01-01T00:00Z']);
        $this->assertSame(['Down at *ten*', 'warning', true, true], [$banner['message'], $banner['level'], $banner['dismissible'], $banner['showing_now']]);
        $this->assertSame(strtotime('2026-01-01T08:00:00Z'), strtotime($banner['start']));
        $after = $this->call('setBanner', ['dismissible' => false]);
        $this->assertSame(['dismissible' => false] + $banner, ['dismissible' => $after['dismissible']] + $after);
        $this->assertNull($this->call('setBanner', ['start' => ''])['start']);
        $this->assertFalse($this->call('setBanner', ['message' => ''])['showing_now']);

        $rows = $this->auditRows('banner.changed');
        $this->assertCount(4, $rows, 'one row per change');
        $this->assertStringNotContainsString('ten', implode(array_column($rows, 'details')));
    }

    public function testBadBannerValuesAreRefused(): void
    {
        $this->refused('setBanner', [], '/at least one/');
        $this->refused('setBanner', ['message' => str_repeat('a', 501)], '/too long/');
        $this->refused('setBanner', ['start' => '2026-01-02T00:00:00Z', 'end' => '2026-01-01T00:00:00Z'], '/after the start/');
        foreach (['tomorrow', '1767225600', '2026-01-01', '2026-01-01T10:00:00', '2026-02-30T10:00:00Z', '2026-01-01T25:00:00Z', "2026-01-01T10:00:00Z\n"] as $bad) {
            $this->refused('setBanner', ['start' => $bad], '/start .*ISO 8601/');
        }
    }

    // Kills: an agent putting its own words in front of people who are not signed in.
    public function testAnAgentCannotShowABannerToStrangers(): void
    {
        $this->refused('setBanner', ['show_on_login' => true], '/person/');
        $this->refused('setBanner', ['message' => 'Hi', 'show_on_public' => true], '/person/');
        foreach (['steward_banner_login', 'steward_banner_public'] as $switch) {
            $this->config(['steward_banner_message' => 'By a person', 'steward_banner_login' => '0', 'steward_banner_public' => '0', $switch => '1']);
            foreach ([['message' => 'By an agent'], ['message' => ''], ['level' => 'warning'], ['end' => '2099-01-01T00:00:00Z'], ['start' => '2026-01-01T00:00:00Z']] as $change) {
                $this->refused('setBanner', $change, '/person/');
            }
            $this->assertSame('By a person', $this->call('setBanner', ['message' => 'By a person', 'dismissible' => false])['message']);
        }
        // Set to show there but with no text yet: the first text would show there too.
        $this->config(['steward_banner_message' => '']);
        $this->refused('setBanner', ['message' => 'By an agent'], '/person/');
        // Taking it off those pages first, or in the same call, is fine.
        $banner = $this->call('setBanner', ['message' => 'By an agent', 'show_on_login' => false, 'show_on_public' => false]);
        $this->assertSame(['By an agent', false, false], [$banner['message'], $banner['show_on_login'], $banner['show_on_public']]);
    }

    // --- features ---------------------------------------------------------------------------------------

    public function testSetFeatureSwitchesAndAudits(): void
    {
        $this->assertSame(['feature' => 'project_pages', 'enabled' => true], $this->call('setFeature', ['feature' => 'project_pages', 'enabled' => true]));
        $this->assertSame(['feature' => 'project_pages', 'enabled' => false], $this->call('setFeature', ['feature' => 'project_pages', 'enabled' => false]));
        $this->call('setFeature', ['feature' => 'project_pages', 'enabled' => false]);
        $this->assertCount(2, $this->auditRows('settings.changed'));
    }

    // Kills: relying on the manifest's enum alone for the features a person must decide on.
    public function testFeaturesLeftToAPersonAreRefusedByTheHandler(): void
    {
        foreach (['switching', 'login_links', 'public_pages', 'explore', 'nope', 'audit_retention_days'] as $feature) {
            foreach ([true, false] as $enabled) {
                $this->refused('setFeature', ['feature' => $feature, 'enabled' => $enabled], '/person/');
            }
        }
    }

    // Kills: publishing a stored banner to the login page by switching the feature on.
    public function testTurningOnABannerSetToShowToStrangersIsLeftToAPerson(): void
    {
        $this->config(['steward_banner' => '0', 'steward_banner_message' => 'Old', 'steward_banner_login' => '1']);
        $this->refused('setFeature', ['feature' => 'banner', 'enabled' => true], '/person/');
        $this->config(['steward_banner_login' => '0']);
        $this->assertTrue($this->call('setFeature', ['feature' => 'banner', 'enabled' => true])['enabled']);
        $this->config(['steward_banner_login' => '1']);
        $this->assertTrue($this->call('setFeature', ['feature' => 'banner', 'enabled' => true])['enabled'], 'already on: nothing changes');
        $this->assertFalse($this->call('setFeature', ['feature' => 'banner', 'enabled' => false])['enabled']);
    }

    // --- test email -------------------------------------------------------------------------------------

    // Kills: a recipient from the arguments, a missing cooldown, and a refused send reported as sent or unknown.
    public function testTestEmailGoesToTheCallerAndReportsTheOutcome(): void
    {
        StewardMcpTransport::$result = ['ok' => false, 'http_status' => 403, 'error' => 'HTTP 403: secret detail'];
        $failed = $this->call('sendTestEmail', ['to' => 'victim@example.test']);
        $this->assertFalse($failed['ok']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}$/', $failed['ref']);
        $this->assertStringNotContainsString('secret detail', json_encode($failed));

        $wait = $this->call('sendTestEmail');
        $this->assertSame([false, null], [$wait['ok'], $wait['ref']]);
        $this->assertStringContainsString('Wait', $wait['message']);
        $this->assertSame(['admin@example.test'], StewardMcpTransport::$to);

        foreach ([[['ok' => true], true], [null, null]] as [StewardMcpTransport::$result, $expected]) {
            $this->container['userMetadataModel']->save(self::ADMIN, ['steward_test_email_at' => '0']);
            $this->assertSame($expected, $this->call('sendTestEmail')['ok']);
        }

        $this->container['userModel']->update(['id' => self::ADMIN, 'email' => '']);
        $this->assertFalse($this->call('sendTestEmail')['ok']);
        $this->assertCount(3, StewardMcpTransport::$to);
    }

    // --- sign-in links ----------------------------------------------------------------------------------

    // Kills: any path from a handler to a working sign-in link.
    public function testNothingReturnsASignInLink(): void
    {
        $this->config(['steward_login_links' => '1', 'steward_project_pages' => '1', 'application_url' => 'https://kb.example.test/']);
        $this->container['userSession']->setPostAuthenticationAsValidated();
        $minted = $this->container['stewardLoginLinks']->mint($this->user);
        $this->assertNotEmpty($minted['url'] ?? null, json_encode($minted));
        $this->assertSame(1, preg_match('/[0-9A-Za-z_-]{32,}/', $minted['url'], $m));
        $stored = $this->container['db']->table('steward_login_link')->findOne();
        $said = json_encode([$this->call('readSettings'), $this->call('readAudit'), ($this->handlers['readPage'])(['project_id' => 1])], JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('login_link.created', $said);
        $this->assertStringNotContainsString($m[0], $said);
        $this->assertStringNotContainsString('login-link', $said);
        foreach ($stored as $column => $value) {
            if (is_string($value) && strlen($value) >= 32) {
                $this->assertStringNotContainsString($value, $said, $column);
            }
        }
        foreach (glob(__DIR__.'/../Model/Mcp*.php') as $file) {
            $this->assertDoesNotMatchRegularExpression('/LoginLink|stewardSwitching/', file_get_contents($file), $file);
        }
    }
}
