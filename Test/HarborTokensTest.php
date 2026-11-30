<?php
require_once __DIR__.'/support/StewardTestCase.php';
require_once __DIR__.'/support/StewardSchema.php';

use Kanboard\Core\Http\Request;
use Kanboard\Plugin\Steward\Model\SwitchService;
use Kanboard\Plugin\Steward\Plugin;
use Symfony\Contracts\EventDispatcher\Event;

class HarborTokensTest extends StewardTestCase
{
    private const KIT_TOKENS = ['alert-background-color-error', 'alert-background-color-info', 'alert-background-color-success',
        'alert-border-color-error', 'alert-border-color-info', 'alert-border-color-success', 'border', 'muted', 'warning'];

    public function testOwnCssHexOnlyAsTokenFallbacks(): void
    {
        $tokens = PLUGINS_DIR.'/Harbor/Assets/css/tokens.css';
        if (is_readable($tokens)) {
            $kit = file_get_contents($tokens);
            foreach (self::KIT_TOKENS as $token) {
                $this->assertMatchesRegularExpression('/--'.preg_quote($token, '/').'\s*:/', $kit);
            }
        }

        foreach (['steward.css', 'branding.css', 'markdown.css', 'public.css'] as $file) {
            $css = file_get_contents(dirname(__DIR__).'/Assets/css/'.$file);
            $css = preg_replace('~/\*.*?\*/~s', '', $css);
            $tokens = implode('|', self::KIT_TOKENS);
            $css = preg_replace('/var\(--(?:'.$tokens.'),\s*((?:[^()]++|\((?1)\))*)\)/', 'var()', $css);
            $this->assertDoesNotMatchRegularExpression('/#[0-9a-f]{3,8}\b|\b(?:rgba?|hsla?|oklch)\(/i', $css, $file);
        }
    }

    public function testTemplatesHaveNoStaticStyle(): void
    {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__).'/Template'));
        foreach ($files as $file) {
            if ($file->getExtension() === 'php') {
                $this->assertDoesNotMatchRegularExpression('/\bstyle\s*=\s*(?!["\']--[\w-]+:\s*<\?=)/i',
                    file_get_contents($file->getPathname()), $file->getPathname());
            }
        }
    }

    /** @dataProvider assetRoutes */
    public function testAssetsLoadOnlyOnOwnRoutes(
        string $controller, string $action, string $plugin, bool $expected, bool $switched = false, bool $banner = false,
        bool $logo = false
    ): void {
        \Kanboard\Plugin\Steward\Schema\version_1($this->container['db']->getConnection());
        $this->container['configModel']->save([
            'steward_switching' => '1',
            'steward_login_links' => '1',
            'steward_banner' => $banner ? '1' : '0',
            'steward_banner_message' => 'Scheduled maintenance',
            'steward_banner_login' => '1',
            'steward_branding' => '1',
            'steward_logo_path' => $logo ? 'steward/branding/logo-abc.png' : '',
            'steward_logo_hash' => $logo ? 'abc' : '',
        ]);
        $this->container['memoryCache']->flush();
        (new Plugin($this->container))->initialize();
        unset($this->container['request']);
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'GET'],
            compact('controller', 'action', 'plugin'), [], [], []);
        $this->container['router']->dispatch();
        if ($switched) {
            $this->container['userSession']->initialize($this->container['userModel']->getById(1));
            session_set(SwitchService::SESSION_KEY, ['last_seen' => time()]);
        }
        try {
            $this->container['dispatcher']->dispatch(new Event(), 'app.bootstrap');
            foreach (['css', 'js'] as $type) {
                $html = $this->container['helper']->hook->asset($type, 'template:layout:'.$type);
                $this->assertSame($expected, str_contains($html, 'plugins/Steward/Assets/'.$type.'/steward.'.$type));
                if ($type === 'css') {
                    $this->assertSame($logo, str_contains($html, 'plugins/Steward/Assets/css/branding.css'),
                        'The configured logo appears in the shared header on every page.');
                }
            }
        } finally {
            if ($switched) {
                session_remove(SwitchService::SESSION_KEY);
            }
        }
    }

    public static function assetRoutes(): array
    {
        return [
            'Steward settings' => ['StewardSettingsController', 'show', 'Steward', true],
            'core user profile' => ['UserViewController', 'show', '', true],
            'dashboard without Steward UI' => ['DashboardController', 'show', '', false],
            'dashboard with a custom logo' => ['DashboardController', 'show', '', false, false, false, true],
            'switched dashboard' => ['DashboardController', 'show', '', true, true],
            'announcement on dashboard' => ['DashboardController', 'show', '', true, false, true],
            'announcement on login' => ['AuthController', 'login', '', true, false, true],
        ];
    }

    public function testSitewideStylesheetIsIntentional(): void
    {
        $path = dirname(__DIR__).'/Assets/css/branding.css';
        $this->assertFileExists($path);
        $this->assertLessThanOrEqual(512, filesize($path));
        $css = preg_replace('~/\*.*?\*/~s', '', file_get_contents($path));
        preg_match_all('/([^{}]+)\{/', $css, $rules);
        $selectors = array_map('trim', explode(',', implode(',', $rules[1])));
        $this->assertEqualsCanonicalizing([
            '.steward-header-logo', '.steward-login-brand', '.steward-login-logo', '.steward-login-name',
        ], $selectors, 'Only styles for the shared header and login branding may load with a configured logo.');
    }
}
