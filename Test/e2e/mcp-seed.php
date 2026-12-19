<?php
// Fixture for mcp.sh: a member, a viewer, a stranger and one task. Prints ids, passwords and tokens as JSON.
require '/var/www/app/app/common.php';

$tokens = new Kanboard\Plugin\McpServer\Auth\TokenStore($container['db']);
$out = ['passwords' => [], 'tokens' => []];
$out['project'] = (int) $container['projectModel']->create(['name' => 'Workspace']);
$elsewhere = (int) $container['projectModel']->create(['name' => 'Elsewhere']);
foreach ([
    'member' => [$out['project'], 'project-member'], 'viewer' => [$out['project'], 'project-viewer'], 'stranger' => [$elsewhere, 'project-manager'],
] as $name => [$project, $role]) {
    $password = bin2hex(random_bytes(8));
    $id = (int) $container['userModel']->create(['username' => $name, 'password' => $password, 'timezone' => 'Pacific/Kiritimati']);
    $container['projectUserRoleModel']->addUser($project, $id, $role);
    $out['passwords'][$name] = $password;
    foreach (['' => 'write', 'Read' => 'read'] as $suffix => $scope) {
        $out['tokens'][$name . $suffix] = $name . ':' . $tokens->issue($id, $scope, $scope, null)['token'];
    }
}
$out['task'] = (int) $container['taskCreationModel']->create(['project_id' => $out['project'], 'title' => 'Budget']);
$out['today'] = (new DateTimeImmutable('now', new DateTimeZone('Pacific/Kiritimati')))->format('Y-m-d');
echo json_encode($out);
