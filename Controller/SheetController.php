<?php

namespace Kanboard\Plugin\Reckoner\Controller;

use InvalidArgumentException;
use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Controller\PageNotFoundException;
use Kanboard\Plugin\Reckoner\Model\Limits;
use Kanboard\Plugin\Reckoner\Model\MarkdownTable;
use Kanboard\Plugin\Reckoner\Model\OwnerMovedException;
use Kanboard\Plugin\Reckoner\Model\SheetLimitException;
use Kanboard\Plugin\Reckoner\Model\StaleSheetException;
use UnexpectedValueException;

class SheetController extends BaseController
{
    use JsonBody;

    public function create(): void
    {
        $post = $this->checkFormMethod(allowGet: true);
        $taskId = $this->queryId('task_id');
        $projectId = $this->queryId('project_id');
        $userId = $this->userSession->getId();
        $access = $this->reckonerSheetAccess;
        $ownerProjectId = $taskId === null ? $projectId : $access->taskProject($userId, $taskId, edit: false);
        if ($ownerProjectId === null || ($projectId !== null && $projectId !== $ownerProjectId)
            || !$access->canRead($userId, $ownerProjectId)
        ) {
            throw new PageNotFoundException();
        }
        if (!$access->canEdit($userId, $ownerProjectId)) {
            throw new AccessForbiddenException();
        }

        if (!$post) {
            $this->page('create', t('New sheet'), ['taskId' => $taskId, 'projectId' => $ownerProjectId]);
            return;
        }

        try {
            $sheetId = $this->reckonerSheetModel->createWithLines(
                $taskId, $taskId === null ? $ownerProjectId : null, $this->formTitle(), [], $userId, $ownerProjectId
            );
            $this->redirectToSheet($sheetId, $taskId, $ownerProjectId);
        } catch (OwnerMovedException) {
            throw new PageNotFoundException();
        } catch (InvalidArgumentException) {
            $this->response->text(t('Enter a valid sheet title.'), 400);
        } catch (SheetLimitException) {
            $this->response->text(t('Too many sheets for this owner.'), 400);
        }
    }

    public function rename(): void
    {
        $post = $this->checkFormMethod(allowGet: true);
        $sheet = $this->sheet(edit: true);
        if (!$post) {
            $this->page('rename', t('Rename sheet'), compact('sheet'));
            return;
        }

        try {
            if (!$this->reckonerSheetModel->rename(
                (int) $sheet['id'], $this->formTitle(), $this->userSession->getId(), (int) $sheet['owner_project_id']
            )) {
                throw new PageNotFoundException();
            }
            $this->redirectToOwner($sheet);
        } catch (OwnerMovedException) {
            throw new PageNotFoundException();
        } catch (InvalidArgumentException) {
            $this->response->text(t('Enter a valid sheet title.'), 400);
        }
    }

    public function save(): void
    {
        if (!$this->request->isPost()) {
            throw AccessForbiddenException::getInstance()->withoutLayout();
        }
        $mediaType = explode(';', $this->request->getServerVariable('CONTENT_TYPE'), 2)[0];
        if (strcasecmp(trim($mediaType), 'application/json') === 0) {
            $this->saveJson();
            return;
        }

        $this->checkCSRFForm();
        $sheet = $this->sheet(edit: true);
        $source = $this->request->getRawValue('lines');
        $revision = $this->positiveId($this->request->getRawValue('revision'));
        if (!is_string($source) || $revision === null) {
            $this->response->text(t('Expected a revision and lines.'), 400);
            return;
        }
        if (strlen($source) > Limits::BODY_MAX_BYTES) {
            $this->response->text(t('Request body is too large.'), 413);
            return;
        }

        $lines = $source === '' ? [] : preg_split('/\r\n|\r|\n/', $source, Limits::SHEET_LINES_MAX + 1);
        try {
            $this->replaceLines($sheet, $lines, $revision);
        } catch (UnexpectedValueException $error) {
            $this->response->text($error->getMessage(), $error->getCode());
            return;
        }
        $this->redirectToOwner($sheet);
    }

    public function confirm(): void
    {
        $sheet = $this->sheet(edit: true);
        $this->page('remove', t('Delete sheet'), compact('sheet'));
    }

    public function remove(): void
    {
        $this->checkFormMethod();
        $sheet = $this->sheet(edit: true);
        try {
            $removed = $this->reckonerSheetModel->remove((int) $sheet['id'], (int) $sheet['owner_project_id']);
        } catch (OwnerMovedException) {
            throw new PageNotFoundException();
        }
        if (!$removed) {
            throw new PageNotFoundException();
        }
        $this->redirectToOwner($sheet, removed: true);
    }

    public function show(): void
    {
        $sheet = $this->sheet();
        $this->page('editor', $sheet['title'], $this->editorData($sheet));
    }

    public function read(): void
    {
        if ($this->queryId('project_id') === null) {
            throw new PageNotFoundException();
        }
        $sheetId = $this->queryId('id') ?? throw new PageNotFoundException();
        $this->response->html($this->template->render('Reckoner:sheet/editor', $this->editorData($this->sheet(sheetId: $sheetId))));
    }

    public function markdown(): void
    {
        $sheet = $this->sheet();
        $this->response->text(MarkdownTable::render($this->evaluatedLines($sheet)));
    }

    private function saveJson(): void
    {
        try {
            $body = $this->jsonBody();
            $sheetId = $body['sheet_id'] ?? null;
            $revision = $body['revision'] ?? null;
            $lines = $body['lines'] ?? null;
            if (!is_int($sheetId) || $sheetId < 1 || !is_int($revision) || $revision < 1
                || !is_array($lines) || array_diff(array_keys($body), ['sheet_id', 'revision', 'lines']) !== []
            ) {
                throw new UnexpectedValueException(t('Expected a sheet id, revision and list of expressions.'), 400);
            }

            $sheet = $this->sheet(edit: true, sheetId: $sheetId);
            $result = ['revision' => $this->replaceLines($sheet, $lines, $revision),
                'lines' => $this->reckonerSheetEvaluator->evaluate($lines)];
        } catch (PageNotFoundException) {
            $this->response->json(['error' => t('Page not found')], 404);
            return;
        } catch (AccessForbiddenException) {
            $this->response->json(['error' => t('Access Forbidden')], 403);
            return;
        } catch (UnexpectedValueException $error) {
            $this->response->json(['error' => $error->getMessage()], $error->getCode());
            return;
        }

        $this->response->json($result, 200);
    }

    private function replaceLines(array $sheet, array $lines, int $revision): int
    {
        try {
            return $this->reckonerLineModel->replaceAll(
                (int) $sheet['id'], $lines, $revision, $this->userSession->getId(), (int) $sheet['owner_project_id']
            );
        } catch (OwnerMovedException) {
            throw new PageNotFoundException();
        } catch (StaleSheetException $error) {
            throw new UnexpectedValueException(t('This sheet changed; reload.'), 409, $error);
        } catch (InvalidArgumentException $error) {
            throw new UnexpectedValueException(t('Expressions must be valid UTF-8 text without NUL bytes.'), 400, $error);
        } catch (SheetLimitException $error) {
            throw new UnexpectedValueException(t('Reduce the number or length of the expressions.'), 400, $error);
        }
    }

    private function checkFormMethod(bool $allowGet = false): bool
    {
        if ($allowGet && $this->request->getMethod() === 'GET') {
            return false;
        }
        if (!$this->request->isPost()) {
            throw AccessForbiddenException::getInstance()->withoutLayout();
        }
        $this->checkCSRFForm();
        return true;
    }

    private function sheet(bool $edit = false, ?int $sheetId = null): array
    {
        $querySheetId = $this->queryId('sheet_id');
        if ($sheetId !== null && $querySheetId !== null && $querySheetId !== $sheetId) {
            throw new PageNotFoundException();
        }
        $sheetId ??= $querySheetId ?? throw new PageNotFoundException();
        $projectId = $this->queryId('project_id');
        $taskId = $this->queryId('task_id');
        $userId = $this->userSession->getId();
        $access = $this->reckonerSheetAccess;

        $sheet = $access->readableSheet($userId, $sheetId, $projectId, $taskId) ?? throw new PageNotFoundException();
        if ($edit) {
            $ownerProjectId = (int) $sheet['owner_project_id'];
            $sheet = $access->editableSheet($userId, $sheetId, $ownerProjectId, $taskId);
            if ($sheet === null) {
                if ($access->readableSheet($userId, $sheetId, $ownerProjectId, $taskId) === null) {
                    throw new PageNotFoundException();
                }
                throw new AccessForbiddenException();
            }
        }
        return $sheet;
    }

    private function queryId(string $name): ?int
    {
        $value = $this->request->getStringParam($name, null);
        return $value === null ? null : ($this->positiveId($value) ?? throw new PageNotFoundException());
    }

    private function positiveId(mixed $value): ?int
    {
        if (!is_int($value) && (!is_string($value) || !ctype_digit($value))) {
            return null;
        }

        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $id === false ? null : $id;
    }

    private function formTitle(): string
    {
        $title = $this->request->getRawValue('title');
        if (!is_string($title)) {
            throw new InvalidArgumentException('Expected a sheet title.');
        }
        return $title;
    }

    private function editorData(array $sheet): array
    {
        return [
            'sheet' => $sheet,
            'lines' => $this->evaluatedLines($sheet),
            'editable' => $this->reckonerSheetAccess->canEdit($this->userSession->getId(), (int) $sheet['owner_project_id']),
            'csrfToken' => $this->token->getReusableCSRFToken(),
        ];
    }

    private function evaluatedLines(array $sheet): array
    {
        $sheetId = (int) $sheet['id'];
        $expressions = $this->reckonerLineModel->expressions($sheetId);
        if (!$this->reckonerSheetAccess->stillOwnedBy($sheetId, (int) $sheet['owner_project_id'])) {
            throw new PageNotFoundException();
        }
        return $this->reckonerSheetEvaluator->evaluate($expressions);
    }

    private function page(string $view, string $title, array $data): void
    {
        $this->response->html($this->helper->layout->app('Reckoner:sheet/'.$view, ['title' => $title] + $data));
    }

    private function redirectToOwner(array $sheet, bool $removed = false): void
    {
        $this->redirectToSheet($removed ? null : (int) $sheet['id'],
            $sheet['task_id'] === null ? null : (int) $sheet['task_id'], (int) $sheet['owner_project_id']);
    }

    private function redirectToSheet(?int $sheetId, ?int $taskId, int $projectId): void
    {
        $url = $this->helper->url;
        $project = ['project_id' => $projectId];
        if ($taskId !== null) {
            $params = $project + ['task_id' => $taskId, 'reckoner_sheet' => $sheetId];
            $target = $url->to('TaskViewController', 'show', array_filter($params), anchor: 'reckoner-sheets');
        } elseif ($sheetId !== null) {
            $target = $url->to('SheetController', 'show', $project + ['plugin' => 'Reckoner', 'sheet_id' => $sheetId]);
        } else {
            $target = $url->to('ProjectViewController', 'show', $project);
        }
        $this->response->redirect($target);
    }
}
