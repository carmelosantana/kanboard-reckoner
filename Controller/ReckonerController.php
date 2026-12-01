<?php

namespace Kanboard\Plugin\Reckoner\Controller;

use InvalidArgumentException;
use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\Reckoner\Model\EvalError;
use Kanboard\Plugin\Reckoner\Model\Formatter;
use Kanboard\Plugin\Reckoner\Model\Limits;
use Kanboard\Plugin\Reckoner\Model\OwnerMovedException;
use Kanboard\Plugin\Reckoner\Model\SheetLimitException;
use UnexpectedValueException;

class ReckonerController extends BaseController
{
    use JsonBody;

    public function index(): void
    {
        $this->response->html($this->helper->layout->app('Reckoner:reckoner/index', [
            'title' => t('Reckoner'),
            'csrfToken' => $this->token->getReusableCSRFToken(),
        ]));
    }

    public function panel(): void
    {
        if ($this->request->getMethod() !== 'GET' || !$this->userModel->isActive($this->userSession->getId())) {
            throw AccessForbiddenException::getInstance()->withoutLayout();
        }

        $this->response->html($this->template->render('Reckoner:reckoner/panel', [
            'csrfToken' => $this->token->getReusableCSRFToken(),
        ]));
    }

    public function evaluate(): void
    {
        $this->respondToJson($this->evaluateBody(...));
    }

    public function saveTape(): void
    {
        $this->respondToJson($this->saveTapeBody(...));
    }

    private function respondToJson(callable $action): void
    {
        if (!$this->request->isPost()) {
            throw AccessForbiddenException::getInstance()->withoutLayout();
        }

        try {
            $result = $action($this->jsonBody());
        } catch (UnexpectedValueException $error) {
            $this->response->json(['error' => $error->getMessage()], $error->getCode());
            return;
        }

        $this->response->json($result, 200);
    }

    private function evaluateBody(array $body): array
    {
        if (array_keys($body) === ['expression'] && is_string($body['expression'])) {
            try {
                $value = $this->reckonerEvaluator->evaluate($body['expression']);
                return Formatter::format($value, $this->reckonerClock);
            } catch (EvalError $error) {
                return ['kind' => 'error', 'error' => $error->getMessage()];
            }
        }

        if (array_keys($body) === ['lines'] && $this->isLineList($body['lines'])) {
            return ['lines' => $this->reckonerSheetEvaluator->evaluate($body['lines'])];
        }

        throw new UnexpectedValueException(t('Expected one expression or a list of expressions.'), 400);
    }

    private function saveTapeBody(array $body): array
    {
        $taskId = $body['task_id'] ?? null;
        $projectId = $body['project_id'] ?? null;
        $title = $body['title'] ?? null;
        $lines = $body['lines'] ?? null;
        if (array_diff(array_keys($body), ['task_id', 'project_id', 'title', 'lines']) !== []
            || ($taskId === null && $projectId === null)
            || (array_key_exists('task_id', $body) && !$this->isOwnerId($taskId))
            || (array_key_exists('project_id', $body) && !$this->isOwnerId($projectId))
            || !is_string($title) || !$this->isLineList($lines)
        ) {
            throw new UnexpectedValueException(t('Expected a sheet owner, title and list of expressions.'), 400);
        }

        $userId = $this->userSession->getId();
        $ownerProjectId = $this->checkTapeOwner($userId, $taskId, $projectId);

        try {
            $sheetId = $this->reckonerSheetModel->createWithLines(
                $taskId, $taskId === null ? $ownerProjectId : null, $title, $lines, $userId, $ownerProjectId
            );
        } catch (OwnerMovedException $error) {
            throw new UnexpectedValueException(t('Page not found'), 404, $error);
        } catch (InvalidArgumentException $error) {
            throw new UnexpectedValueException(t('Check the sheet owner, title and expressions.'), 400, $error);
        } catch (SheetLimitException $error) {
            throw new UnexpectedValueException(t('Check the number of sheets and the length of the expressions.'), 400, $error);
        }

        return [
            'sheet_id' => $sheetId,
            'url' => $this->helper->url->to('SheetController', 'show', [
                'plugin' => 'Reckoner',
                'sheet_id' => $sheetId,
            ]),
        ];
    }

    private function checkTapeOwner(int $userId, ?int $taskId, ?int $projectId): int
    {
        $access = $this->reckonerSheetAccess;
        $editableProject = $taskId !== null
            ? $access->taskProject($userId, $taskId, edit: true)
            : ($access->canEdit($userId, $projectId) ? $projectId : null);

        if ($editableProject !== null && ($projectId === null || $editableProject === $projectId)) {
            return $editableProject;
        }

        if ($editableProject === null) {
            $readableProject = $taskId !== null
                ? $access->taskProject($userId, $taskId, edit: false)
                : ($access->canRead($userId, $projectId) ? $projectId : null);
            if ($readableProject !== null && ($projectId === null || $readableProject === $projectId)) {
                throw new UnexpectedValueException(t('Access Forbidden'), 403);
            }
        }

        throw new UnexpectedValueException(t('Page not found'), 404);
    }

    private function isOwnerId(mixed $id): bool
    {
        return is_int($id) && $id > 0;
    }

    private function isLineList(mixed $lines): bool
    {
        if (!is_array($lines) || count($lines) > Limits::SHEET_LINES_MAX) {
            return false;
        }

        foreach ($lines as $line) {
            if (!is_string($line)) {
                return false;
            }
        }

        return true;
    }
}
