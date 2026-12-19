<?php
// Seeds the throwaway Kanboard of mcp.sh and prints its users, passwords and MCP tokens as JSON. Never for a real one.
require '/var/www/app/app/common.php';

use Kanboard\Plugin\McpServer\Auth\TokenStore;

$password = bin2hex(random_bytes(12));
$container['configModel']->save(['application_url' => getenv('E2E_ORIGIN')]);
$users = $container['userModel'];
$ids = [
    'admin' => (int) $users->create(['username' => 'e2e-admin', 'password' => $password, 'role' => 'app-admin', 'email' => 'e2e-admin@example.test']),
    'boss' => (int) $users->create(['username' => 'e2e-boss', 'password' => $password, 'role' => 'app-manager']),
    'lead' => (int) $users->create(['username' => 'e2e-lead', 'password' => $password, 'role' => 'app-user']),
    'member' => (int) $users->create(['username' => 'e2e-member', 'password' => $password, 'role' => 'app-user']),
];
$project = (int) $container['projectModel']->create(['name' => 'E2E page', 'identifier' => 'E2EPAGE']);
$other = (int) $container['projectModel']->create(['name' => 'E2E other']);
$container['projectUserRoleModel']->addUser($project, $ids['lead'], 'project-manager');
$container['projectUserRoleModel']->addUser($project, $ids['member'], 'project-member');
$tokens = new TokenStore($container['db']);
$out = ['password' => $password, 'ids' => $ids, 'project' => $project, 'other' => $other];
foreach ($ids as $name => $id) {
    $out[$name] = 'e2e-'.$name.':'.$tokens->issue($id, $name, 'write', null)['token'];
    $out[$name.'Read'] = 'e2e-'.$name.':'.$tokens->issue($id, $name.' read', 'read', null)['token'];
}
echo json_encode($out);
