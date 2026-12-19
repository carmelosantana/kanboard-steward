<?php
namespace Kanboard\Plugin\Steward\Model;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;

/**
 * MCP handlers for steward_page_read and steward_page_edit: the project's managers and app admins, like the
 * settings page. Publishing, listing and the public panels are a person's decision, so nothing here changes them.
 */
class McpPages extends McpHandlers
{
    private const FIELDS = ['tagline', 'links', 'panels'];

    public function read(array $args): array
    {
        return $this->page($this->project($args['project_id']));
    }

    public function update(array $args): array
    {
        $project = $this->project($args['project_id']);
        $values = array_intersect_key($args, array_flip(self::FIELDS));
        if ($values === []) {
            throw new InvalidArgumentException('Send at least one of '.implode(', ', self::FIELDS).'.');
        }
        $settings = new ProjectPageSettings($this->container);
        if (isset($values['links'])) {
            $values['links'] = array_map(self::parseLink(...), $values['links']);
        }
        // The stored switch, not get(): with core public access off the page is hidden, but it returns with that access.
        $errors = $settings->storedPublic((int) $project['id']) ? ['public' => true] : $settings->saveIfPrivate((int) $project['id'], $values);
        if (isset($errors['public'])) {
            throw new InvalidArgumentException('This page is public, or will be again when public access returns, so an edit would publish. A person edits it at '
                .$this->settingsUrl($project));
        }
        if ($errors !== []) {
            throw new InvalidArgumentException(implode('. ', $errors).'.');
        }
        return $this->page($project);
    }

    /** The project, for a caller who may open its page settings. An unknown id and a refusal look the same. */
    private function project(int $id): array
    {
        $this->requireSession();
        // Load it first: hasProjectAccess() says yes to an admin whatever the id is.
        $project = $this->projectModel->getById($id);
        if (empty($project) || ! $this->helper->user->hasProjectAccess('StewardProjectSettingsController', 'save', $id)) {
            throw new AccessDeniedException('Access denied');
        }
        $this->requireFeature('project_pages', 'Project pages');
        return $project;
    }

    private function page(array $project): array
    {
        $id = (int) $project['id'];
        $settings = new ProjectPageSettings($this->container);
        $page = $settings->get($id);
        $returns = $settings->storedPublic($id);
        return [
            'project_id' => $id,
            'tagline' => $this->hideTokens($page['tagline']),
            'links' => array_map(fn (array $link) => $this->hideTokens($link['label'].' | '.$link['url']), $page['links']),
            'panels' => $page['panels'],
            'public_panels' => $page['public_panels'],
            'show_names' => $page['show_names'],
            'is_public' => $page['public'],
            'is_listed' => $page['listed'],
            'core_public_access' => ! empty($project['is_public']),
            'returns_with_public_access' => $returns && ! $page['public'],
            'public_pages_enabled' => $this->container['stewardFeatures']->isEnabled('public_pages'),
            'can_edit' => ! $returns,
            // The other public address holds the project's token, so it is never returned.
            'directory_url' => $this->directoryUrl($project),
            'settings_url' => $this->settingsUrl($project),
        ];
    }

    /** The page's address under /explore, or null unless it opens there. */
    private function directoryUrl(array $project): ?string
    {
        $identifier = trim((string) ($project['identifier'] ?? ''));
        if (! $this->container['stewardFeatures']->isEnabled('explore')
            || (int) ((new PublicPage($this->container))->findListed($identifier)['project']['id'] ?? 0) !== (int) $project['id']) {
            return null;
        }
        return $this->pageUrl('StewardExploreController', 'show', ['identifier' => $identifier]);
    }

    private function settingsUrl(array $project): string
    {
        return $this->pageUrl('StewardProjectSettingsController', 'show', ['project_id' => $project['id']]);
    }

    /** `Label | https://…`, split at the last bar with spaces around it: a label may hold one, an address has no spaces. */
    private static function parseLink(string $link): array
    {
        if (preg_match('/^(.*\S)\s+\|\s+(\S+)$/us', trim($link), $m) !== 1) {
            throw new InvalidArgumentException('Write each link as: Label | https://example.org');
        }
        return ['label' => $m[1], 'url' => $m[2]];
    }
}
