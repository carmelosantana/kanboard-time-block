<?php

declare(strict_types=1);

namespace Kanboard\Plugin\TimeBlock\Model;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Base;
use RuntimeException;

/**
 * The MCP time block tools. McpServer has already authenticated a named token.
 * Days and times are the caller's own, as on the task page.
 */
final class McpBlocks extends Base
{
    private const DEFAULT_LIMIT = 50;
    private const MAX_LIMIT = 200;
    private const MAX_DAYS = 366;
    private const MAX_TITLE = 200;

    public function listBlocks(array $args): array
    {
        $user = $this->caller();
        $project = $args['project_id'] ?? null;
        if ($project !== null && ! in_array($project, $this->timeBlockModel->accessibleProjectIds($user), true)) {
            throw new AccessDeniedException();
        }
        [$start, $end] = self::range($args['from'], $args['to']);
        $limit = $args['limit'] ?? self::DEFAULT_LIMIT;
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new InvalidArgumentException('limit must be from 1 to ' . self::MAX_LIMIT . '.');
        }
        $offset = $args['offset'] ?? 0;
        if ($offset < 0) {
            throw new InvalidArgumentException('offset must be 0 or more.');
        }

        $blocks = $this->timeBlockModel->blocksInRange($user, [
            'project_ids'    => $project === null ? [] : [$project],
            'assignee_id'    => $args['assignee_id'] ?? 0,
            'hide_completed' => $args['open_only'] ?? false,
        ], $start, $end);
        usort($blocks, static fn (array $a, array $b): int => [$a['start'], $a['task_id']] <=> [$b['start'], $b['task_id']]);

        return [
            'blocks' => array_map(static fn (array $block): array => [
                'task_id'     => $block['task_id'],
                'title'       => mb_substr($block['title'], 0, self::MAX_TITLE),
                'project_id'  => $block['project_id'],
                'assignee_id' => $block['owner_id'],
            ] + self::times($block), array_slice($blocks, $offset, $limit)),
            'timezone'    => $this->timezoneModel->getCurrentTimezone(),
            'next_offset' => count($blocks) > $offset + $limit ? $offset + $limit : null,
        ];
    }

    public function getBlock(array $args): array
    {
        $user = $this->caller();
        $task = $this->task($args);
        if (! $this->projectPermissionModel->isUserAllowed($task['project_id'], $user)) {
            throw new AccessDeniedException();
        }

        return [
            'task_id'  => $args['task_id'],
            'block'    => self::times($this->timeBlockModel->get($args['task_id'])),
            'timezone' => $this->timezoneModel->getCurrentTimezone(),
        ];
    }

    public function setBlock(array $args): array
    {
        $this->assertEditable($args);
        $block = TimeBlockModel::parseTimes($args['date'], $args['start_time'], $args['end_time']);
        if ($block === null) {
            throw new InvalidArgumentException('date must be a real day as YYYY-MM-DD, with start_time and end_time as 24-hour HH:MM and the end later that day.');
        }

        $previous = $this->timeBlockModel->get($args['task_id']);
        if (! $this->timeBlockModel->set($args['task_id'], $block['start'], $block['end'])) {
            throw new RuntimeException('The time block was not saved.');
        }

        return $this->changed($args['task_id'], $previous);
    }

    /** Named unset because the previous block comes back, so nothing is lost. */
    public function unsetBlock(array $args): array
    {
        $this->assertEditable($args);
        $previous = $this->timeBlockModel->get($args['task_id']);
        if (! $this->timeBlockModel->clear($args['task_id'])) {
            throw new RuntimeException('The time block was not unset.');
        }

        return $this->changed($args['task_id'], $previous);
    }

    private function changed(int $taskId, ?array $previous): array
    {
        return [
            'task_id'  => $taskId,
            'block'    => self::times($this->timeBlockModel->get($taskId)),
            'previous' => self::times($previous),
            'timezone' => $this->timezoneModel->getCurrentTimezone(),
        ];
    }

    /** The same rule as the task page's save and clear buttons. */
    private function assertEditable(array $args): void
    {
        $this->caller();
        if (! $this->helper->user->hasProjectAccess('TaskModificationController', 'edit', $this->task($args)['project_id'])) {
            throw new AccessDeniedException();
        }
    }

    /** A missing task and a forbidden one get the same answer. */
    private function task(array $args): array
    {
        return $this->taskFinderModel->getById($args['task_id']) ?: throw new AccessDeniedException();
    }

    /** The caller's id. McpServer signs in after Kanboard has set the timezone, so it is set again here. */
    private function caller(): int
    {
        $user = (int) $this->userSession->getId();
        if ($user < 1) {
            throw new AccessDeniedException();
        }
        $this->timezoneModel->setCurrentTimezone();

        return $user;
    }

    /** @return array{0: int, 1: int} midnight on the first day, and midnight after the last one */
    private static function range(string $from, string $to): array
    {
        if (! TimeBlockModel::isDate($from) || ! TimeBlockModel::isDate($to) || $from > $to) {
            throw new InvalidArgumentException('from and to must be real days as YYYY-MM-DD, with from first.');
        }
        if ((new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days > self::MAX_DAYS) {
            throw new InvalidArgumentException('to can be at most ' . self::MAX_DAYS . ' days after from.');
        }

        return [(int) strtotime($from), (int) strtotime($to . ' +1 day')];
    }

    private static function times(?array $block): ?array
    {
        return $block === null ? null : ['start' => date('c', $block['start']), 'end' => date('c', $block['end'])];
    }
}
