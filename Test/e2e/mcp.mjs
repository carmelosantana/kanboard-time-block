// The time block tools against the task page, the board and the calendar. Started by mcp.sh.
import {readFileSync} from 'node:fs';
import assert from 'node:assert/strict';

const seed = JSON.parse(readFileSync(process.argv[2], 'utf8'));
const origin = 'http://127.0.0.1:' + Number(process.env.MCP_TEST_PORT);
const task_id = seed.task;

async function rpc(as, method, params = {}) {
    const res = await fetch(origin + '/mcp', {
        method: 'POST', redirect: 'error', signal: AbortSignal.timeout(60000),
        headers: {'Content-Type': 'application/json', Authorization: 'Bearer ' + seed.tokens[as]},
        body: JSON.stringify({jsonrpc: '2.0', id: 1, method, params})
    });
    assert.equal(res.status, 200, method + ' HTTP ' + res.status);
    return res.json();
}
async function call(as, name, args) {
    const {result, error} = await rpc(as, 'tools/call', {name: 'timeblock_' + name, arguments: args});
    if (error) return {error: error.message};
    return result.isError ? {error: result.content[0].text} : JSON.parse(result.content[0].text);
}

// A signed-in web session, without a browser.
async function signIn(name) {
    const jar = {};
    const go = async (url, options = {}) => {
        const res = await fetch(new URL(url, origin), {redirect: 'manual', ...options,
            headers: {...options.headers, Cookie: Object.entries(jar).map(pair => pair.join('=')).join('; ')}});
        for (const cookie of res.headers.getSetCookie()) {
            const [, key, value] = cookie.match(/^([^=]+)=([^;]*)/);
            jar[key] = value;
        }
        return res;
    };
    const login = await (await go('/?controller=AuthController&action=login')).text();
    const csrf_token = login.match(/name="csrf_token" value="([^"]+)"/)[1];
    const res = await go('/?controller=AuthController&action=check', {
        method: 'POST', body: new URLSearchParams({csrf_token, username: name, password: seed.users[name].password})
    });
    assert.equal(res.status, 302, name + ' did not sign in');
    return go;
}

const tools = async as => Object.fromEntries((await rpc(as, 'tools/list')).result.tools.filter(t => t.name.startsWith('timeblock_')).map(t => [t.name, t]));
assert.deepEqual(Object.keys(await tools('reader')), ['timeblock_plan']);
const all = await tools('member');
assert.deepEqual(Object.keys(all).sort(), ['timeblock_plan', 'timeblock_set']);
const bytes = Object.values(all).map(tool => JSON.stringify(tool.inputSchema).length);
assert.ok(Math.max(...bytes) < 5000);
const first = {task_id, date: '2026-07-14', start_time: '14:00', end_time: '16:00'};
assert.deepEqual(await call('reader', 'set', {action: 'set', ...first}), {error: 'unknown tool'});
console.log('PASS read-only token sees only timeblock_plan and cannot set; schemas', bytes.join(' and '), 'bytes');

const web = await signIn('member');
async function pages() {
    const text = async query => {
        const res = await web('/?' + new URLSearchParams({project_id: seed.project, ...query}));
        assert.equal(res.status, 200);
        return res.text();
    };
    const task = await text({controller: 'TaskViewController', action: 'show', task_id});
    const board = await text({controller: 'BoardViewController', action: 'show'});
    return {
        task: task.match(/<p class="tb-current">[^<]*?([A-Z][a-z]{2} [^<]*)<\/p>/)?.[1].trim() ?? null,
        fields: ['date', 'start_time', 'end_time'].map(name => task.match(new RegExp(`name="${name}" required\\s+value="([^"]*)"`))[1]),
        board: /\b14:00\b/.test(board),
    };
}
const none = {task_id, block: null, timezone: 'America/New_York'};
assert.deepEqual(await call('reader', 'plan', {action: 'get', task_id}), none);
assert.deepEqual((await pages()).fields, ['', '', '']);
const set = await call('member', 'set', {action: 'set', ...first});
assert.deepEqual(set, {task_id, block: {start: '2026-07-14T14:00:00-04:00', end: '2026-07-14T16:00:00-04:00'}, previous: null, timezone: 'America/New_York'});
const shown = await pages();
assert.deepEqual(shown.fields, ['2026-07-14', '14:00', '16:00']);
assert.match(shown.task, /14:00.16:00/);
assert.ok(shown.board, 'no 14:00 badge on the board');
console.log('PASS set: the task page shows', shown.task, 'and the board has its badge');

const day = {action: 'list', from: '2026-07-14', to: '2026-07-14'};
const listed = await call('reader', 'plan', day);
assert.deepEqual(listed, {blocks: [{task_id, title: 'Write & send the report', project_id: seed.project, assignee_id: 0, ...set.block}], timezone: 'America/New_York', next_offset: null});
assert.deepEqual((await call('reader', 'plan', {...day, from: '2026-07-15', to: '2026-07-16'})).blocks, []);
const events = await (await web('/?' + new URLSearchParams({controller: 'CalendarController', action: 'events', plugin: 'CalendarPlugin', start: '2026-07-14', end: '2026-07-15'}))).json();
const event = events.find(({id}) => id === 'timeblock-' + task_id);
assert.deepEqual([event.title, event.start, event.end], [listed.blocks[0].title, set.block.start, set.block.end]);
console.log('PASS list and the calendar show the same block');

const unset = await call('member', 'set', {action: 'unset', task_id});
assert.deepEqual([unset.block, unset.previous], [null, set.block]);
assert.equal((await pages()).task, null);
const [date, start] = unset.previous.start.split('T');
await call('member', 'set', {action: 'set', task_id, date, start_time: start.slice(0, 5), end_time: unset.previous.end.slice(11, 16)});
assert.deepEqual(await pages(), shown);
console.log('PASS unset, then set from previous: the pages match the first time');

assert.deepEqual((await call('viewer', 'plan', {action: 'get', task_id})).block, set.block);
for (const args of [{action: 'set', ...first}, {action: 'unset', task_id}]) {
    assert.deepEqual(await call('viewer', 'set', args), {error: 'Access denied'});
    assert.deepEqual(await call('stranger', 'set', args), {error: 'Access denied'});
}
assert.deepEqual(await call('stranger', 'plan', {action: 'get', task_id}), {error: 'Access denied'});
assert.deepEqual(await call('stranger', 'plan', {...day, project_id: seed.project}), {error: 'Access denied'});
assert.deepEqual((await call('stranger', 'plan', day)).blocks, []);
assert.deepEqual(await call('member', 'plan', {action: 'get', task_id: 99999}), {error: 'Access denied'});
for (const args of [{date: '2026-02-31'}, {start_time: '25:00'}, {start_time: '2pm'}, {end_time: '14:00'}, {start_time: '14:00 +5 days'}]) {
    assert.ok((await call('member', 'set', {action: 'set', ...first, ...args})).error, JSON.stringify(args));
}
assert.deepEqual((await call('member', 'plan', {action: 'get', task_id})).block, set.block);
console.log('PASS viewer reads and cannot set, stranger denied, 5 bad times refused, the block is unchanged');
