<?php

namespace Kanboard\Plugin\TimeBlock\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\TimeBlock\Model\TimeBlockModel;

/**
 * TimeBlock controller.
 *
 * save()  — parse a date + start/end time into two unix timestamps and persist
 *           the block. Write-ACL + CSRF gated.
 * clear() — remove the task's block. Write-ACL + CSRF gated.
 *
 * @package Kanboard\Plugin\TimeBlock\Controller
 * @author  Carmelo Santana
 */
class TimeBlockController extends BaseController
{
    public function save(): void
    {
        $task = $this->getTask();

        if (! $this->helper->user->hasProjectAccess('TaskModificationController', 'edit', $task['project_id'])) {
            throw new AccessForbiddenException();
        }

        $this->checkCSRFForm();

        $values = $this->request->getValues();
        $parsed = self::parseTimes(
            isset($values['date'])       ? (string) $values['date']       : '',
            isset($values['start_time']) ? (string) $values['start_time'] : '',
            isset($values['end_time'])   ? (string) $values['end_time']   : ''
        );

        $taskId = (int) $task['id'];

        if ($parsed === null) {
            $this->flash->failure(t('Invalid time block: fill every field and make the end time later than the start time.'));
        } elseif ($this->timeBlockModel->set($taskId, $parsed['start'], $parsed['end'])) {
            $this->flash->success(t('Time block saved.'));
        } else {
            $this->flash->failure(t('Unable to save the time block.'));
        }

        $this->redirectToTask($taskId, (int) $task['project_id']);
    }

    public function clear(): void
    {
        $task = $this->getTask();

        if (! $this->helper->user->hasProjectAccess('TaskModificationController', 'edit', $task['project_id'])) {
            throw new AccessForbiddenException();
        }

        $this->checkCSRFForm();

        $taskId = (int) $task['id'];
        $this->timeBlockModel->clear($taskId);
        $this->flash->success(t('Time block cleared.'));

        $this->redirectToTask($taskId, (int) $task['project_id']);
    }

    /** See TimeBlockModel::parseTimes(), which the MCP tools share. */
    public static function parseTimes(string $date, string $start, string $end): ?array
    {
        return TimeBlockModel::parseTimes($date, $start, $end);
    }

    private function redirectToTask(int $taskId, int $projectId): void
    {
        $this->response->redirect($this->helper->url->to('TaskViewController', 'show', array(
            'task_id'    => $taskId,
            'project_id' => $projectId,
        )));
    }
}
