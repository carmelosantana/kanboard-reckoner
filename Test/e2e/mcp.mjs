// The Reckoner tools over real MCP, next to a web session on the same sheets. Started by mcp.sh.
import {readFileSync} from 'node:fs';
import assert from 'node:assert/strict';

const seed = JSON.parse(readFileSync(process.argv[2], 'utf8'));
const origin = 'http://127.0.0.1:' + Number(process.env.MCP_TEST_PORT);
const {project, task} = seed;

async function rpc(as, path, method, params = {}) {
    const res = await fetch(origin + path, {
        method: 'POST', redirect: 'error', signal: AbortSignal.timeout(60000),
        headers: {'Content-Type': 'application/json', Authorization: 'Bearer ' + seed.tokens[as]},
        body: JSON.stringify({jsonrpc: '2.0', id: 1, method, params}),
    });
    return res.status === 200 ? res.json() : {error: {message: 'HTTP ' + res.status}};
}
async function raw(as, name, args, path) {
    const {result, error} = await rpc(as, path, 'tools/call', {name, arguments: args});
    if (error) return {error: error.message};
    return result.isError ? {error: result.content[0].text} : JSON.parse(result.content[0].text);
}
async function call(as, name, args, path = '/mcp') {
    const reply = await raw(as, name, args, path);
    assert.equal(reply.error, undefined, `${as} ${name} ${JSON.stringify(args)}: ${reply.error}`);
    return reply;
}
async function refused(as, name, args, pattern, path = '/mcp') {
    assert.match((await raw(as, name, args, path)).error ?? 'not refused', pattern, `${as} ${name} ${JSON.stringify(args)}`);
}
const listed = async (as, path) => ((await rpc(as, path, 'tools/list')).result?.tools ?? []).filter(({name}) => name.startsWith('reckoner_'));

/** A signed-in web session, without a browser. */
async function signIn(username) {
    const jar = {};
    const go = async (query, body) => {
        const res = await fetch(origin + '/?' + new URLSearchParams(query), {
            redirect: 'manual', method: body ? 'POST' : 'GET', body: body && new URLSearchParams(body),
            headers: {Cookie: Object.entries(jar).map(pair => pair.join('=')).join('; ')},
        });
        for (const cookie of res.headers.getSetCookie()) {
            const [, key, value] = cookie.match(/^([^=]+)=([^;]*)/);
            jar[key] = value;
        }
        return {status: res.status, html: await res.text()};
    };
    const csrf = html => html.match(/name="csrf_token" value="([^"]+)"/)[1];
    const login = await go({controller: 'AuthController', action: 'login'});
    const res = await go({controller: 'AuthController', action: 'check'}, {csrf_token: csrf(login.html), username, password: seed.passwords[username]});
    assert.equal(res.status, 302, username + ' did not sign in');
    return {go, csrf};
}

// 1. Who sees what.
const names = async (as, path) => (await listed(as, path)).map(({name}) => name).sort();
assert.deepEqual(await names('memberRead', '/mcp'), ['reckoner_sheets']);
assert.deepEqual(await names('member', '/mcp'), ['reckoner_sheet_edit', 'reckoner_sheets']);
for (const tool of await listed('member', '/mcp')) {
    const bytes = Buffer.byteLength(JSON.stringify(tool.inputSchema));
    assert.ok(bytes < 5000);
    assert.match(tool.annotations.title ?? tool.title, /Reckoner/);
    console.log('  ', tool.name, 'schema', bytes, 'bytes');
}
console.log('PASS tools/list: a read-only token sees reckoner_sheets only');

// 2. Evaluate, create on the task, and compare with the task page.
const lines = ['240 + 15%', '#1 * 2', 'today'];
const read = (as, args) => call(as, 'reckoner_sheets', args);
const evaluated = (await read('memberRead', {action: 'evaluate', lines})).lines;
assert.deepEqual(evaluated.map(line => line.text), ['276', '552', seed.today]);
const made = await call('member', 'reckoner_sheet_edit', {action: 'create', task_id: task, title: 'Costs <b>2026</b>', lines});
assert.deepEqual([made.lines, made.revision, made.task_id, made.project_id, made.can_edit], [evaluated, 1, task, project, true]);
const web = await signIn('member');
const taskPage = async () => (await web.go({controller: 'TaskViewController', action: 'show', task_id: task, reckoner_sheet: made.sheet_id})).html;
const shown = await taskPage();
for (const text of ['Costs &lt;b&gt;2026&lt;/b&gt;', ...evaluated.map(line => line.text)]) assert.ok(shown.includes(text), 'the task page shows ' + text);
assert.equal((await web.go(Object.fromEntries(new URL(made.url).searchParams))).status, 200, 'the returned url opens');
console.log('PASS evaluate, create: the same results in the tool, the new sheet and the task page');

// 3. A person saves in the browser, so the agent's older revision is refused until it reads again.
const sheet_id = made.sheet_id;
const saved = await web.go({controller: 'SheetController', action: 'save', plugin: 'Reckoner', sheet_id}, {csrf_token: web.csrf(shown), revision: 1, lines: '1 + 1'});
assert.equal(saved.status, 302);
const replace = revision => ({action: 'replace_lines', sheet_id, revision, lines: ['2 + 2', '2 +']});
await refused('member', 'reckoner_sheet_edit', replace(1), /changed since/);
const current = await read('memberRead', {action: 'get', sheet_id});
assert.deepEqual([current.revision, current.lines.map(line => line.expression)], [2, ['1 + 1']]);
const replaced = await call('member', 'reckoner_sheet_edit', replace(current.revision));
assert.deepEqual([replaced.revision, replaced.lines[0].text, replaced.lines[1].kind], [3, '4', 'error']);
assert.equal((await call('member', 'reckoner_sheet_edit', {action: 'rename', sheet_id, title: 'Costs'})).title, 'Costs');
assert.ok((await taskPage()).includes('2 + 2'));
console.log('PASS replace_lines: a stale revision is refused, then saved after get; rename works');

// 4. List, on the task and on the project.
await call('member', 'reckoner_sheet_edit', {action: 'create', project_id: project, title: 'Project sheet'});
const list = async args => (await read('viewerRead', {action: 'list', ...args}));
assert.deepEqual((await list({task_id: task})).sheets.map(s => [s.sheet_id, s.title, s.line_count]), [[sheet_id, 'Costs', 2]]);
assert.equal((await list({project_id: project})).sheets.length, 1);
const page = await list({project_id: project, include_task_sheets: true, limit: 1});
assert.equal(page.next_offset, 1);
assert.equal((await list({project_id: project, include_task_sheets: true, limit: 1, offset: 1})).sheets[0].sheet_id, sheet_id);
console.log('PASS list: task sheets, project sheets and pages');

// 5. Denied people, read-only tokens and bad arguments.
assert.equal((await read('viewer', {action: 'get', sheet_id})).can_edit, false);
const writes = [{action: 'rename', sheet_id, title: 'Mine'}, replace(3), {action: 'create', task_id: task, title: 'Mine'}, {action: 'create', project_id: project, title: 'Mine'}];
for (const args of writes) {
    await refused('viewer', 'reckoner_sheet_edit', args, /^Access denied$/);
    await refused('stranger', 'reckoner_sheet_edit', args, /^Access denied$/);
    await refused('memberRead', 'reckoner_sheet_edit', args, /./);
}
for (const args of [{action: 'get', sheet_id}, {action: 'get', sheet_id: 99999}, {action: 'list', task_id: task}, {action: 'list', project_id: project}]) {
    await refused('stranger', 'reckoner_sheets', args, /^Access denied$/);
}
await refused('member', 'reckoner_sheets', {action: 'list', task_id: task, project_id: project}, /either/);
await refused('member', 'reckoner_sheets', {action: 'evaluate', lines: Array(201).fill('1')}, /lines/);
await refused('member', 'reckoner_sheets', {action: 'evaluate', lines: ['1'.repeat(501)]}, /lines/);
assert.deepEqual(await read('memberRead', {action: 'get', sheet_id}), {...replaced, title: 'Costs'});
console.log('PASS a viewer, a stranger and a read-only token changed nothing; bad arguments refused');
