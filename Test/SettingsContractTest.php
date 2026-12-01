<?php
require_once __DIR__.'/support/StewardTestCase.php';
require_once __DIR__.'/support/StewardSchema.php';
require_once __DIR__.'/support/BrandingDoubles.php';

use Kanboard\Core\Http\Request;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Steward\Controller\StewardBannerController;
use Kanboard\Plugin\Steward\Controller\StewardBrandingController;
use Kanboard\Plugin\Steward\Controller\StewardProjectSettingsController;
use Kanboard\Plugin\Steward\Controller\StewardSettingsController;
use Kanboard\Plugin\Steward\Model\FeatureFlags;
use Kanboard\Plugin\Steward\Model\ProjectPageSettings;
use Kanboard\Plugin\Steward\Model\SettingsSchema;
use Kanboard\Plugin\Steward\Plugin;

class SettingsContractTest extends StewardTestCase
{
    private const CONTENT = '#config-section .sidebar-content';

    protected function setUp(): void
    {
        parent::setUp();
        \Kanboard\Plugin\Steward\Schema\version_1($this->container['db']->getConnection());
        $this->container['userModel']->update(['id' => 1, 'email' => 'admin@example.test']);
        $this->container['userSession']->initialize($this->container['userModel']->getById(1));
        (new Plugin($this->container))->initialize();
    }

    public function testSettingsRendersTheSettingsContract(): void
    {
        $features = array_fill_keys(array_map([SettingsSchema::class, 'featureKey'], SettingsSchema::FEATURES), '1');
        $this->seed($features + ['steward_switch_idle_minutes' => '45', 'steward_audit_retention_days' => '365']);
        unset($this->container['stewardFeatures']);
        $this->container['stewardFeatures'] = new class($this->container) extends FeatureFlags {
            public function forcedOff(string $feature): bool
            {
                return in_array($feature, ['switching', 'login_links'], true);
            }
        };
        $html = $this->render(StewardSettingsController::class);
        $this->assertSettingsContract($html, 'indexed', self::CONTENT);

        $page = $this->page($html);
        $index = $page->querySelector('nav[data-slot="settings-index"]');
        $this->assertNotNull($index);
        $this->assertCount(0, $index->childNodes);
        $form = $page->querySelector('form[data-settings-form]');
        $this->assertCount(10, $form->querySelectorAll('[data-slot="settings-section"]'));
        foreach ($page->querySelectorAll('[data-slot="settings-section"]') as $section) {
            $this->assertNotSame('', $section->getAttribute('id'));
            $this->assertNotSame('', trim($section->querySelector('h3')->textContent));
        }
        $this->assertCount(9, $form->querySelectorAll('input[data-slot="switch"]:checked'));
        $this->assertCount(2, $form->querySelectorAll('[data-part="source"]'));
        $this->assertField($form, 'steward_switch_idle_minutes', 'xs', '45', 'minutes', '5 to 480.');
        $this->assertField($form, 'steward_audit_retention_days', 'xs', '365', 'days', '7 to 3650.');
        $action = $page->querySelector('[data-own-actions] form#steward-test-email-form');
        $this->assertNotNull($action);
        $this->assertFalse($form->contains($action));
        $this->assertCount(0, $action->closest('section')->querySelectorAll('fieldset, legend'));
        $testAction = $action->querySelector('[data-slot="test-action"]');
        $this->assertNotNull($testAction);
        $button = $testAction->querySelector('button[type="submit"]');
        $this->assertNotNull($button);
        $description = $testAction->querySelector('[data-part="desc"].form-help[id]');
        $this->assertNotNull($description);
        $this->assertNotSame('', $description->id);
        $this->assertSame($description->id, $button->getAttribute('aria-describedby'));
        $this->assertStringContainsString('admin@example.test', $description->textContent);
    }

    public function testSettingsRenderAnUnlistedFeatureWithItsEscapedKey(): void
    {
        $feature = 'future<em>feature</em>"';
        $html = $this->container['template']->render('Steward:config/settings', [
            'features' => [$feature],
            'values' => SettingsSchema::defaults(),
            'switching_forced_off' => false,
            'login_links_forced_off' => false,
        ]);
        $document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $section = $document->getElementById('steward-feature-'.$feature);
        $this->assertNotNull($section);
        $this->assertSame($feature, $section->querySelector('h3')->textContent);
        $label = $section->querySelector('label');
        $this->assertSame($feature, $label->textContent);
        $toggle = $section->querySelector('input[data-slot="switch"]');
        $this->assertSame('steward_'.$feature, $toggle->getAttribute('name'));
        $this->assertFalse($toggle->hasAttribute('checked'));
        $this->assertSame($toggle->id, $label->getAttribute('for'));
        $description = $document->getElementById($toggle->getAttribute('aria-describedby'));
        $this->assertNotNull($description);
        $this->assertSame('', trim($description->textContent));
    }

    public function testBrandingRendersTheSettingsContract(): void
    {
        $this->seed([
            'steward_branding' => '1',
            'steward_site_name' => 'Harbor Works',
            'steward_logo_path' => 'steward/branding/logo-abc.png',
            'steward_logo_hash' => 'abc',
            'steward_favicon180_path' => 'steward/branding/favicon180-def.png',
            'steward_favicon_hash' => 'def',
        ]);
        $html = $this->render(StewardBrandingController::class);
        $this->assertSettingsContract($html, 'split', self::CONTENT);
        $form = $this->page($html)->querySelector('form[data-settings-form]');
        $this->assertField($form, 'steward_site_name', 'md', 'Harbor Works');
        $this->assertCount(2, $form->querySelectorAll('input[type="file"]'));
        foreach (['logo', 'favicon'] as $name) {
            $this->assertNotNull($form->querySelector('[data-slot="setting"] input[type="file"][name="'.$name.'"]'));
            $this->assertNotNull($form->querySelector('[data-slot="setting"] input[data-slot="switch"][name="'.$name.'_remove"]'));
        }

        $this->seed(['steward_favicon180_path' => '', 'steward_favicon_hash' => '', 'shadcn_favicon_path' => 'shadcn-theme/favicon.png']);
        $html = $this->render(StewardBrandingController::class);
        $this->assertSettingsContract($html, 'split', self::CONTENT);
        $page = $this->page($html);
        $import = $page->querySelector('section[data-own-actions] form');
        $this->assertNotNull($import);
        $this->assertStringContainsString('action=import', $import->getAttribute('action'));
        $this->assertFalse($page->querySelector('form[data-settings-form]')->contains($import));
    }

    public function testBannerRendersTheSettingsContract(): void
    {
        $this->seed([
            'steward_banner' => '1',
            'steward_banner_message' => 'Scheduled maintenance',
            'steward_banner_level' => 'warning',
            'steward_banner_start' => '1800000000',
            'steward_banner_end' => '1800003600',
            'steward_banner_login' => '1',
            'steward_banner_public' => '1',
            'steward_banner_dismissible' => '1',
        ]);
        $html = $this->render(StewardBannerController::class);
        $this->assertSettingsContract($html, 'split', self::CONTENT);
        $form = $this->page($html)->querySelector('form[data-settings-form]');
        $this->assertSame('Scheduled maintenance', $form->querySelector('[data-width="full"] textarea')->textContent);
        $this->assertNotNull($form->querySelector('[data-width="sm"] select option[value="warning"][selected]'));
        foreach (['start', 'end'] as $time) {
            $control = $form->querySelector('input[name="steward_banner_'.$time.'"]');
            $this->assertNotNull($control);
            $this->assertNotSame('', $control->getAttribute('value'));
        }
        $this->assertCount(3, $form->querySelectorAll('input[data-slot="switch"]:checked'));
    }

    public function testProjectPageRendersTheScopedSettingsContract(): void
    {
        \Kanboard\Plugin\Steward\Schema\version_2($this->container['db']->getConnection());
        $this->seed(['steward_project_pages' => '1']);
        $projectId = $this->container['projectModel']->create(['name' => 'Harbor Works', 'identifier' => 'HARBOR']);
        $this->assertTrue($this->container['projectModel']->enablePublicAccess($projectId));
        $managerId = $this->container['userModel']->create(['username' => 'manager']);
        $this->assertTrue($this->container['projectUserRoleModel']->addUser($projectId, $managerId, Role::PROJECT_MANAGER));
        $this->container['userSession']->initialize($this->container['userModel']->getById($managerId));
        $this->container['memoryCache']->flush();
        $links = [
            ['label' => 'Docs', 'url' => 'https://docs.example.test'],
            ['label' => 'Repo', 'url' => 'https://git.example.test'],
        ];
        $this->assertSame([], (new ProjectPageSettings($this->container))->save($projectId, [
            'tagline' => 'Ship it', 'links' => $links, 'panels' => ['progress', 'header'], 'public_panels' => ['header'],
            'public' => true, 'listed' => true, 'show_names' => true,
        ]));

        $html = $this->render(StewardProjectSettingsController::class, ['project_id' => (string) $projectId]);
        $this->assertSettingsContract($html, 'split', '.sidebar-content', 'project');
        $page = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('[data-slot="settings-page"]');
        $form = $page->querySelector('form[data-settings-form]');
        $this->assertSame(['Header', 'Panels', 'Public page'], array_map(
            fn ($heading) => trim($heading->textContent),
            iterator_to_array($form->querySelectorAll('[data-slot="settings-section"] > header > h3'))
        ));
        $this->assertField($form, 'tagline', 'lg', 'Ship it');
        $this->assertCount(6, $form->querySelectorAll('[data-slot="setting"]'));
        $this->assertCount(6, $form->querySelectorAll('[data-slot="setting"] [data-part="error"][hidden]'));
        $fullRows = $form->querySelectorAll('[data-slot="setting"][data-width="full"]');
        $this->assertCount(2, $fullRows);
        [$linksRow, $panelsRow] = iterator_to_array($fullRows);
        $this->assertSame('Links', trim($linksRow->querySelector('[data-part="label"]')->textContent));
        foreach ($links as $i => $link) {
            foreach (['label' => 'label', 'url' => 'address'] as $field => $label) {
                $input = $linksRow->querySelector('[data-part="control"] input[name="link_'.$field.'['.$i.']"]');
                $this->assertNotNull($input);
                $this->assertSame($link[$field], $input->getAttribute('value'));
                $this->assertSame(sprintf('Link %d %s', $i + 1, $label), $input->getAttribute('aria-label'));
            }
        }
        $this->assertSame('Panels', trim($panelsRow->querySelector('[data-part="label"]')->textContent));
        $this->assertSame(['panels[progress]', 'panels[header]', 'public_panels[header]'], array_map(
            fn ($input) => $input->getAttribute('name'),
            iterator_to_array($panelsRow->querySelectorAll('[data-part="control"] table input:checked'))
        ));
        foreach (['public', 'listed', 'show_names'] as $name) {
            $this->assertNotNull($form->querySelector('[data-kind="toggle"] input[type="checkbox"][data-slot="switch"][name="'.$name.'"]:checked'));
        }
    }

    public function testKitModulesRequestSettingsOnlyForTheSettingsController(): void
    {
        foreach ([
            ['StewardSettingsController', 'show', 'Steward', ['settings']],
            ['StewardSettingsController', 'save', 'Steward', ['settings']],
            ['StewardBrandingController', 'show', 'Steward', ['settings']],
            ['StewardBrandingController', 'save', 'Steward', ['settings']],
            ['StewardBrandingController', 'import', 'Steward', ['settings']],
            ['StewardBannerController', 'show', 'Steward', ['settings']],
            ['StewardBannerController', 'save', 'Steward', ['settings']],
            ['StewardProjectSettingsController', 'show', 'Steward', ['settings']],
            ['StewardProjectSettingsController', 'save', 'Steward', ['settings']],
            ['StewardProjectSettingsController', 'show', 'OtherPlugin', []],
            ['StewardAuditController', 'index', 'Steward', []],
            ['ConfigController', 'email', '', []],
            ['StewardSettingsController', 'show', 'OtherPlugin', []],
        ] as [$controller, $action, $plugin, $expected]) {
            $router = $this->route($controller, $action, $plugin);
            $modules = [];
            $this->assertSame($expected, $this->container['hook']->merge('kit:modules', $modules,
                [$router->getController(), $router->getPlugin()]), $controller.'::'.$action);
        }
    }

    public function testHarborIsRecommendedAtVersion230(): void
    {
        $manifest = json_decode(file_get_contents(dirname(__DIR__).'/plugin.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertNotContains('Harbor', array_column($manifest['requires'], 'plugin'));
        $versions = array_column($manifest['recommends'], 'min_version', 'plugin');
        $this->assertSame('2.3.0', $versions['Harbor'] ?? null);
    }

    private function seed(array $values): void
    {
        $this->container['configModel']->save($values);
        $this->container['memoryCache']->flush();
    }

    private function route(string $controller, string $action, string $plugin, array $params = []): \Kanboard\Core\Http\Router
    {
        unset($this->container['request']);
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'GET'],
            compact('controller', 'action', 'plugin') + $params, [], [], []);
        $router = $this->container['router'];
        $router->dispatch();
        return $router;
    }

    private function render(string $controller, array $params = []): string
    {
        $this->route(substr(strrchr($controller, '\\'), 1), 'show', 'Steward', $params);
        $response = new StewardBrandingResponse($this->container);
        unset($this->container['response']);
        $this->container['response'] = $response;
        (new $controller($this->container))->show();
        $this->assertSame(200, $response->code());
        return $response->body();
    }

    private function page(string $html): \Dom\Element
    {
        return \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR)
            ->querySelector(self::CONTENT.' [data-slot="settings-page"]');
    }

    private function assertField(\Dom\Element $form, string $name, string $width, string $value, string $unit = '', string $limit = ''): void
    {
        $input = $form->querySelector('input[name="'.$name.'"]');
        $this->assertNotNull($input);
        $this->assertSame($value, $input->getAttribute('value'));
        $row = $input->closest('[data-slot="setting"]');
        $this->assertSame($width, $row->getAttribute('data-width'));
        if ($unit !== '') {
            $this->assertSame($unit, trim($row->querySelector('[data-part="with-unit"]')->textContent));
            $this->assertStringContainsString($limit, $row->querySelector('[data-part="desc"]')->textContent);
        }
    }

    private function assertSettingsContract(string $html, string $layout, string $contentSelector, ?string $scope = null): void
    {
        $document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $content = $document->querySelector($contentSelector);
        $this->assertNotNull($content);
        $pages = $content->querySelectorAll('[data-slot="settings-page"]');
        $this->assertCount(1, $pages);
        $page = $pages->item(0);
        $this->assertContains($layout, ['split', 'indexed']);
        $this->assertSame($layout, $page->getAttribute('data-layout'));
        if ($scope === null) {
            $this->assertFalse($page->hasAttribute('data-scope'));
        } else {
            $this->assertSame($scope, $page->getAttribute('data-scope'));
        }

        $forms = $content->querySelectorAll('form[data-settings-form]');
        $this->assertCount(1, $forms);
        $form = $forms->item(0);
        $this->assertTrue($page->contains($form));
        $bars = $content->querySelectorAll('[data-slot="save-bar"]');
        $this->assertCount(1, $bars);
        $bar = $bars->item(0);
        $this->assertTrue($form->contains($bar));
        $this->assertTrue($bar->classList->contains('form-actions'));
        $submit = $bar->querySelector('button[type="submit"]');
        $this->assertNotNull($submit);
        $this->assertSame('Save', trim($submit->textContent));

        $settings = $page->querySelectorAll('[data-slot="setting"]');
        $this->assertGreaterThan(0, $settings->length);
        foreach ($settings as $setting) {
            $description = $setting->querySelector('[data-part="desc"].form-help');
            $this->assertNotNull($description);
            $this->assertNotSame('', trim($description->textContent));
            $width = $setting->getAttribute('data-width');
            $widthOptional = in_array($setting->getAttribute('data-kind'), ['toggle', 'action', 'readonly'], true);
            if (!$widthOptional || $setting->hasAttribute('data-width')) {
                $this->assertContains($width, ['xs', 'sm', 'md', 'lg', 'full']);
            }
        }

        foreach ($content->querySelectorAll('label[for]') as $label) {
            $id = $label->getAttribute('for');
            $this->assertNotNull($document->getElementById($id), 'Missing control for label targeting ' . $id);
        }
        $this->assertCount(0, $content->querySelectorAll('[style]'));
    }
}
