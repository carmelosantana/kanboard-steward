<?php
require_once __DIR__.'/support/StewardTestCase.php';
require_once __DIR__.'/support/StewardSchema.php';

use Kanboard\Core\Http\Request;
use Kanboard\Plugin\Steward\Plugin;
use Symfony\Contracts\EventDispatcher\Event;

class AssetsTest extends StewardTestCase
{
    private function pageAssets(string $controller, string $action, string $plugin, bool $markdown = true): array
    {
        \Kanboard\Plugin\Steward\Schema\version_1($this->container['db']->getConnection());
        $this->container['configModel']->save(['steward_markdown' => $markdown ? '1' : '0', 'steward_project_pages' => '1']);
        $this->container['memoryCache']->flush();
        (new Plugin($this->container))->initialize();
        unset($this->container['request']);
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'GET'],
            compact('controller', 'action', 'plugin'), [], [], []);
        $this->container['router']->dispatch();
        $this->container['dispatcher']->dispatch(new Event(), 'app.bootstrap');

        $helper = $this->container['helper']->hook;
        return [$helper->asset('css', 'template:layout:css'), $helper->asset('js', 'template:layout:js')];
    }

    /** @dataProvider markdownRoutes */
    public function testOnlyTheMarkdownBootstrapAssetsLoadOnMarkdownPages(string $controller, string $action, string $plugin): void
    {
        [$css, $js] = $this->pageAssets($controller, $action, $plugin);
        $this->assertStringContainsString('plugins/Steward/Assets/css/markdown.css', $css);
        $this->assertStringContainsString('plugins/Steward/Assets/js/steward-markdown.js', $js);
        $this->assertStringNotContainsString('highlight-github.css', $css);
        $this->assertStringNotContainsString('highlight.min.js', $js);
        $this->assertStringNotContainsString('mermaid.min.js', $js);
        foreach (['css/markdown.css', 'js/steward-markdown.js', 'vendor/highlight-github.css', 'vendor/highlight.min.js'] as $file) {
            $this->assertFileExists(dirname(__DIR__).'/Assets/'.$file);
        }
    }

    public static function markdownRoutes(): array
    {
        return [
            'task' => ['TaskViewController', 'show', ''],
            'comment' => ['CommentController', 'edit', ''],
            'project' => ['ProjectViewController', 'show', ''],
            'user activity' => ['ActivityController', 'user', ''],
            'dashboard hosting the user activity modal' => ['DashboardController', 'show', ''],
            'file viewer' => ['FileViewerController', 'show', ''],
            'public board' => ['BoardViewController', 'public', ''],
            'Steward Home' => ['StewardProjectHomeController', 'show', 'Steward'],
        ];
    }

    public function testNoMarkdownAssetsWhenMarkdownIsOff(): void
    {
        [$css, $js] = $this->pageAssets('TaskViewController', 'show', '', false);
        $this->assertStringNotContainsString('markdown.css', $css);
        $this->assertStringNotContainsString('steward-markdown.js', $js);
        $this->assertStringNotContainsString('highlight-github.css', $css);
        $this->assertStringNotContainsString('highlight.min.js', $js);
    }

    public function testNoMarkdownAssetsOnCoreSettings(): void
    {
        [$css, $js] = $this->pageAssets('ConfigController', 'email', '');
        $this->assertStringNotContainsString('markdown.css', $css);
        $this->assertStringNotContainsString('steward-markdown.js', $js);
        $this->assertStringNotContainsString('highlight-github.css', $css);
        $this->assertStringNotContainsString('highlight.min.js', $js);
    }

    /** Core's CSP allows external scripts. */
    public function testLayoutScriptsAreExternalOnly(): void
    {
        [, $js] = $this->pageAssets('TaskViewController', 'show', '');
        preg_match_all('!<script\b([^>]*)>(.*?)</script>!s', $js, $scripts, PREG_SET_ORDER);
        $this->assertCount(count($this->container['hook']->getListeners('template:layout:js')), $scripts);
        foreach ($scripts as $script) {
            $this->assertMatchesRegularExpression('/\bsrc="[^"]+"/', $script[1]);
            $this->assertSame('', $script[2]);
        }
        $this->assertStringContainsString('plugins/Steward/Assets/js/steward-markdown.js?', $js);
    }
}
