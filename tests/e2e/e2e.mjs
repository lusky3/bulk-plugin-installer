// Drives the real browser flow (upload -> preview -> process) over HTTP
// against a running WordPress with this plugin active.
// Usage: BPI_E2E_UPLOADS=<host dir mounted as wp-content/uploads> node tests/e2e/e2e.mjs <base-url>
// The uploads directory is mounted from the host so the suite can damage a
// queued ZIP between upload and process, as a real disk fault or race would.
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { buildFixtures } from './fixtures.mjs';

const base = process.argv[2];
if (!base) {
  console.error('usage: node e2e.mjs <base-url>');
  process.exit(2);
}
const zips = buildFixtures(fs.mkdtempSync(path.join(os.tmpdir(), 'bpi-e2e-')));
const uploads = process.env.BPI_E2E_UPLOADS;
if (!uploads) {
  console.error('BPI_E2E_UPLOADS is required');
  process.exit(2);
}
const jar = {};
const failures = [];

async function req(u, o = {}) {
  let url = new URL(u, base).href;
  for (let i = 0; i < 8; i++) {
    const cookie = Object.entries(jar).map(([k, v]) => `${k}=${v}`).join('; ');
    const r = await fetch(url, { ...o, redirect: 'manual', headers: { ...(o.headers || {}), cookie } });
    for (const c of r.headers.getSetCookie()) {
      const [p] = c.split(';');
      const j = p.indexOf('=');
      jar[p.slice(0, j)] = p.slice(j + 1);
    }
    if ([301, 302].includes(r.status)) {
      url = new URL(r.headers.get('location'), url).href;
      o = {};
      continue;
    }
    return { status: r.status, text: await r.text() };
  }
  throw new Error('too many redirects');
}

const parse = (t) => { try { return JSON.parse(t); } catch { return { raw: t.slice(0, 400) }; } };
function check(label, cond, detail = '') {
  console.log(`${cond ? 'PASS' : 'FAIL'}  ${label}${cond ? '' : '  -> ' + detail}`);
  if (!cond) failures.push(label);
}

await req('/wp-admin/plugins.php');
let page = await req('/wp-admin/plugins.php?page=bpi-bulk-upload');
if (!page.text.includes('bpiAdmin')) page = await req('/wp-admin/plugin-install.php?page=bpi-bulk-upload');
const m = page.text.match(/var bpiAdmin = (\{.*?\});/s);
if (!m) {
  console.error('bpiAdmin not found; is the plugin active?', page.status, page.text.slice(0, 500));
  process.exit(1);
}
const A = JSON.parse(m[1]);
const ajax = '/wp-admin/admin-ajax.php';

async function upload(zip) {
  const f = new FormData();
  f.append('action', 'bpi_upload');
  f.append('_wpnonce', A.uploadNonce);
  f.append('plugin_zip', new Blob([fs.readFileSync(zips[zip])]), zip);
  return req(ajax, { method: 'POST', body: f });
}

// Mirrors what the admin JS sends: every field of the preview item.
const tmpDir = path.join(uploads, 'bpi-tmp');
// tmpDir comes from the test-controlled BPI_E2E_UPLOADS mount, never from request data.
const queuedZips = (slug) => fs.readdirSync(tmpDir) // nosemgrep
  .filter((f) => f.startsWith(`${slug}-`) && f.endsWith('.zip'));
function truncateQueued(slug) {
  const files = queuedZips(slug);
  if (!files.length) throw new Error(`no queued ZIP for ${slug} in ${tmpDir}`);
  for (const f of files) fs.truncateSync(path.join(tmpDir, f), 40); // nosemgrep
}

async function flow(zip, { activate = true, corrupt = false } = {}) {
  const slug = zip.replace(/-\d+\.\d+\.\d+\.zip$/, '');
  const up = await upload(zip);
  const pv = await req(ajax, { method: 'POST', body: new URLSearchParams({ action: 'bpi_preview', _wpnonce: A.previewNonce }) });
  const pj = parse(pv.text);
  const item = (pj.data?.plugins || []).filter((x) => x.slug === slug).pop();
  if (!item) return { up, pj, item: null, result: null };
  if (corrupt) truncateQueued(slug);
  const b = new URLSearchParams({ action: 'bpi_process', _wpnonce: A.processNonce, dry_run: '0' });
  for (const k of ['slug', 'plugin_name', 'plugin_version', 'action', 'installed_version', 'file_path', 'plugin_file']) {
    b.set(`selected_plugins[0][${k}]`, item[k] ?? '');
  }
  b.set('selected_plugins[0][activate]', activate ? 'true' : 'false');
  const pr = await req(ajax, { method: 'POST', body: b });
  const qj = parse(pr.text);
  return { up, pj, item, status: pr.status, result: qj.data?.results?.[0] ?? null, raw: qj };
}

async function pluginRow(slug) {
  const r = await req('/wp-admin/plugins.php');
  const row = r.text.match(new RegExp(`<tr class=['"]([^'"]*)['"][^>]*data-plugin="${slug}/[^"]*".*?</tr>`, 's'));
  if (!row) return null;
  return { active: /\bactive\b/.test(row[1]), version: (row[0].match(/Version ([\d.]+)/) || [])[1] };
}
const show = (r) => JSON.stringify(r.result ?? r.raw ?? r.pj).slice(0, 400);

// 1. New install + activate (the original #24 failure: "File path missing").
let r = await flow('e2e-simple-1.0.0.zip');
check('preview item carries file_path', !!r.item?.file_path, JSON.stringify(r.item));
check('new install succeeds', r.result?.status === 'success' && r.result?.action === 'install', show(r));
check('new install is activated', r.result?.activated === true, show(r));
let row = await pluginRow('e2e-simple');
check('e2e-simple is installed, active, v1.0.0', row?.active === true && row?.version === '1.0.0', JSON.stringify(row));

// 2. Main file name differs from the slug.
r = await flow('e2e-diff-1.0.0.zip');
check('differently named main file installs', r.result?.status === 'success', show(r));
check('differently named main file activates without error', r.result?.activated === true && !/could not be activated/.test((r.result?.messages || []).join(' ')), show(r));
row = await pluginRow('e2e-diff');
check('e2e-diff is installed and active', row?.active === true && row?.version === '1.0.0', JSON.stringify(row));

// 3. Update an active plugin from an uploaded ZIP.
r = await flow('e2e-simple-2.0.0.zip');
check('update succeeds', r.result?.status === 'success' && r.result?.action === 'update', show(r));
row = await pluginRow('e2e-simple');
check('updated plugin is v2.0.0 (uploaded ZIP, not wordpress.org)', row?.version === '2.0.0', JSON.stringify(row));
check('updated plugin is still active', row?.active === true, JSON.stringify(row));

// 4. Corrupt ZIP on a new install is reported as failed and leaves nothing behind.
r = await flow('e2e-corrupt-1.0.0.zip', { corrupt: true });
check('corrupt ZIP is reported as failed', r.result?.status === 'failed', show(r));
check('corrupt ZIP leaves no plugin behind', (await pluginRow('e2e-corrupt')) === null);
const leftover = await req('/wp-content/plugins/e2e-corrupt/e2e-corrupt.php');
check('corrupt ZIP leaves no folder behind', leftover.status === 404, `status ${leftover.status}`);

// 5. Corrupt ZIP on update fails and the installed plugin is untouched.
r = await flow('e2e-simple-3.0.0.zip', { corrupt: true });
check('corrupt update is reported as failed', r.result?.status === 'failed', show(r));
row = await pluginRow('e2e-simple');
check('failed update keeps v2.0.0 and stays active', row?.version === '2.0.0' && row?.active === true, JSON.stringify(row));

// 6. Pre-existing non-plugin folder: failed, and left intact.
r = await flow('e2e-existing-1.0.0.zip');
check('pre-existing folder is reported as failed', r.result?.status === 'failed', show(r));
const keep = await req('/wp-content/plugins/e2e-existing/keep.txt');
check('pre-existing folder content is left intact', keep.status === 200 && keep.text.includes('must survive'), `status ${keep.status}`);

// 7. Unticked Activate box: jQuery posts the text "false"; the plugin must stay inactive.
r = await flow('e2e-unticked-1.0.0.zip', { activate: false });
check('unticked install succeeds', r.result?.status === 'success', show(r));
check('unticked install is not reported as activated', r.result?.activated !== true, show(r));
row = await pluginRow('e2e-unticked');
check('unticked plugin is installed and inactive', row?.active === false && row?.version === '1.0.0', JSON.stringify(row));

// 8. Flat ZIP (no top-level folder): installs into <slug>/, activates, updates in place.
r = await flow('e2e-flat-1.0.0.zip');
check('flat ZIP installs', r.result?.status === 'success' && r.result?.action === 'install', show(r));
check('flat ZIP activates', r.result?.activated === true, show(r));
row = await pluginRow('e2e-flat');
check('flat ZIP lands in e2e-flat/, active, v1.0.0', row?.active === true && row?.version === '1.0.0', JSON.stringify(row));
r = await flow('e2e-flat-2.0.0.zip');
check('flat ZIP re-upload is an in-place update', r.result?.status === 'success' && r.result?.action === 'update', show(r));
row = await pluginRow('e2e-flat');
check('flat ZIP updated to v2.0.0 and still active', row?.active === true && row?.version === '2.0.0', JSON.stringify(row));
const rows = (await req('/wp-admin/plugins.php')).text.match(/data-plugin="e2e-flat[^/"]*\//g) || [];
check('flat ZIP did not create a second copy', new Set(rows).size === 1, JSON.stringify(rows));

// 9. A folder whose only plugin file is nested (sub/inner.php) is not an installed plugin.
r = await flow('e2e-nest-1.0.0.zip');
check('nested-only folder previews as install', r.item?.action === 'install', JSON.stringify(r.item));
check('nested-only folder is reported as failed, not updated', r.result?.status === 'failed' && r.result?.action === 'install', show(r));
check('nested-only folder keeps keep.txt', (await req('/wp-content/plugins/e2e-nest/keep.txt')).text.includes('must survive'));
check('nested-only folder keeps sub/inner.php', (await req('/wp-content/plugins/e2e-nest/sub/inner.php')).status !== 404);

// 10. Update of a folder with two plugins must not activate the inactive one.
const fileRow = async (file) => {
  const t = (await req('/wp-admin/plugins.php')).text;
  const m2 = t.match(new RegExp(`<tr class=['"]([^'"]*)['"][^>]*data-plugin="${file.replace('/', '\\/')}"`, 's'));
  return m2 ? /\bactive\b/.test(m2[1]) : null;
};
r = await flow('e2e-two-2.0.0.zip');
check('two-plugin folder update succeeds', r.result?.status === 'success' && r.result?.action === 'update', show(r));
check('two-plugin folder preview picks the active plugin file', r.item?.plugin_file === 'e2e-two/demo.php', JSON.stringify(r.item));
check('two-plugin folder: demo.php stays active', (await fileRow('e2e-two/demo.php')) === true);
check('two-plugin folder: secondary.php stays inactive', (await fileRow('e2e-two/secondary.php')) === false);

// 11. Batch rollback after an update restores the previous version.
await flow('e2e-rb-1.0.0.zip');
r = await flow('e2e-rb-2.0.0.zip');
check('rollback fixture updated to v2.0.0', r.result?.status === 'success' && (await pluginRow('e2e-rb'))?.version === '2.0.0', show(r));
check('backup path is not exposed to the client', !('backup_path' in (r.result || {})), show(r));
const rb = await req(ajax, { method: 'POST', body: new URLSearchParams({ action: 'bpi_batch_rollback', _wpnonce: A.rollbackNonce, batch_id: r.raw?.data?.batch_id ?? '' }) });
check('batch rollback succeeds', parse(rb.text).success === true, rb.text.slice(0, 300));
check('batch rollback restores v1.0.0', (await pluginRow('e2e-rb'))?.version === '1.0.0', JSON.stringify(await pluginRow('e2e-rb')));

// 12. Update that renames the main file of an active plugin: activation is left to the user (see 12c).
await flow('e2e-ren-1.0.0.zip');
r = await flow('e2e-ren-2.0.0.zip');
check('renamed-main update succeeds', r.result?.status === 'success' && r.result?.action === 'update', show(r));
check('renamed-main update does not activate in the same request and says so', (await fileRow('e2e-ren/main.php')) !== true && r.result?.activated !== true && /Activate it from the Plugins screen/.test((r.result?.messages || []).join(' ')), show(r));

// 12b. Batch rollback of a new install deactivates it before removing it (no stale active_plugins entry).
const activeList = async () => parse((await req(ajax, { method: 'POST', body: new URLSearchParams({ action: 'bpi_e2e_active' }) })).text).active || [];
r = await flow('e2e-nr-1.0.0.zip');
check('rollback-of-install fixture is installed and active', r.result?.status === 'success' && (await activeList()).includes('e2e-nr/e2e-nr.php'), show(r));
const rbi = await req(ajax, { method: 'POST', body: new URLSearchParams({ action: 'bpi_batch_rollback', _wpnonce: A.rollbackNonce, batch_id: r.raw?.data?.batch_id ?? '' }) });
check('batch rollback of a new install succeeds', parse(rbi.text).success === true, rbi.text.slice(0, 300));
// Read active_plugins before loading plugins.php: core prunes missing files from it there.
check('rolled-back install leaves no stale active_plugins entry', !(await activeList()).some((f) => f.startsWith('e2e-nr/')), JSON.stringify(await activeList()));
check('rolled-back install is gone', (await pluginRow('e2e-nr')) === null, JSON.stringify(await pluginRow('e2e-nr')));

// 12c. Renamed main file where old and new files declare the same function: the request must not die.
await flow('e2e-redecl-1.0.0.zip');
r = await flow('e2e-redecl-2.0.0.zip');
check('renamed-main update with a shared function name completes', r.status === 200 && r.result?.status === 'success', `${r.status} ${show(r)}`);
check('renamed-main update tells the user to activate by hand', /Activate it from the Plugins screen/.test((r.result?.messages || []).join(' ')), show(r));

// 13. Backups of successful updates are deleted once the batch expires.
const backups = async () => parse((await req(ajax, { method: 'POST', body: new URLSearchParams({ action: 'bpi_e2e_backups' }) })).text).backups || [];
await flow('e2e-exp-1.0.0.zip');
await flow('e2e-exp-2.0.0.zip');
check('update backup is kept for rollback', (await backups()).some((b) => b.startsWith('e2e-exp_')), JSON.stringify(await backups()));
await req(ajax, { method: 'POST', body: new URLSearchParams({ action: 'bpi_e2e_expire' }) });
check('expired batch backups are removed by the cleanup cron', !(await backups()).some((b) => b.startsWith('e2e-exp_')), JSON.stringify(await backups()));

// 14. Queue and ZIP lifecycle: successes are cleaned up, failures and dry runs are kept.
const previewSlugs = async () => (parse((await req(ajax, { method: 'POST', body: new URLSearchParams({ action: 'bpi_preview', _wpnonce: A.previewNonce }) })).text).data?.plugins || []).map((x) => x.slug);
const processBody = (item, extra = {}) => {
  const b = new URLSearchParams({ action: 'bpi_process', _wpnonce: A.processNonce, dry_run: '0', ...extra });
  for (const k of ['slug', 'plugin_name', 'plugin_version', 'action', 'installed_version', 'file_path', 'plugin_file']) b.set(`selected_plugins[0][${k}]`, item[k] ?? '');
  b.set('selected_plugins[0][activate]', 'false');
  return b;
};
const previewItem = async (slug) => (parse((await req(ajax, { method: 'POST', body: new URLSearchParams({ action: 'bpi_preview', _wpnonce: A.previewNonce }) })).text).data?.plugins || []).filter((x) => x.slug === slug).pop();

// 14a. Dry run keeps the queue entry and the ZIP.
await upload('e2e-life-1.0.0.zip');
check('queued ZIP has an unguessable name', queuedZips('e2e-life').length === 1 && /^e2e-life-[0-9a-f]{32}\.zip$/.test(queuedZips('e2e-life')[0] || ''), JSON.stringify(queuedZips('e2e-life')));
const tmpListing = fs.readdirSync(tmpDir); // nosemgrep
check('bpi-tmp has an index.php guard', tmpListing.includes('index.php') && tmpListing.includes('.htaccess'), JSON.stringify(tmpListing));
let item = await previewItem('e2e-life');
const dry = parse((await req(ajax, { method: 'POST', body: processBody(item, { dry_run: '1' }) })).text);
check('dry run succeeds', dry.data?.results?.[0]?.is_dry_run === true, JSON.stringify(dry).slice(0, 300));
check('dry run keeps the ZIP', queuedZips('e2e-life').length === 1);
check('dry run keeps the queue entry', (await previewSlugs()).includes('e2e-life'));

// 14b. Real install removes the queue entry and the ZIP.
const real = parse((await req(ajax, { method: 'POST', body: processBody(item) })).text);
check('lifecycle install succeeds', real.data?.results?.[0]?.status === 'success', JSON.stringify(real).slice(0, 300));
check('installed plugin ZIP is deleted from bpi-tmp', queuedZips('e2e-life').length === 0, JSON.stringify(queuedZips('e2e-life')));
check('installed plugin is gone from the next preview', !(await previewSlugs()).includes('e2e-life'), JSON.stringify(await previewSlugs()));

// 14c. A failed install keeps its queue entry and ZIP so it can be retried.
await upload('e2e-life-fail-1.0.0.zip');
item = await previewItem('e2e-life-fail');
truncateQueued('e2e-life-fail');
const bad = parse((await req(ajax, { method: 'POST', body: processBody(item) })).text);
check('failing install is reported as failed', bad.data?.results?.[0]?.status === 'failed', JSON.stringify(bad).slice(0, 300));
check('failed plugin keeps its ZIP', queuedZips('e2e-life-fail').length === 1);
check('failed plugin stays in the queue', (await previewSlugs()).includes('e2e-life-fail'));

// 14d. Re-uploading the same plugin replaces the entry and deletes the old ZIP.
await upload('e2e-life-fail-1.0.0.zip');
check('re-upload leaves exactly one ZIP for the slug', queuedZips('e2e-life-fail').length === 1, JSON.stringify(queuedZips('e2e-life-fail')));

// 14e. Removing an entry from the queue deletes its ZIP.
const rm = await req(ajax, { method: 'POST', body: new URLSearchParams({ action: 'bpi_queue_remove', _wpnonce: A.queueRemoveNonce, slug: 'e2e-life-fail' }) });
check('queue remove succeeds', parse(rm.text).success === true, rm.text.slice(0, 200));
check('queue remove deletes the ZIP', queuedZips('e2e-life-fail').length === 0, JSON.stringify(queuedZips('e2e-life-fail')));

if (failures.length) {
  console.error(`\n${failures.length} check(s) failed:\n - ${failures.join('\n - ')}`);
  process.exit(1);
}
console.log('\nAll E2E checks passed.');
