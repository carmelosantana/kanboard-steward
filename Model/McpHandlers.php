<?php
namespace Kanboard\Plugin\Steward\Model;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Base;
use Kanboard\Model\ProjectModel;

/**
 * What Steward's MCP handlers share. McpServer calls them with the declared arguments only, as the token's user;
 * every handler checks that user itself. An InvalidArgumentException's message reaches the caller, so it is in
 * plain English and never holds a secret.
 */
abstract class McpHandlers extends Base
{
    /** @var ?list<string> every project's core token */
    private ?array $projectTokens = null;

    /** Signed in, and no other plugin has replaced one of Steward's access rules (what FeatureGate does on the web). */
    protected function requireSession(): void
    {
        if (! $this->userSession->isLogged() || $this->container['stewardAcl']->isBroken()) {
            throw new AccessDeniedException('Access denied');
        }
    }

    /** Call it after the permission check, so a refused caller learns nothing about the settings. */
    protected function requireFeature(string $feature, string $name): void
    {
        if (! $this->container['stewardFeatures']->isEnabled($feature)) {
            throw new InvalidArgumentException($name.' is off. An app admin can turn it on in Settings > Steward.');
        }
    }

    /** A project's token opens its public board, and people paste such links into texts. */
    protected function hideTokens(string $text): string
    {
        $this->projectTokens ??= $this->db->table(ProjectModel::TABLE)->neq('token', '')->findAllByColumn('token');
        return PublicPage::hide($text, $this->projectTokens);
    }

    protected function pageUrl(string $controller, string $action, array $params = []): string
    {
        return $this->helper->url->to($controller, $action, ['plugin' => 'Steward'] + $params, '', true);
    }
}
