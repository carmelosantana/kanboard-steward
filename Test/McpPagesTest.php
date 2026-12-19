<?php
require_once __DIR__.'/support/StewardTestCase.php';
require_once __DIR__.'/support/StewardSchema.php';

use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Steward\Model\AuditLog;
use Kanboard\Plugin\Steward\Model\ProjectPageSettings;
use Kanboard\Plugin\Steward\Plugin;

/** steward_page_read and steward_page_edit, called the way McpServer calls them. */
class McpPagesTest extends StewardTestCase
{
    private const ADMIN = 1;

    private Plugin $plugin;
    private array $handlers;
    private array $users = [];
    private int $project;
    private int $other;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([1, 2] as $version) {
            ('\Kanboard\Plugin\Steward\Schema\version_'.$version)($this->container['db']->getConnection());
        }
        $this->plugin = new Plugin($this->container);
        $this->plugin->initialize();
        $this->handlers = $this->plugin->getMcpHandlers();
        $this->config(['steward_project_pages' => '1', 'application_url' => 'https://kb.example.test/']);

        foreach (['manager', 'grouped', 'member', 'viewer', 'stranger'] as $name) {
            $this->users[$name] = $this->container['userModel']->create(['username' => $name]);
        }
        $this->users['app manager'] = $this->container['userModel']->create(['username' => 'boss', 'role' => Role::APP_MANAGER]);
        $projects = $this->container['projectModel'];
        $this->project = $projects->create(['name' => 'One', 'identifier' => 'ONE']);
        $this->other = $projects->create(['name' => 'Two']);
        $roles = $this->container['projectUserRoleModel'];
        $roles->addUser($this->project, $this->users['manager'], Role::PROJECT_MANAGER);
        $roles->addUser($this->project, $this->users['member'], Role::PROJECT_MEMBER);
        $roles->addUser($this->project, $this->users['viewer'], Role::PROJECT_VIEWER);
        $roles->addUser($this->other, $this->users['stranger'], Role::PROJECT_MANAGER);
        $group = $this->container['groupModel']->create('Leads');
        $this->container['groupMemberModel']->addUser($group, $this->users['grouped']);
        $this->container['projectGroupRoleModel']->addGroup($this->project, $group, Role::PROJECT_MANAGER);
        $this->loginAs($this->users['manager']);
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

    private function settings(): ProjectPageSettings
    {
        return new ProjectPageSettings($this->container);
    }

    private function read(?int $project = null): array
    {
        return ($this->handlers['readPage'])(['project_id' => $project ?? $this->project]);
    }

    private function update(array $args): array
    {
        return ($this->handlers['updatePage'])($args + ['project_id' => $this->project]);
    }

    private function rows(): array
    {
        return [$this->container['db']->table(ProjectPageSettings::TABLE)->findAll(), $this->container['db']->table(AuditLog::TABLE)->findAll()];
    }

    private function refused(array $args, string $pattern): void
    {
        $before = $this->rows();
        try {
            $this->update($args);
            $this->fail('not refused: '.json_encode($args));
        } catch (InvalidArgumentException $e) {
            $this->assertMatchesRegularExpression($pattern, $e->getMessage());
        }
        $this->assertSame($before, $this->rows());
    }

    // --- who may call -----------------------------------------------------------------------------------

    public function testManagersOfTheProjectAndAdminsMayReadAndEdit(): void
    {
        foreach ([$this->users['manager'], $this->users['grouped'], self::ADMIN] as $id) {
            $this->loginAs($id);
            $this->assertSame('by '.$id, $this->update(['tagline' => 'by '.$id])['tagline']);
            $this->assertSame('by '.$id, $this->read()['tagline']);
        }
    }

    // Kills: checking only that someone is signed in, or that they manage some project; and telling a caller which ids exist.
    public function testEveryoneElseIsDeniedAlikeAndNothingIsWritten(): void
    {
        $before = $this->rows();
        $cases = [[$this->users['manager'], $this->other], [$this->users['manager'], 9999], [self::ADMIN, 9999], [0, $this->project]];
        foreach (['member', 'viewer', 'stranger', 'app manager'] as $name) {
            $cases[] = [$this->users[$name], $this->project];
        }
        foreach ($cases as [$user, $project]) {
            $user === 0 ? $this->logout() : $this->loginAs($user);
            foreach (['readPage', 'updatePage'] as $handler) {
                try {
                    ($this->handlers[$handler])(['project_id' => $project, 'tagline' => 'x']);
                    $this->fail("user $user reached $handler on $project");
                } catch (AccessDeniedException $e) {
                    $this->assertSame('Access denied', $e->getMessage());
                }
            }
        }
        $this->assertSame($before, $this->rows());
    }

    // Kills: page tools that stay listed or usable while the feature is off.
    public function testFeatureOffHidesThePageToolsAndRefusesTheHandlers(): void
    {
        $visible = fn () => array_map($this->plugin->isMcpToolEnabled(...), ['steward_status', 'steward_site', 'steward_page_read', 'steward_page_edit']);
        $this->assertSame([true, true, true, true], $visible());
        $this->config(['steward_project_pages' => '0']);
        $this->assertSame([true, true, false, false], $visible());
        $this->refused(['tagline' => 'x'], '/Project pages is off/');
        try {
            $this->read();
            $this->fail('read with the feature off');
        } catch (InvalidArgumentException) {
        }
        // A caller without the role learns nothing about the feature.
        $this->loginAs($this->users['member']);
        $this->expectException(AccessDeniedException::class);
        $this->read();
    }

    // --- read -------------------------------------------------------------------------------------------

    public function testReadShape(): void
    {
        $page = $this->read();
        $this->assertStringStartsWith('https://kb.example.test/', $page['settings_url']);
        unset($page['settings_url']);
        $this->assertSame([
            'project_id' => $this->project, 'tagline' => '', 'links' => [],
            'panels' => ProjectPageSettings::DEFAULT_PANELS, 'public_panels' => ProjectPageSettings::DEFAULT_PUBLIC_PANELS,
            'show_names' => false, 'is_public' => false, 'is_listed' => false, 'core_public_access' => false,
            'returns_with_public_access' => false, 'public_pages_enabled' => false, 'can_edit' => true, 'directory_url' => null,
        ], $page);
    }

    // Kills: a read that stores a default row.
    public function testReadWritesNothing(): void
    {
        $before = $this->rows();
        $this->read();
        $this->assertSame($before, $this->rows());
    }

    // Kills: returning the project's token in an address, or repeating one a member pasted into the page.
    public function testAPublicPageIsReportedWithoutItsToken(): void
    {
        $this->container['projectModel']->enablePublicAccess($this->project);
        $token = $this->container['projectModel']->getById($this->project)['token'];
        $this->assertSame([], $this->settings()->save($this->project, [
            'public' => true, 'listed' => true, 'tagline' => 'See '.strtoupper($token),
            'links' => [['label' => 'Board', 'url' => 'https://kb.example.test/public/board/'.$token]],
        ]));
        $page = $this->read();
        $this->assertSame([true, true, true, false], [$page['is_public'], $page['is_listed'], $page['core_public_access'], $page['can_edit']]);
        $this->assertNull($page['directory_url'], 'the directory is off');
        $this->assertSame(['See [hidden]', ['Board | https://kb.example.test/public/board/[hidden]']], [$page['tagline'], $page['links']]);

        $this->config(['steward_explore' => '1', 'steward_public_pages' => '1']);
        $page = $this->read();
        $this->assertStringStartsWith('https://kb.example.test/', $page['directory_url']);
        $this->assertStringContainsString('ONE', $page['directory_url']);
        $this->assertStringNotContainsStringIgnoringCase($token, json_encode($page, JSON_UNESCAPED_SLASHES));
    }

    // --- edit -------------------------------------------------------------------------------------------

    public function testUpdateKeepsWhatIsLeftOutAndReplacesLists(): void
    {
        $this->update(['tagline' => 'Hello', 'links' => ['A | B | https://a.example/x|y', 'Docs | https://d.example'], 'panels' => ['board', 'header']]);
        $page = $this->update(['links' => ['Only | https://only.example']]);
        $this->assertSame(['Hello', ['Only | https://only.example'], ['board', 'header']], [$page['tagline'], $page['links'], $page['panels']]);
        $this->assertSame([], $this->update(['links' => [], 'panels' => []])['links']);
    }

    // Kills: splitting a link at the wrong bar.
    public function testLinksRoundTrip(): void
    {
        $links = ['A | B | https://a.example/x|y', 'Docs | https://d.example'];
        $this->assertSame($links, $this->update(['links' => $links])['links']);
        $this->assertSame(['label' => 'A | B', 'url' => 'https://a.example/x|y'], $this->settings()->get($this->project)['links'][0]);
        $this->assertSame($links, $this->update(['links' => $this->read()['links']])['links']);
    }

    public function testBadValuesAreRefused(): void
    {
        $this->refused([], '/at least one/');
        $this->refused(['tagline' => str_repeat('a', 161)], '/tagline is too long/');
        $this->refused(['tagline' => "two\nlines"], '/one line/');
        $this->refused(['panels' => ['header', 'header']], '/each once/');
        $this->refused(['panels' => ['secrets']], '/panels/');
        $this->refused(['links' => ['https://no-label.example']], '/Label \| https/');
        $this->refused(['links' => ['Bad | javascript:alert(1)']], '/http/');
        $this->refused(['links' => array_fill(0, 6, 'A | https://a.example')], '/Up to 5/');
    }

    // Kills: an edit that changes who can see the page or what visitors get.
    public function testUpdateIgnoresEveryVisibilityField(): void
    {
        $this->container['projectModel']->enablePublicAccess($this->project);
        $page = $this->update(['tagline' => 'x', 'public' => true, 'listed' => true, 'show_names' => true, 'public_panels' => ['board']]);
        $this->assertSame([false, false, false, ProjectPageSettings::DEFAULT_PUBLIC_PANELS],
            [$page['is_public'], $page['is_listed'], $page['show_names'], $page['public_panels']]);
        $this->assertSame([], $this->rows()[1], 'nothing to audit');
    }

    // Kills: publishing by editing a page strangers can read now, or will read once public access is back.
    public function testAPageThatIsOrWouldBecomePublicIsLeftToAPerson(): void
    {
        $projects = $this->container['projectModel'];
        $projects->enablePublicAccess($this->project);
        $this->settings()->save($this->project, ['public' => true]);
        foreach ([self::ADMIN, $this->users['manager']] as $user) {
            $this->loginAs($user);
            $this->refused(['tagline' => 'x'], '#person.*https://kb\.example\.test/#');
            $this->refused(['panels' => ['header']], '/person/');
        }

        $projects->disablePublicAccess($this->project);
        $page = $this->read();
        $this->assertSame([false, true, false], [$page['is_public'], $page['returns_with_public_access'], $page['can_edit']]);
        $this->refused(['tagline' => 'x'], '/person/');

        $projects->enablePublicAccess($this->project);
        $this->settings()->save($this->project, ['public' => false]);
        $this->assertSame('x', $this->update(['tagline' => 'x'])['tagline']);
    }
}
