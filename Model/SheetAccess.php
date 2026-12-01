<?php

namespace Kanboard\Plugin\Reckoner\Model;

use Kanboard\Core\Base;
use Kanboard\Core\Security\Role;

final class SheetAccess extends Base
{
    public function canRead(int $userId, int $projectId): bool
    {
        return $this->canAccess($userId, $projectId, 'ProjectViewController', 'show');
    }

    public function canEdit(int $userId, int $projectId): bool
    {
        return $this->canAccess($userId, $projectId, 'SubtaskController', 'save');
    }

    public function readableSheet(int $userId, int $sheetId, ?int $projectId = null, ?int $taskId = null): ?array
    {
        return $this->accessibleSheet($userId, $sheetId, $projectId, $taskId, false);
    }

    public function editableSheet(int $userId, int $sheetId, ?int $projectId = null, ?int $taskId = null): ?array
    {
        return $this->accessibleSheet($userId, $sheetId, $projectId, $taskId, true);
    }

    public function stillOwnedBy(int $sheetId, int $projectId): bool
    {
        $sheet = $this->reckonerSheetModel->get($sheetId);
        return isset($sheet['owner_project_id']) && (int) $sheet['owner_project_id'] === $projectId;
    }

    public function taskProject(int $userId, int $taskId, bool $edit): ?int
    {
        $projectId = $this->taskFinderModel->getProjectId($taskId);
        $allowed = $edit ? $this->canEdit($userId, $projectId) : $this->canRead($userId, $projectId);

        return $allowed ? $projectId : null;
    }

    private function accessibleSheet(int $userId, int $sheetId, ?int $projectId, ?int $taskId, bool $edit): ?array
    {
        $sheet = $this->reckonerSheetModel->get($sheetId);
        if ($sheet === null) {
            return null;
        }

        $ownerProjectId = (int) $sheet['owner_project_id'];
        if (($projectId !== null && $projectId !== $ownerProjectId)
            || ($taskId !== null && ($sheet['task_id'] === null || $taskId !== (int) $sheet['task_id']))
        ) {
            return null;
        }

        $allowed = $edit ? $this->canEdit($userId, $ownerProjectId) : $this->canRead($userId, $ownerProjectId);
        return $allowed ? $sheet : null;
    }

    private function canAccess(int $userId, int $projectId, string $controller, string $action): bool
    {
        if ($userId <= 0 || $projectId <= 0) {
            return false;
        }

        $actor = $this->userModel->getById($userId);
        if ((int) ($actor['is_active'] ?? 0) !== 1 || !$this->projectModel->exists($projectId)) {
            return false;
        }
        if ($actor['role'] === Role::APP_ADMIN) {
            return true;
        }
        if (!$this->applicationAuthorization->isAllowed($controller, $action, $actor['role'])) {
            return false;
        }

        $role = $this->projectUserRoleModel->getUserRole($projectId, $userId);
        if ($this->role->isCustomProjectRole($role)) {
            $role = Role::PROJECT_MEMBER;
        }

        return $this->projectAuthorization->isAllowed($controller, $action, $role);
    }
}
