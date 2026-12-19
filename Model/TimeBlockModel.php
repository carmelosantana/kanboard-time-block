<?php

namespace Kanboard\Plugin\TimeBlock\Model;

use Kanboard\Core\Base;
use Kanboard\Model\TaskModel;

/**
 * TimeBlock model.
 *
 * Stores one planned start+end datetime per task as task metadata — distinct
 * from date_due (deadline) and date_started (actual start). Timestamps are
 * unix seconds, persisted as strings via core TaskMetadataModel.
 *
 * @package Kanboard\Plugin\TimeBlock\Model
 */
class TimeBlockModel extends Base
{
    const KEY_START = 'timeblock_start';
    const KEY_END   = 'timeblock_end';

    /**
     * Compose a date + start time + end time into two unix timestamps.
     *
     * Returns null unless the date is a real YYYY-MM-DD, both times are 24-hour HH:MM
     * (browsers may add seconds) and the end is strictly after the start.
     */
    public static function parseTimes(string $date, string $start, string $end): ?array
    {
        $date  = trim($date);
        $start = trim($start);
        $end   = trim($end);

        if (! self::isDate($date)) {
            return null;
        }
        foreach (array($start, $end) as $time) {
            if (preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/D', $time) !== 1) {
                return null;
            }
        }

        $startTs = strtotime($date . ' ' . $start);
        $endTs   = strtotime($date . ' ' . $end);

        return $endTs > $startTs ? array('start' => $startTs, 'end' => $endTs) : null;
    }

    /** True for a real calendar date written YYYY-MM-DD. */
    public static function isDate(string $date): bool
    {
        $parsed = \DateTime::createFromFormat('!Y-m-d', $date);

        return $parsed !== false && $parsed->format('Y-m-d') === $date;
    }

    /** Whether the signed-in person may edit this task: core's rule, with a custom role's "only assigned tasks" limit. */
    public function canEdit(array $task): bool
    {
        return $this->helper->user->hasProjectAccess('TaskModificationController', 'edit', $task['project_id'])
            && $this->helper->projectRole->canUpdateTask($task);
    }

    /**
     * Return the task's block as ['start'=>int, 'end'=>int], or null if unset.
     */
    public function get(int $taskId): ?array
    {
        $start = $this->taskMetadataModel->get($taskId, self::KEY_START, '');
        $end   = $this->taskMetadataModel->get($taskId, self::KEY_END, '');

        if ($start === '' || $end === '') {
            return null;
        }

        return array('start' => (int) $start, 'end' => (int) $end);
    }

    /**
     * Every complete block in a project, keyed by task id, in one query.
     *
     * Feeds the board badge so a board of N tasks costs one metadata read, not 2N
     * (Kanboard #7284). Tasks with only one of the two keys are left out, as get() does.
     *
     * @return array<int, array{start:int, end:int}>
     */
    public function getForProject(int $projectId): array
    {
        $rows = $this->db->table('task_has_metadata')
            ->columns('task_has_metadata.task_id', 'task_has_metadata.name', 'task_has_metadata.value')
            ->join(TaskModel::TABLE, 'id', 'task_id', 'task_has_metadata')
            ->eq(TaskModel::TABLE . '.project_id', $projectId)
            ->in('task_has_metadata.name', array(self::KEY_START, self::KEY_END))
            ->findAll();

        $parts = array();
        foreach ($rows as $row) {
            if ($row['value'] !== '') {
                $parts[(int) $row['task_id']][$row['name']] = (int) $row['value'];
            }
        }

        $blocks = array();
        foreach ($parts as $taskId => $part) {
            if (isset($part[self::KEY_START], $part[self::KEY_END])) {
                $blocks[$taskId] = array('start' => $part[self::KEY_START], 'end' => $part[self::KEY_END]);
            }
        }

        return $blocks;
    }

    /**
     * Persist a block. Rejects (returns false) when end is not strictly after start.
     */
    public function set(int $taskId, int $start, int $end): bool
    {
        if ($end <= $start) {
            return false;
        }

        return $this->taskMetadataModel->save($taskId, array(
            self::KEY_START => (string) $start,
            self::KEY_END   => (string) $end,
        ));
    }

    /**
     * Remove both keys. Returns true when no block remains (idempotent).
     */
    public function clear(int $taskId): bool
    {
        if ($this->taskMetadataModel->exists($taskId, self::KEY_START)) {
            $this->taskMetadataModel->remove($taskId, self::KEY_START);
        }
        if ($this->taskMetadataModel->exists($taskId, self::KEY_END)) {
            $this->taskMetadataModel->remove($taskId, self::KEY_END);
        }

        return $this->get($taskId) === null;
    }

    /**
     * calendarEventSources provider body (spec §1).
     *
     * Returns FullCalendar event objects for the blocks blocksInRange() finds.
     * Access control is THIS source's job — CalendarPlugin does not re-check.
     *
     * @param array $filters see blocksInRange()
     */
    public function blocksForCalendar(int $userId, array $filters, int $rangeStart, int $rangeEnd): array
    {
        $events = array();
        foreach ($this->blocksInRange($userId, $filters, $rangeStart, $rangeEnd) as $block) {
            $events[] = array(
                'id'     => 'timeblock-' . $block['task_id'],
                'title'  => $block['title'],
                'start'  => date('c', $block['start']),
                'end'    => date('c', $block['end']),
                'allDay' => false,
                'color'  => $this->colorModel->getBorderColor($block['color_id']),
                'url'    => $this->helper->url->to('TaskViewController', 'show', array(
                    'task_id'    => $block['task_id'],
                    'project_id' => $block['project_id'],
                )),
                'extendedProps' => array(
                    'project' => (string) $block['project_id'],
                    'badges'  => array(),
                ),
            );
        }

        return $events;
    }

    /**
     * The complete blocks on every task the user may access whose timeblock_start
     * falls in [$rangeStart, $rangeEnd), honoring the $filters.
     *
     * @param array $filters ['project_ids'=>int[], 'assignee_id'=>int, 'category_id'=>int, 'column_id'=>int, 'hide_completed'=>bool]
     * @return list<array{task_id:int, title:string, project_id:int, owner_id:int, color_id:string, start:int, end:int}>
     */
    public function blocksInRange(int $userId, array $filters, int $rangeStart, int $rangeEnd): array
    {
        $projectIds = $this->accessibleProjectIds($userId);

        if (! empty($filters['project_ids'])) {
            $requested  = array_map('intval', (array) $filters['project_ids']);
            $projectIds = array_values(array_intersect($projectIds, $requested));
        }

        if (empty($projectIds)) {
            return array();
        }

        // Start-metadata rows in range, joined to their task for title/color/project.
        // Unix timestamps are 10 digits through year 2286, so a same-length string
        // compare on the stored value is order-preserving; range endpoints are cast
        // to string to match the stored representation.
        //
        // NOTE: this matches on the block's START timestamp falling in
        // [$rangeStart, $rangeEnd) — it is NOT full-overlap matching (a block
        // starting before $rangeStart and ending inside/after the range is
        // deliberately excluded). This is per spec §2; do not "fix" toward
        // overlap semantics without updating the spec first.
        $rows = $this->db->table('task_has_metadata')
            ->columns(
                'task_has_metadata.task_id',
                'task_has_metadata.value AS start_ts',
                TaskModel::TABLE . '.title',
                TaskModel::TABLE . '.project_id',
                TaskModel::TABLE . '.color_id',
                TaskModel::TABLE . '.owner_id',
                TaskModel::TABLE . '.category_id',
                TaskModel::TABLE . '.column_id',
                TaskModel::TABLE . '.is_active'
            )
            ->join(TaskModel::TABLE, 'id', 'task_id', 'task_has_metadata')
            ->eq('task_has_metadata.name', self::KEY_START)
            ->in(TaskModel::TABLE . '.project_id', $projectIds)
            ->gte('task_has_metadata.value', (string) $rangeStart)
            ->lt('task_has_metadata.value', (string) $rangeEnd)
            ->findAll();

        if (empty($rows)) {
            return array();
        }

        // Batch-fetch the matching end values.
        $taskIds = array();
        foreach ($rows as $r) {
            $taskIds[] = (int) $r['task_id'];
        }
        $ends = array();
        foreach ($this->db->table('task_has_metadata')
                     ->columns('task_id', 'value')
                     ->eq('name', self::KEY_END)
                     ->in('task_id', $taskIds)
                     ->findAll() as $er) {
            $ends[(int) $er['task_id']] = (int) $er['value'];
        }

        $blocks = array();
        foreach ($rows as $r) {
            $taskId = (int) $r['task_id'];

            if (! isset($ends[$taskId])) {
                continue; // start without end ⇒ not a complete block
            }

            if (! empty($filters['assignee_id']) && (int) $r['owner_id'] !== (int) $filters['assignee_id']) {
                continue;
            }
            if (! empty($filters['category_id']) && (int) $r['category_id'] !== (int) $filters['category_id']) {
                continue;
            }
            if (! empty($filters['column_id']) && (int) $r['column_id'] !== (int) $filters['column_id']) {
                continue;
            }
            if (! empty($filters['hide_completed']) && (int) $r['is_active'] !== TaskModel::STATUS_OPEN) {
                continue;
            }

            $blocks[] = array(
                'task_id'    => $taskId,
                'title'      => $r['title'],
                'project_id' => (int) $r['project_id'],
                'owner_id'   => (int) $r['owner_id'],
                'color_id'   => $r['color_id'],
                'start'      => (int) $r['start_ts'],
                'end'        => $ends[$taskId],
            );
        }

        return $blocks;
    }

    /**
     * Project ids the user may access.
     *
     * Filters to the user's role-based active project memberships (no
     * app-admin see-all bypass) via core ProjectPermissionModel::getActiveProjectIds().
     * This intentionally differs from CalendarPlugin's own accessibleProjectIds,
     * which does include the app-admin see-all bypass.
     */
    public function accessibleProjectIds(int $userId): array
    {
        return array_map('intval', $this->projectPermissionModel->getActiveProjectIds($userId));
    }
}
