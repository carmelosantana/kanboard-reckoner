<?php

namespace Kanboard\Plugin\Reckoner\Test;

use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Reckoner\Model\SheetAccess;
use Kanboard\Plugin\Reckoner\Plugin;
use KanboardTests\units\Base;

class SheetAccessTest extends Base
{
    private SheetAccess $access;

    protected function setUp(): void
    {
        parent::setUp();
        (new Plugin($this->container))->initialize();
        (new SchemaHandler($this->container))->loadSchema('Reckoner');
        $this->access = $this->container['reckonerSheetAccess'];
    }

    public function testAccessUsesPersistedActorEvenDuringAnAdminSession(): void
    {
        $project = $this->project('Project');
        $admin = $this->user('admin-actor', Role::APP_ADMIN);
        $outsider = $this->user('outsider', Role::APP_MANAGER);
        $inactive = $this->user('inactive-admin', Role::APP_ADMIN);

        $this->assertTrue($this->access->canRead($admin, $project));
        $this->assertTrue($this->access->canEdit($admin, $project));
        $this->assertFalse($this->access->canRead($admin, 999999));
        $this->assertFalse($this->access->canEdit($admin, 999999));

        $this->container['userSession']->initialize($this->container['userModel']->getById($admin));
        $this->assertTrue($this->container['userSession']->isAdmin());
        $this->assertTrue($this->container['userModel']->disable($inactive));

        foreach ([$outsider, $inactive, 999999] as $actor) {
            $this->assertFalse($this->access->canRead($actor, $project));
            $this->assertFalse($this->access->canEdit($actor, $project));
        }
    }

    public function testProjectRolesIncludeGroupAndCustomMembership(): void
    {
        $project = $this->project('Project');
        foreach ([Role::PROJECT_MANAGER, Role::PROJECT_MEMBER, Role::PROJECT_VIEWER] as $role) {
            $actor = $this->user($role);
            $this->assertTrue($this->container['projectUserRoleModel']->addUser($project, $actor, $role));
            $this->assertTrue($this->access->canRead($actor, $project));
            $this->assertSame($role !== Role::PROJECT_VIEWER, $this->access->canEdit($actor, $project));
        }

        $groupActor = $this->user('group-member');
        $group = $this->container['groupModel']->create('Contributors');
        $this->assertTrue($this->container['groupMemberModel']->addUser($group, $groupActor));
        $this->assertTrue($this->container['projectGroupRoleModel']->addGroup($project, $group, Role::PROJECT_MEMBER));
        $this->assertTrue($this->access->canRead($groupActor, $project));
        $this->assertTrue($this->access->canEdit($groupActor, $project));

        $custom = $this->user('custom-member');
        $this->assertGreaterThan(0, $this->container['projectRoleModel']->create($project, 'Contributor'));
        $this->assertTrue($this->container['projectUserRoleModel']->addUser($project, $custom, 'Contributor'));
        $this->assertTrue($this->access->canRead($custom, $project));
        $this->assertSame(
            $this->container['projectAuthorization']->isAllowed('SubtaskController', 'save', Role::PROJECT_MEMBER),
            $this->access->canEdit($custom, $project)
        );
    }

    public function testUnknownInaccessibleAndMismatchedSheetsHaveTheSameResult(): void
    {
        $project = $this->project('Origin');
        $other = $this->project('Other');
        $task = $this->task($project);
        $otherTask = $this->task($project);
        $member = $this->member($project, 'member');
        $both = $this->member($project, 'both');
        $this->assertTrue($this->container['projectUserRoleModel']->addUser($other, $both, Role::PROJECT_MEMBER));
        $viewer = $this->user('viewer');
        $this->assertTrue($this->container['projectUserRoleModel']->addUser($project, $viewer, Role::PROJECT_VIEWER));

        $sheets = $this->container['reckonerSheetModel'];
        $taskSheet = $sheets->createForTask($task, 'Task sheet', $member, $project);
        $projectSheet = $sheets->createForProject($project, 'Project sheet', $member, $project);
        $foreignSheet = $sheets->createForProject($other, 'Foreign sheet', $both, $other);

        $this->assertSame($sheets->get($taskSheet), $this->access->readableSheet($viewer, $taskSheet, $project, $task));
        $this->assertNull($this->access->editableSheet($viewer, $taskSheet, $project, $task));
        $this->assertSame($sheets->get($taskSheet), $this->access->editableSheet($member, $taskSheet, $project, $task));
        $this->assertSame($sheets->get($projectSheet), $this->access->readableSheet($member, $projectSheet, $project));

        foreach ([
            [$member, 999999], [$member, $foreignSheet], [$both, $foreignSheet, $project],
            [$both, $taskSheet, $other, $task], [$both, $taskSheet, $project, $otherTask],
            [$both, $projectSheet, $project, $task],
        ] as $arguments) {
            $this->assertNull($this->access->readableSheet(...$arguments));
            $this->assertNull($this->access->editableSheet(...$arguments));
        }

        $this->assertSame($project, $this->access->taskProject($viewer, $task, false));
        $this->assertNull($this->access->taskProject($viewer, $task, true));
        $this->assertNull($this->access->taskProject($member, 999999, false));
    }

    public function testTaskMoveImmediatelyChangesWhichMembersHaveAccess(): void
    {
        $origin = $this->project('Origin');
        $destination = $this->project('Destination');
        $task = $this->task($origin);
        $oldMember = $this->member($origin, 'old-member');
        $newMember = $this->member($destination, 'new-member');
        $sheets = $this->container['reckonerSheetModel'];
        $sheet = $sheets->createForTask($task, 'Task sheet', $oldMember, $origin);

        $this->assertSame($origin, $this->access->taskProject($oldMember, $task, true));
        $this->assertNull($this->access->readableSheet($newMember, $sheet));
        $this->assertTrue($this->container['taskProjectMoveModel']->moveToProject($task, $destination));
        $this->assertNull($this->access->taskProject($oldMember, $task, false));
        $this->assertNull($this->access->readableSheet($oldMember, $sheet));
        $this->assertNull($this->access->editableSheet($newMember, $sheet, $origin, $task));
        $this->assertSame($destination, $this->access->taskProject($newMember, $task, true));
        $this->assertTrue($this->container['projectModel']->remove($origin));
        $this->assertSame($sheets->get($sheet), $this->access->editableSheet($newMember, $sheet, $destination, $task));
        $this->assertNotNull($this->access->readableSheet($newMember, $sheet));
    }

    private function user(string $name, string $role = Role::APP_USER): int
    {
        return $this->container['userModel']->create(['username' => $name, 'role' => $role]);
    }

    private function member(int $project, string $name): int
    {
        $actor = $this->user($name);
        $this->assertTrue($this->container['projectUserRoleModel']->addUser($project, $actor, Role::PROJECT_MEMBER));
        return $actor;
    }

    private function project(string $name): int
    {
        return (int) $this->container['projectModel']->create(['name' => $name]);
    }

    private function task(int $project): int
    {
        return $this->container['taskCreationModel']->create(['title' => 'Task', 'project_id' => $project]);
    }
}
