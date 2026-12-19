<?php
// Fixture for mcp.sh: one project, one task and people of every role. Prints JSON.
require '/var/www/app/app/common.php';

$tokens = new Kanboard\Plugin\McpServer\Auth\TokenStore($container['db']);
$out = ['users' => [], 'tokens' => []];
$project = $out['project'] = (int) $container['projectModel']->create(['name' => 'Plan']);
$out['task'] = (int) $container['taskCreationModel']->create(['project_id' => $project, 'title' => 'Write & send the report']);
foreach (['member' => 'project-member', 'viewer' => 'project-viewer', 'stranger' => ''] as $name => $role) {
    $password = bin2hex(random_bytes(8));
    $id = (int) $container['userModel']->create(['username' => $name, 'password' => $password, 'timezone' => 'America/New_York']);
    if ($role !== '') {
        $container['projectUserRoleModel']->addUser($project, $id, $role);
    }
    $out['users'][$name] = ['id' => $id, 'password' => $password];
    $out['tokens'][$name] = $name . ':' . $tokens->issue($id, 'live', 'write', null)['token'];
}
$out['tokens']['reader'] = 'member:' . $tokens->issue($out['users']['member']['id'], 'read', 'read', null)['token'];
echo json_encode($out);
