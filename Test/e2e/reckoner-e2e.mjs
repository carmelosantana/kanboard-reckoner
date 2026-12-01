// Reckoner browser E2E on the throwaway stack in docker-compose.e2e.yml (made-up data only).
//   PLAYWRIGHT=~/.claude/render-harness/node_modules/playwright \
//   node Test/e2e/reckoner-e2e.mjs <variant> <shots-dir> [--seed]
// <variant> labels the run (none | harbor25 | harbor26 | shadcn | battlelobby) and must match the stack's theme mount.
// --seed creates the users, project and task on a fresh stack (it refuses a stack that already has users: exit 3);
// later variants reuse that seed through state.json in <shots-dir>.
// Exit 0 = every flow passed with no page errors and no console errors from Reckoner's assets.
import { createRequire } from 'node:module';
import { spawnSync } from 'node:child_process';
import { mkdirSync, readFileSync, writeFileSync, existsSync } from 'node:fs';
import { join } from 'node:path';

const { chromium } = createRequire(import.meta.url)(process.env.PLAYWRIGHT || 'playwright');
const KB = process.env.KB_URL || 'http://localhost:8097';
const CONTAINER = 'kb-e2e-reckoner';
const [variant = 'none', shots = '/tmp/reckoner-e2e', ...flags] = process.argv.slice(2);
const PASSWORD = 'e2e-pass-1234';
mkdirSync(shots, { recursive: true });
const statePath = join(shots, 'state.json');
const failures = [];
const consoleErrors = [];

function check(ok, label) {
  console.log(`${ok ? 'ok  ' : 'FAIL'} [${variant}] ${label}`);
  if (!ok) failures.push(label);
}

let rpcId = 0;
async function rpc(method, params = {}) {
  const res = await fetch(`${KB}/jsonrpc.php`, {
    method: 'POST',
    headers: { Authorization: 'Basic ' + Buffer.from('admin:admin').toString('base64') },
    body: JSON.stringify({ jsonrpc: '2.0', method, id: ++rpcId, params }),
  });
  const json = await res.json();
  if (json.error) throw new Error(`${method}: ${JSON.stringify(json.error)}`);
  return json.result;
}

function sql(query, params = []) {
  const php = `$in = json_decode(stream_get_contents(STDIN), true);
$p = new PDO('sqlite:/var/www/app/data/db.sqlite'); $p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$s = $p->prepare($in['sql']); $s->execute($in['params']); echo json_encode($s->columnCount() ? $s->fetchAll(PDO::FETCH_ASSOC) : []);`;
  const r = spawnSync('docker', ['exec', '-i', CONTAINER, 'php', '-r', php], { input: JSON.stringify({ sql: query, params }), encoding: 'utf8' });
  if (r.status !== 0) throw new Error(`sql failed: ${r.stderr || r.stdout}`);
  return JSON.parse(r.stdout || '[]');
}

async function seed() {
  const users = await rpc('getAllUsers');
  if (users.length !== 1) {
    console.error(`stack is not fresh (${users.length} users); recreate it with down -v`);
    process.exit(3);
  }
  const member = await rpc('createUser', { username: 'dana', password: PASSWORD, name: 'Dana Ruiz' });
  const viewer = await rpc('createUser', { username: 'vic', password: PASSWORD, name: 'Vic Viewer' });
  const project = await rpc('createProject', { name: 'Website relaunch' });
  await rpc('addProjectUser', { project_id: project, user_id: member, role: 'project-member' });
  await rpc('addProjectUser', { project_id: project, user_id: viewer, role: 'project-viewer' });
  const task = await rpc('createTask', { project_id: project, title: 'Migrate pricing page', owner_id: member });
  const state = { project, task, member, viewer };
  writeFileSync(statePath, JSON.stringify(state, null, 2));
  return state;
}

const state = flags.includes('--seed') ? await seed() : JSON.parse(readFileSync(statePath, 'utf8'));
const url = (controller, action, params = {}) =>
  `${KB}/?` + new URLSearchParams({ controller, action, plugin: 'Reckoner', ...params }).toString();
const taskUrl = (params = {}) =>
  `${KB}/?` + new URLSearchParams({ controller: 'TaskViewController', action: 'show', task_id: state.task, project_id: state.project, ...params });

const browser = await chromium.launch();

async function session(username, options = {}) {
  const context = await browser.newContext({ viewport: { width: 1280, height: 800 }, ...options });
  const page = await context.newPage();
  page.on('pageerror', (e) => consoleErrors.push(`pageerror ${username}: ${e.message}`));
  page.on('console', (m) => {
    if (m.type() === 'error' && /Reckoner|reckoner/.test(m.location()?.url || m.text())) consoleErrors.push(`console ${username}: ${m.text()}`);
  });
  await page.goto(`${KB}/login`);
  await page.fill('input[name=username]', username);
  await page.fill('input[name=password]', username === 'admin' ? 'admin' : PASSWORD);
  await Promise.all([page.waitForLoadState(), page.click('form button[type=submit]')]);
  return { context, page };
}

async function shot(page, name) {
  const png = join(shots, `${variant}-${name}.png`);
  await page.screenshot({ path: png, fullPage: false });
  const webp = png.replace(/\.png$/, '.webp');
  spawnSync('convert', [png, '-strip', '-quality', '80', webp]);
  spawnSync('rm', ['-f', png]);
}

// 1. Page A: live result and tape that survives a reload.
const { context: memberCtx, page } = await session('dana');
await page.goto(url('ReckonerController', 'index'));
await page.fill('#reckoner-expression', '1:45 + 2h30m');
await page.waitForFunction(() => document.querySelector('[data-reckoner-result]')?.textContent.trim() === '4.25 h', null, { timeout: 5000 })
  .then(() => check(true, 'page A live result 4.25 h'), () => check(false, 'page A live result 4.25 h'));
await page.click('form[data-reckoner-calculate] button[type=submit]');
await page.reload();
check((await page.textContent('[data-reckoner-tape]')).includes('1:45 + 2h30m'), 'tape survives reload');

// 2. Task sheet: create, edit with JS (#n), result persisted.
const title = `Estimate ${variant}`;
await page.goto(url('SheetController', 'create', { task_id: state.task, project_id: state.project }));
await page.fill('#reckoner-create-name', title);
await Promise.all([page.waitForLoadState(), page.click('form[action*="SheetController"] button[type=submit]')]);
const sheetId = Number(sql('SELECT id FROM reckoner_sheets WHERE title = ? ORDER BY id DESC LIMIT 1', [title])[0]?.id);
check(sheetId > 0, 'sheet created on the task');
await page.goto(taskUrl({ reckoner_sheet: sheetId }));
const emptyOnOpen = (await page.locator('[data-reckoner-line-table] tbody input').count()) === 0;
check(!emptyOnOpen, 'a new sheet opens with a line ready to type in (finding if FAIL)');
if (emptyOnOpen) await page.click('[data-reckoner-add-line]');
const firstInput = page.locator('[data-reckoner-line-table] tbody input').first();
await firstInput.fill('3h + 4h30m + 1:15');
await firstInput.press('Enter');
await page.keyboard.type('#1 * 1.2');
await page.waitForFunction(() => document.querySelector('[data-reckoner-line-table]')?.textContent.includes('10.5 h'), null, { timeout: 5000 })
  .then(() => check(true, 'sheet #n line evaluates to 10.5 h'), () => check(false, 'sheet #n line evaluates to 10.5 h'));
await page.waitForTimeout(800); // debounced save
await page.goto(taskUrl());
check((await page.textContent('#reckoner-sheets')).includes('10.5 h'), 'last result persisted in the task section');

// 3. Copy as Markdown.
const md = await page.request.get(url('SheetController', 'markdown', { sheet_id: sheetId, task_id: state.task, project_id: state.project }));
const mdText = await md.text();
check(md.status() === 200 && mdText.includes('10.5 h') && mdText.includes('|'), 'markdown export has the table');

// 4. Project Sheets page.
await page.goto(url('ProjectSheetController', 'index', { project_id: state.project, source: String(state.task), item: String(sheetId) }));
check((await page.content()).includes(title), 'project sheets page shows the sheet');
check(sql('SELECT COUNT(*) AS n FROM reckoner_sheets')[0].n >= 1, 'sheets stored');

// 5. Screenshot matrix: desktop/phone × light/dark for the three screens.
for (const theme of ['light', 'dark']) {
  sql('UPDATE users SET theme = ? WHERE username = ?', [theme, 'dana']);
  for (const [vw, vh, label] of [[1280, 800, 'desktop'], [375, 812, 'phone']]) {
    // A fresh login per theme: Kanboard caches the user row (and its theme) in the session.
    const { context: ctx, page: p } = await session('dana', { viewport: { width: vw, height: vh }, colorScheme: theme });
    await p.goto(url('ReckonerController', 'index'));
    await p.fill('#reckoner-expression', 'today + 10wd');
    await p.waitForTimeout(500);
    check(await p.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1), `${label}/${theme} page A has no sideways scroll`);
    await shot(p, `calc-${label}-${theme}`);
    await p.goto(taskUrl({ reckoner_sheet: sheetId }));
    await p.locator('#reckoner-sheet-editor').scrollIntoViewIfNeeded();
    await shot(p, `task-sheet-${label}-${theme}`);
    await p.goto(url('ProjectSheetController', 'index', { project_id: state.project, source: String(state.task), item: String(sheetId) }));
    await shot(p, `project-sheets-${label}-${theme}`);
    await ctx.close();
  }
}
sql('UPDATE users SET theme = ? WHERE username = ?', ['light', 'dana']);

// 6. No-JS form editor.
const noJs = await browser.newContext({ javaScriptEnabled: false, storageState: await memberCtx.storageState() });
const nj = await noJs.newPage();
await nj.goto(taskUrl({ reckoner_sheet: sheetId }));
await nj.fill('#reckoner-sheet-lines', '2 + 2\n#1 * 10');
await Promise.all([nj.waitForLoadState(), nj.click('form[data-reckoner-sheet-form] button[type=submit]')]);
await nj.goto(taskUrl({ reckoner_sheet: sheetId }));
check((await nj.textContent('[data-reckoner-line-table]')).includes('40'), 'no-JS textarea save evaluates #1 * 10 = 40');
await noJs.close();

// 7. Viewer is read-only.
const { context: viewerCtx, page: vp } = await session('vic');
await vp.goto(taskUrl({ reckoner_sheet: sheetId }));
const viewerHtml = await vp.content();
check(viewerHtml.includes(title) && !viewerHtml.includes('reckoner-sheet-lines') && !/New sheet/.test(await vp.textContent('#reckoner-sheets')), 'viewer sees the sheet read-only');
const denied = await vp.request.post(url('SheetController', 'save', { sheet_id: sheetId, task_id: state.task, project_id: state.project }), { data: { lines: ['1'] } });
check(denied.status() >= 400, `viewer save refused (${denied.status()})`);
await viewerCtx.close();

await memberCtx.close();
await browser.close();
for (const e of consoleErrors) console.log(`console: ${e}`);
check(consoleErrors.length === 0, 'no page errors or Reckoner console errors');
console.log(failures.length ? `FAILED ${failures.length}: ${failures.join('; ')}` : `PASS [${variant}]`);
process.exit(failures.length ? 1 : 0);
