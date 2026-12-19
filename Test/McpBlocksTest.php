<?php

require_once 'tests/units/Base.php';

use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Plugin\TimeBlock\Helper\TimeBlockHelper;
use Kanboard\Plugin\TimeBlock\Model\McpBlocks;
use Kanboard\Plugin\TimeBlock\Model\TimeBlockModel;
use KanboardTests\units\Base;

/** The MCP time block tools, called as McpServer calls them. */
class McpBlocksTest extends Base
{
    private int $projectId;
    private int $taskId;
    private array $users = array();

    protected function setUp(): void
    {
        parent::setUp();
        $this->container['timeBlockModel'] = fn ($c) => new TimeBlockModel($c);
        $this->projectId = $this->project('Plan');
        $this->taskId = $this->task('Write the report');
        foreach (array('manager' => 'project-manager', 'member' => 'project-member', 'viewer' => 'project-viewer', 'stranger' => '') as $name => $role) {
            $this->users[$name] = (int) $this->container['userModel']->create(array('username' => $name, 'password' => 'x1234567', 'role' => 'app-user'));
            if ($role !== '') {
                $this->container['projectUserRoleModel']->addUser($this->projectId, $this->users[$name], $role);
            }
        }
        $this->users['admin'] = 1;
        $this->signIn('member');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set('UTC');
        parent::tearDown();
    }

    private function project(string $name): int
    {
        return (int) $this->container['projectModel']->create(array('name' => $name));
    }

    private function task(string $title, array $extra = array()): int
    {
        return (int) $this->container['taskCreationModel']->create($extra + array('project_id' => $this->projectId, 'title' => $title));
    }

    private function signIn(string $name, string $timezone = 'UTC'): void
    {
        $this->container['userModel']->update(array('id' => $this->users[$name], 'timezone' => $timezone));
        $this->container['userSession']->initialize($this->container['userModel']->getById($this->users[$name]));
        // Core caches project access for the request, which has one user.
        $this->container['memoryCache']->flush();
    }

    private function call(string $handler, array $args = array()): array
    {
        return (new McpBlocks($this->container))->$handler($args);
    }

    private function set(string $date = '2026-07-14', string $start = '14:00', string $end = '16:00', ?int $taskId = null): array
    {
        return $this->call('setBlock', array('task_id' => $taskId ?? $this->taskId, 'date' => $date, 'start_time' => $start, 'end_time' => $end));
    }

    private function blocks(array $args = array()): array
    {
        return $this->call('listBlocks', $args + array('from' => '2026-07-14', 'to' => '2026-07-14'));
    }

    private function assertDenied(callable $call): void
    {
        try {
            $call();
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
            return;
        }
        $this->fail('The call was allowed');
    }

    private function assertInvalid(callable $call, string $contains): void
    {
        try {
            $call();
        } catch (InvalidArgumentException $error) {
            $this->assertStringContainsString($contains, $error->getMessage());
            return;
        }
        $this->fail('The call was accepted');
    }

    private function metadata(): array
    {
        return $this->container['db']->table('task_has_metadata')->asc('task_id')->asc('name')->findAll();
    }

    // ── set and unset ────────────────────────────────────────────────────────

    /** Catches: dropping or weakening the check on either write. */
    public function testOnlyPeopleWhoMayEditTheTaskPlanIt(): void
    {
        $custom = (int) $this->container['userModel']->create(array('username' => 'custom', 'password' => 'x1234567', 'role' => 'app-user'));
        $this->container['projectRoleModel']->create($this->projectId, 'planner');
        $this->container['projectUserRoleModel']->addUser($this->projectId, $custom, 'planner');
        $this->users['custom'] = $custom;

        foreach (array('admin', 'manager', 'member', 'custom') as $name) {
            $this->signIn($name);
            $this->assertNotNull($this->set()['block'], $name);
            $this->assertNull($this->call('unsetBlock', array('task_id' => $this->taskId))['block'], $name);
        }

        $this->set();
        $before = $this->metadata();
        foreach (array('viewer', 'stranger') as $name) {
            $this->signIn($name);
            $this->assertDenied(fn () => $this->set('2026-08-01'));
            $this->assertDenied(fn () => $this->call('unsetBlock', array('task_id' => $this->taskId)));
        }
        $this->signIn('admin');
        $this->assertDenied(fn () => $this->set('2026-08-01', '10:00', '11:00', 99999));
        $this->assertDenied(fn () => $this->call('unsetBlock', array('task_id' => 99999)));
        $_SESSION = array();
        $this->assertDenied(fn () => $this->set('2026-08-01'));
        $this->assertSame($before, $this->metadata());
    }

    /**
     * Catches: ignoring a custom role's "Update only assigned tasks" rule, over MCP or on the task page.
     */
    public function testARoleLimitedToItsOwnTasksPlansOnlyThose(): void
    {
        $this->users['limited'] = (int) $this->container['userModel']->create(array('username' => 'limited', 'password' => 'x1234567', 'role' => 'app-user'));
        $role = (int) $this->container['projectRoleModel']->create($this->projectId, 'own tasks');
        $this->container['projectRoleRestrictionModel']->create($this->projectId, $role, \Kanboard\Model\ProjectRoleRestrictionModel::RULE_TASK_UPDATE_ASSIGNED);
        $this->container['projectUserRoleModel']->addUser($this->projectId, $this->users['limited'], 'own tasks');
        $own = $this->task('Mine', array('owner_id' => $this->users['limited']));
        $this->set();
        $this->signIn('limited');
        $before = $this->metadata();

        $this->assertDenied(fn () => $this->set('2026-08-01'));
        $this->assertDenied(fn () => $this->call('unsetBlock', array('task_id' => $this->taskId)));
        foreach (array('save', 'clear') as $action) {
            $this->assertFalse($this->press($action, $this->taskId), $action);
        }
        $this->assertSame($before, $this->metadata());

        $this->assertNotNull($this->set('2026-08-01', '10:00', '11:00', $own)['block']);
        $this->assertTrue($this->press('clear', $own));
        $this->assertTrue($this->press('save', $own));
        $this->assertNotNull($this->call('getBlock', array('task_id' => $own))['block']);
    }

    /** Press a button of the task page's form. False when the page refuses. */
    private function press(string $action, int $taskId): bool
    {
        $this->container['request'] = new \Kanboard\Core\Http\Request($this->container, array('REQUEST_METHOD' => 'POST'), array('task_id' => (string) $taskId), array(
            'csrf_token' => $this->container['token']->getCSRFToken(), 'date' => '2026-09-01', 'start_time' => '09:00', 'end_time' => '10:00',
        ), array(), array());
        $this->container['response'] = $this->createMock(\Kanboard\Core\Http\Response::class);
        try {
            (new \Kanboard\Plugin\TimeBlock\Controller\TimeBlockController($this->container))->$action();
            return true;
        } catch (\Kanboard\Core\Controller\AccessForbiddenException) {
            return false;
        }
    }

    /** Catches: losing the replaced block, or returning one that does not restore it. */
    public function testPreviousRestoresAReplacedBlock(): void
    {
        $first = $this->set('2026-07-14', '14:00:30', '16:00');
        $this->assertSame(array('task_id' => $this->taskId, 'block' => array('start' => '2026-07-14T14:00:30+00:00', 'end' => '2026-07-14T16:00:00+00:00'), 'previous' => null, 'timezone' => 'UTC'), $first);
        $stored = $this->metadata();

        $second = $this->set('2026-07-15', '09:00', '10:00');
        $this->assertSame($first['block'], $second['previous']);
        $unset = $this->call('unsetBlock', array('task_id' => $this->taskId));
        $this->assertSame(array(null, $second['block']), array($unset['block'], $unset['previous']));
        $this->assertSame(array(), $this->metadata());
        $this->assertNull($this->call('unsetBlock', array('task_id' => $this->taskId))['previous'], 'unsetting twice is harmless');

        [$date, $start] = explode('T', $second['previous']['start']);
        $this->set($date, substr($start, 0, 8), substr($second['previous']['end'], 11, 8));
        $this->assertSame($stored, $this->metadata());
    }

    /** Catches: handing the text to strtotime(), which accepts relative words and rolls 31 February over. */
    public function testOnlyRealDaysAndTimesAreAccepted(): void
    {
        foreach (array(
            array('2026-07-14', '25:00', '26:00'), array('2026-07-14', '14:00 +5 days', '16:00'), array('2026-07-14', '2pm', '4pm'),
            array('2026-02-31', '14:00', '16:00'), array('tomorrow', '14:00', '16:00'), array('2026-7-14', '14:00', '16:00'),
            array('2026-07-14', '16:00', '14:00'), array('2026-07-14', '14:00', '14:00'), array('2026-07-14', '9:00', '10:00'),
            array('2026-07-14', '14:60', '16:00'), array('', '', ''), array("2026-07-14\n", "14:00\n", "16:00\n x"),
        ) as $times) {
            $this->assertInvalid(fn () => $this->set(...$times), 'YYYY-MM-DD');
        }
        $this->assertSame(array(), $this->metadata());
    }

    /** Catches: removing setCurrentTimezone(), which would store 14:00 in the application timezone. */
    public function testTimesAreTheCallersOwn(): void
    {
        $this->signIn('member', 'America/New_York');
        date_default_timezone_set('UTC');
        $reply = $this->set();

        $this->assertSame(array('America/New_York', '2026-07-14T14:00:00-04:00'), array($reply['timezone'], $reply['block']['start']));
        $stored = $this->container['timeBlockModel']->get($this->taskId);
        $this->assertSame(1784052000, $stored['start']);
        $this->assertStringContainsString('14:00', (new TimeBlockHelper($this->container))->formatRange($stored), 'the caller\'s task page shows 14:00');

        date_default_timezone_set('UTC');
        $this->assertSame($reply['block'], $this->call('getBlock', array('task_id' => $this->taskId))['block']);
        date_default_timezone_set('UTC');
        $this->assertSame($reply['block']['start'], $this->blocks()['blocks'][0]['start']);
    }

    // ── get ──────────────────────────────────────────────────────────────────

    /** Catches: an unchecked task id, and a different answer for missing and forbidden tasks. */
    public function testGetFollowsTaskPageAccess(): void
    {
        $this->assertSame(array('task_id' => $this->taskId, 'block' => null, 'timezone' => 'UTC'), $this->call('getBlock', array('task_id' => $this->taskId)));
        $this->set();
        foreach (array('viewer', 'member', 'manager', 'admin') as $name) {
            $this->signIn($name);
            $this->assertSame('2026-07-14T14:00:00+00:00', $this->call('getBlock', array('task_id' => $this->taskId))['block']['start'], $name);
        }
        $this->assertDenied(fn () => $this->call('getBlock', array('task_id' => 99999)));
        $this->signIn('stranger');
        $this->assertDenied(fn () => $this->call('getBlock', array('task_id' => $this->taskId)));
        $_SESSION = array();
        $this->assertDenied(fn () => $this->call('getBlock', array('task_id' => $this->taskId)));
    }

    // ── list ─────────────────────────────────────────────────────────────────

    /** Catches: titles leaking from other or closed projects, and an admin bypass the calendar does not have. */
    public function testListCoversOnlyTheCallersActiveProjects(): void
    {
        $this->set();
        $foreign = $this->project('Foreign');
        $secret = $this->task('Secret', array('project_id' => $foreign));
        $this->container['timeBlockModel']->set($secret, strtotime('2026-07-14 10:00'), strtotime('2026-07-14 11:00'));

        foreach (array('viewer', 'member', 'manager') as $name) {
            $this->signIn($name);
            $this->assertSame(array($this->taskId), array_column($this->blocks()['blocks'], 'task_id'), $name);
            $this->assertDenied(fn () => $this->blocks(array('project_id' => $foreign)));
        }
        $this->assertCount(1, $this->blocks(array('project_id' => $this->projectId))['blocks']);
        $this->assertDenied(fn () => $this->blocks(array('project_id' => 99999)));
        foreach (array('admin', 'stranger') as $name) {
            $this->signIn($name);
            $this->assertSame(array(), $this->blocks()['blocks'], $name);
            $this->assertDenied(fn () => $this->blocks(array('project_id' => $this->projectId)));
        }

        $this->signIn('member');
        $this->container['projectModel']->disable($this->projectId);
        $this->assertSame(array(), $this->blocks()['blocks']);
        $this->assertDenied(fn () => $this->blocks(array('project_id' => $this->projectId)));
        $_SESSION = array();
        $this->assertDenied(fn () => $this->blocks());
    }

    /** Catches: a filter that is ignored, unsorted rows, and a field going missing. */
    public function testListFiltersAndSorts(): void
    {
        $late = $this->task('Late', array('owner_id' => $this->users['member']));
        $closed = $this->task('Closed');
        $this->set('2026-07-14', '15:00', '16:00', $late);
        $this->set('2026-07-14', '09:00', '10:00', $closed);
        $this->set('2026-07-14', '12:00', '13:00');
        $this->container['taskStatusModel']->close($closed);

        $ids = fn (array $args = array()): array => array_column($this->blocks($args)['blocks'], 'task_id');
        $this->assertSame(array($closed, $this->taskId, $late), $ids());
        $this->assertSame(array($this->taskId, $late), $ids(array('open_only' => true)));
        $this->assertSame(array($closed, $this->taskId, $late), $ids(array('open_only' => false)));
        $mine = $this->blocks(array('assignee_id' => $this->users['member']));
        $this->assertSame(array('blocks' => array(array(
            'task_id' => $late, 'title' => 'Late', 'project_id' => $this->projectId, 'assignee_id' => $this->users['member'],
            'start' => '2026-07-14T15:00:00+00:00', 'end' => '2026-07-14T16:00:00+00:00',
        )), 'timezone' => 'UTC', 'next_offset' => null), $mine);
    }

    /** Catches: an off-by-one at either end of the range. */
    public function testBothDaysAreIncludedAndTheNextMidnightIsNot(): void
    {
        $first = $this->task('First');
        $next = $this->task('Next');
        $before = $this->task('Before');
        $this->set('2026-07-14', '00:00', '01:00', $first);
        $this->set('2026-07-16', '23:59', '23:59:30');
        $this->set('2026-07-17', '00:00', '01:00', $next);
        $this->set('2026-07-13', '23:59', '23:59:30', $before);

        $this->assertSame(array($first, $this->taskId), array_column($this->blocks(array('to' => '2026-07-16'))['blocks'], 'task_id'));
    }

    public function testBadRangesAndBoundsAreRefused(): void
    {
        $this->assertSame(array(), $this->blocks(array('from' => '2026-01-01', 'to' => '2027-01-02'))['blocks'], '366 days');
        $this->assertInvalid(fn () => $this->blocks(array('from' => '2026-01-01', 'to' => '2027-01-03')), '366 days');
        foreach (array(array('2026-07-15', '2026-07-14'), array('2026-02-31', '2026-03-02'), array('', ''), array('today', 'tomorrow')) as [$from, $to]) {
            $this->assertInvalid(fn () => $this->blocks(array('from' => $from, 'to' => $to)), 'YYYY-MM-DD');
        }
        $this->assertInvalid(fn () => $this->blocks(array('limit' => 0)), 'limit');
        $this->assertInvalid(fn () => $this->blocks(array('limit' => 201)), 'limit');
        $this->assertInvalid(fn () => $this->blocks(array('offset' => -1)), 'offset');
    }

    /** Catches: an unbounded list, and pages that overlap or lose the start order. */
    public function testBlocksPageInStartOrder(): void
    {
        $this->container['db']->startTransaction();
        for ($i = 0; $i < 201; $i++) {
            $this->container['timeBlockModel']->set($this->task('T' . $i), strtotime('2026-07-14 12:00') - $i * 60, strtotime('2026-07-14 13:00'));
        }
        $this->container['db']->closeTransaction();

        $default = $this->blocks();
        $this->assertSame(array(50, 50), array(count($default['blocks']), $default['next_offset']));
        $first = $this->blocks(array('limit' => 200));
        $last = $this->blocks(array('limit' => 200, 'offset' => 200));
        $this->assertSame(array(200, 200, 1, null), array(count($first['blocks']), $first['next_offset'], count($last['blocks']), $last['next_offset']));
        $starts = array_column(array_merge($first['blocks'], $last['blocks']), 'start');
        $sorted = $starts;
        sort($sorted);
        $this->assertSame($sorted, $starts);
        $this->assertCount(201, array_unique($starts));
    }

    /** Catches: any write behind the tool that read-only tokens may call. */
    public function testReadsWriteNothing(): void
    {
        if (DB_DRIVER !== 'sqlite') {
            $this->markTestSkipped('Counts writes with SQLite\'s total_changes().');
        }
        $this->set();
        $writes = fn (): int => (int) $this->container['db']->getConnection()->query('SELECT total_changes()')->fetchColumn();
        $before = $writes();
        $this->blocks();
        $this->call('getBlock', array('task_id' => $this->taskId));
        $this->assertSame($before, $writes());
    }

    /** Catches: a calendar that changed when its query was shared with the tool. */
    public function testTheCalendarShowsTheSameBlocks(): void
    {
        $this->set();
        $model = $this->container['timeBlockModel'];
        $event = $model->blocksForCalendar($this->users['member'], array(), strtotime('2026-07-14'), strtotime('2026-07-15'))[0];
        $block = $this->blocks()['blocks'][0];

        $this->assertSame(array('timeblock-' . $block['task_id'], $block['title'], $block['start'], $block['end']), array($event['id'], $event['title'], $event['start'], $event['end']));
        $this->assertSame(array('id', 'title', 'start', 'end', 'allDay', 'color', 'url', 'extendedProps'), array_keys($event));
        $this->assertSame(array('project' => (string) $this->projectId, 'badges' => array()), $event['extendedProps']);
        $this->assertSame($this->container['colorModel']->getBorderColor('yellow'), $event['color']);
    }
}
