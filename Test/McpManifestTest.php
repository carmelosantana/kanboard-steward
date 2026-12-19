<?php
require_once __DIR__.'/support/StewardTestCase.php';

use Kanboard\Plugin\Steward\Plugin;

/** mcp-tools.json against the suite's description rules, the handlers and plugin.json. */
class McpManifestTest extends StewardTestCase
{
    private function manifest(): array
    {
        return json_decode((string) file_get_contents(__DIR__.'/../mcp-tools.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    // Kills: a release that forgets the manifest, a handler renamed on one side only, or one nothing calls.
    public function testVersionAndHandlers(): void
    {
        $manifest = $this->manifest();
        $plugin = new Plugin($this->container);
        $this->assertSame('Steward', $manifest['plugin']);
        $this->assertSame(json_decode((string) file_get_contents(__DIR__.'/../plugin.json'), true)['version'], $manifest['version']);
        $this->assertSame($plugin->getPluginVersion(), $manifest['version']);
        $handlers = $plugin->getMcpHandlers();
        $this->assertContainsOnlyInstancesOf(\Closure::class, $handlers);
        $used = array_merge(...array_map(fn (array $tool) => array_column($tool['actions'], 'handler'), $manifest['tools']));
        $this->assertSame(array_keys($handlers), $used);
    }

    // Kills: a name, title or description outside the limits MCP clients keep, or a tool a client cannot find by words.
    public function testDescriptionRules(): void
    {
        $words = [
            'steward_status' => ['settings', 'audit', 'list', 'search', 'pp admin', 'not available to agents'],
            'steward_site' => ['set the site name', 'announcement banner', 'feature', 'test email', 'App admin only', 'person'],
            'steward_page_read' => ['get', 'project', 'tagline', 'links', 'panels', 'project manager', 'person'],
            'steward_page_edit' => ['update', 'project', 'tagline', 'links', 'panels', 'public', 'project manager', 'person'],
        ];
        $tools = $this->manifest()['tools'];
        $this->assertSame(array_keys($words), array_column($tools, 'name'));
        foreach ($tools as $tool) {
            $name = $tool['name'];
            $this->assertMatchesRegularExpression('/^steward_[a-z_]{1,24}$/D', $name);
            $this->assertMatchesRegularExpression('/^Steward [^\n_]{1,56}$/D', $tool['title']);
            $text = $tool['description'];
            $this->assertStringStartsWith('Steward: ', $text);
            $this->assertGreaterThanOrEqual(200, strlen($text), $name);
            $this->assertLessThanOrEqual(600, strlen($text), $name);
            $sentences = preg_split('/(?<=[.!?])\s+/', $text);
            $this->assertContains(count($sentences), [2, 3, 4, 5], $name);
            $this->assertLessThan(250, strlen($sentences[0]), $name);
            $this->assertStringNotContainsString("\u{2014}", $text);
            foreach ($words[$name] as $word) {
                $this->assertStringContainsString($word, $text, $name);
            }
            $this->assertLessThanOrEqual(8, count($tool['actions']));
            foreach ($tool['argumentSchemas'] as $argument => $schema) {
                $this->assertLessThanOrEqual(160, strlen($schema['description'] ?? ''), "$name.$argument");
            }
            // McpServer adds an action enum and a "Used by" sentence per argument; the live check measures the result.
            $this->assertLessThan(3000, strlen(json_encode($tool['argumentSchemas'])), $name);
        }
    }

    // Kills: an argument no action takes, or one an action takes without a schema.
    public function testEveryArgumentIsDeclaredAndUsed(): void
    {
        foreach ($this->manifest()['tools'] as $tool) {
            $used = [];
            foreach ($tool['actions'] as $action) {
                $used = [...$used, ...$action['params']['required'], ...$action['params']['optional']];
            }
            $this->assertEqualsCanonicalizing(array_keys($tool['argumentSchemas']), array_values(array_unique($used)), $tool['name']);
        }
    }

    // Kills: read tokens reaching a write, site tools on the members' endpoint, or a publishing tool slipping back in.
    public function testProfilesAndReadTokens(): void
    {
        foreach ($this->manifest()['tools'] as $tool) {
            $read = in_array($tool['name'], ['steward_status', 'steward_page_read'], true);
            $this->assertSame($read, $tool['readTokens'] ?? false, $tool['name']);
            $this->assertSame($read, $tool['annotations']['readOnlyHint'], $tool['name']);
            $this->assertSame(str_starts_with($tool['name'], 'steward_page_') ? ['full', 'admin'] : ['admin'], $tool['profiles']);
            foreach (['public', 'listed', 'show_names', 'public_panels'] as $argument) {
                $this->assertArrayNotHasKey($argument, $tool['argumentSchemas']);
            }
        }
        $this->assertSame(['markdown', 'branding', 'project_pages', 'test_email', 'banner'],
            $this->manifest()['tools'][1]['argumentSchemas']['feature']['enum']);
    }
}
