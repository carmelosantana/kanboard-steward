// Run by mcp.sh against its own throwaway container; reads the seed's JSON on stdin.
import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {readFileSync} from 'node:fs';

const name = process.env.E2E_NAME;
const origin = 'http://127.0.0.1:' + Number(process.env.E2E_PORT);
const seed = JSON.parse(readFileSync(0, 'utf8'));
const {project, other} = seed;
const sh = script => execFileSync('docker', ['exec', '-u', 'nginx', name, 'sh', '-c', script], {encoding: 'utf8'}).trim();
const php = code => execFileSync('docker', ['exec', '-i', '-u', 'nginx', '-w', '/var/www/app', name, 'php'],
    {input: "<?php require 'app/common.php';" + code, encoding: 'utf8'}).trim();
const pass = text => console.log('PASS ' + text);
const pause = ms => new Promise(done => setTimeout(done, ms));
const KEY = 're_Zq9Xw7Kv5Jt3Hb8Nd2Lm';

const everything = [];
async function rpc(method, params, token, path) {
    for (;;) {
        const r = await fetch(origin + path, {method: 'POST',
            headers: {Authorization: 'Bearer ' + token, 'Content-Type': 'application/json'},
            body: JSON.stringify({jsonrpc: '2.0', id: 1, method, params})});
        const text = await r.text();
        if (r.status === 429) {
            await pause(1000 * Number(r.headers.get('retry-after') || 1));
            continue;
        }
        everything.push(text);
        return {status: r.status, text, body: r.status === 200 ? JSON.parse(text) : null};
    }
}
async function call(tool, action, args = {}, token = seed.admin, path = '/mcp/admin') {
    const r = await rpc('tools/call', {name: tool, arguments: {action, ...args}}, token, path);
    const result = r.body?.result;
    const ok = r.status === 200 && Boolean(result) && !result.isError;
    const text = result?.content?.[0]?.text ?? r.body?.error?.message ?? r.text;
    return {ok, status: r.status, text, value: ok ? JSON.parse(text) : null};
}
async function value(...args) {
    const r = await call(...args);
    assert.ok(r.ok, `${args.slice(0, 2).join(' ')}: ${r.status} ${r.text}`);
    return r.value;
}
async function refused(pattern, ...args) {
    const r = await call(...args);
    assert.ok(!r.ok, `${args.slice(0, 2).join(' ')} was not refused: ${r.text}`);
    assert.match(r.text, pattern);
}
const ours = async (token, path) => {
    const r = await rpc('tools/list', {}, token, path);
    return r.status === 200 ? r.body.result.tools.filter(t => t.name.startsWith('steward_')) : r.status;
};
const names = async (...args) => (await ours(...args)).map(t => t.name).sort();
/** A browser: cookies kept, redirects not followed. */
function browser() {
    const jar = new Map();
    return async (url, form) => {
        const r = await fetch(new URL(url.replaceAll('&amp;', '&'), origin), {redirect: 'manual', method: form ? 'POST' : 'GET',
            headers: {Cookie: [...jar].map(c => c.join('=')).join('; ')}, body: form ? new URLSearchParams(form) : undefined});
        for (const c of r.headers.getSetCookie()) jar.set(...c.split(';')[0].split(/=(.*)/s).slice(0, 2));
        return {status: r.status, html: await r.text()};
    };
}
const csrf = html => html.match(/name="csrf_token" value="([^"]+)"/)[1];
const LOGIN = '/?controller=AuthController&action=login';

// 1. Which tools each token sees, before and after project pages are switched on.
const site = ['steward_site', 'steward_status'];
const pages = ['steward_page_edit', 'steward_page_read'];
assert.deepEqual(await names(seed.admin, '/mcp/admin'), site);
assert.deepEqual(await names(seed.lead, '/mcp'), []);
await refused(/Branding is off/, 'steward_site', 'set_site_name', {site_name: 'Acme'});
for (const feature of ['project_pages', 'branding', 'banner', 'test_email']) {
    assert.deepEqual(await value('steward_site', 'set_feature', {feature, enabled: true}), {feature, enabled: true});
}
const tools = await ours(seed.admin, '/mcp/admin');
assert.deepEqual(tools.map(t => t.name).sort(), [...pages, ...site].sort());
for (const tool of tools) {
    const bytes = JSON.stringify(tool.inputSchema).length;
    assert.ok(bytes < 5000, `${tool.name} input schema is ${bytes} bytes`);
    assert.match(tool.title ?? tool.annotations?.title ?? '', /^Steward /);
    console.log(`     ${tool.name}: input schema ${bytes} bytes, description ${tool.description.length} characters`);
}
assert.deepEqual(await names(seed.adminRead, '/mcp/admin'), ['steward_page_read', 'steward_status']);
assert.deepEqual(await names(seed.admin, '/mcp'), pages);
assert.deepEqual(await names(seed.lead, '/mcp'), pages);
assert.deepEqual(await names(seed.leadRead, '/mcp'), ['steward_page_read']);
assert.equal(await ours(seed.boss, '/mcp/admin'), 403);
pass('tools/list: page tools appear with the feature, site tools only on /mcp/admin, reads only for a read token, 403 for an app manager');

// 2. Denied calls and read tokens.
for (const token of [seed.boss, seed.lead, seed.member]) {
    assert.equal((await call('steward_status', 'settings', {}, token)).status, 403);
    assert.equal((await call('steward_site', 'set_site_name', {site_name: 'Owned'}, token)).status, 403);
    await refused(/unknown tool|not found/i, 'steward_site', 'set_site_name', {site_name: 'Owned'}, token, '/mcp');
}
assert.equal((await call('steward_site', 'set_site_name', {site_name: 'Owned'}, seed.adminRead)).ok, false);
assert.equal((await call('steward_page_edit', 'update', {project_id: project, tagline: 'Owned'}, seed.leadRead, '/mcp')).ok, false);
for (const [token, id] of [[seed.member, project], [seed.boss, project], [seed.lead, other], [seed.lead, 99999], [seed.admin, 99999]]) {
    await refused(/Access denied/, 'steward_page_read', 'get', {project_id: id}, token, '/mcp');
    await refused(/Access denied/, 'steward_page_edit', 'update', {project_id: id, tagline: 'Owned'}, token, '/mcp');
}
assert.equal((await value('steward_status', 'settings', {}, seed.adminRead)).site_name, '');
for (const feature of ['login_links', 'switching', 'public_pages', 'explore']) {
    assert.equal((await call('steward_site', 'set_feature', {feature, enabled: true})).ok, false);
}
pass('an app manager, a project manager, a member, another project and an unknown one are refused, a read token cannot write, four features stay with a person');

// 3. The site name and a banner, as people see them.
assert.deepEqual(await value('steward_site', 'set_site_name', {site_name: 'Acme E2E'}), {site_name: 'Acme E2E'});
const banner = await value('steward_site', 'set_banner', {message: 'Down at **ten**', level: 'warning', end: '2099-01-01T00:00:00Z'});
assert.deepEqual([banner.showing_now, banner.dismissible, banner.show_on_login, banner.show_on_public], [true, true, false, false]);
await refused(/Only a person/, 'steward_site', 'set_banner', {show_on_login: true});
await refused(/ISO 8601/, 'steward_site', 'set_banner', {start: 'tomorrow'});
const admin = browser();
const login = await admin(LOGIN);
assert.ok(login.html.includes('Acme E2E') && !login.html.includes('Down at'), 'the login page shows the name and not the banner');
await admin('/?controller=AuthController&action=check', {csrf_token: csrf(login.html), username: 'e2e-admin', password: seed.password});
const dashboard = await admin('/?controller=DashboardController&action=show');
assert.equal(dashboard.status, 200);
assert.ok(dashboard.html.includes('Down at <strong>ten</strong>'));
php("$container['configModel']->save(['steward_banner_login' => '1']);");
assert.ok((await browser()(LOGIN)).html.includes('Down at'));
await refused(/Only a person/, 'steward_site', 'set_banner', {message: 'By an agent'});
assert.equal((await value('steward_site', 'set_banner', {message: 'Members only', show_on_login: false})).message, 'Members only');
assert.ok(!(await browser()(LOGIN)).html.includes('Members only'));
pass('the site name and banner show in a browser; a banner set to show on the login page is left to a person');

// 4. A manager edits a page; once a person publishes it, or it would return, the edit is refused.
const page = await value('steward_page_edit', 'update', {project_id: project, tagline: 'By the agent', links: ['Docs | https://docs.example.test/a|b'], panels: ['board', 'header']}, seed.lead, '/mcp');
assert.deepEqual([page.tagline, page.links, page.panels, page.can_edit], ['By the agent', ['Docs | https://docs.example.test/a|b'], ['board', 'header'], true]);
const settingsPage = await admin(page.settings_url);
assert.ok(settingsPage.status === 200 && settingsPage.html.includes('By the agent'));
await refused(/Choose panels/, 'steward_page_edit', 'update', {project_id: project, panels: ['secrets']}, seed.lead, '/mcp');
const token = php(`$container['projectModel']->enablePublicAccess(${project});
    $container['configModel']->save(['steward_public_pages' => '1', 'steward_explore' => '1']);
    $errors = (new Kanboard\\Plugin\\Steward\\Model\\ProjectPageSettings($container))->save(${project}, ['public' => true, 'listed' => true]);
    echo $errors === [] ? $container['projectModel']->getById(${project})['token'] : json_encode($errors);`);
assert.match(token, /^[0-9a-f]{40,}$/);
const live = await value('steward_page_read', 'get', {project_id: project}, seed.leadRead, '/mcp');
assert.deepEqual([live.is_public, live.is_listed, live.can_edit], [true, true, false]);
const stranger = await browser()(live.directory_url);
assert.ok(stranger.status === 200 && stranger.html.includes('By the agent'));
await refused(/person/, 'steward_page_edit', 'update', {project_id: project, tagline: 'Published by an agent'}, seed.lead, '/mcp');
assert.ok(!(await browser()(live.directory_url)).html.includes('Published by an agent'));
php(`$container['projectModel']->disablePublicAccess(${project});`);
assert.equal((await value('steward_page_read', 'get', {project_id: project}, seed.lead, '/mcp')).returns_with_public_access, true);
await refused(/person/, 'steward_page_edit', 'update', {project_id: project, tagline: 'Published later'}, seed.lead, '/mcp');
pass('a manager edits a page; a public page, and one that would return, are refused and unchanged');

// 5. The test email through Resend 1.2, then through SMTP to a closed port, over MCP and from the settings page.
const requests = () => sh('cat /tmp/mock.log 2>/dev/null || true').split('\n').filter(Boolean).map(line => JSON.parse(line));
const ready = (transport, status = 200) => php(`file_put_contents('/tmp/mock.status', '${status}');
    $container['configModel']->save(['mail_transport' => '${transport}', 'resend_api_key' => '${KEY}', 'resend_from_address' => 'kanboard@example.test']);
    $container['userMetadataModel']->save(${seed.ids.admin}, ['steward_test_email_at' => '0']);`);
const fromWeb = async () => {
    const html = (await admin('/?controller=StewardSettingsController&action=show&plugin=Steward')).html;
    const form = html.slice(html.indexOf('id="steward-test-email-form"'));
    return JSON.parse((await admin('/?controller=StewardTestEmailController&action=sendJson&plugin=Steward', {csrf_token: csrf(form)})).html);
};
ready('resend', 200);
const sent = await value('steward_site', 'test_email');
assert.deepEqual([sent.ok, sent.message], [true, 'Accepted by resend. Check your inbox']);
assert.match(JSON.stringify(requests().at(-1).to), /e2e-admin@example\.test/);
const again = await value('steward_site', 'test_email');
assert.equal(again.ok, false);
assert.match(again.message, /^Wait \d+ s/);
assert.equal(requests().length, 1);
for (const status of [403, 500]) {
    ready('resend', status);
    const failed = await value('steward_site', 'test_email');
    assert.equal(failed.ok, false, JSON.stringify(failed));
    assert.match(failed.message, /^The test email failed \(ref [0-9a-f]{8}\)$/);
    ready('resend', status);
    const web = await fromWeb();
    assert.equal(web.ok, false, JSON.stringify(web));
    assert.match(web.message, /^The test email failed/);
    console.log(`     Resend answers ${status}: MCP ${JSON.stringify(failed)}, web ${JSON.stringify(web)}`);
}
assert.equal(requests().length, 5);
php("$container['configModel']->save(['resend_api_key' => '']);");
php(`$container['userMetadataModel']->save(${seed.ids.admin}, ['steward_test_email_at' => '0']);`);
assert.equal((await value('steward_site', 'test_email')).ok, false);
assert.equal(requests().length, 5);
ready('smtp');
const unknown = await value('steward_site', 'test_email');
assert.deepEqual([unknown.ok, unknown.message], [null, 'Handed to smtp, which does not report failures. Check your inbox']);
console.log('     SMTP to a closed port: ' + JSON.stringify(unknown));
pass('test_email: Resend accepted, 403, 500 and no key reported truthfully over MCP and on the settings page, SMTP reported as unknown, one send per 30 s');

// 6. The audit log tells what happened, with a typed password left out.
const typo = browser();
const typed = 'hunter2-typed-in-the-wrong-box';
await typo('/?controller=AuthController&action=check', {csrf_token: csrf((await typo(LOGIN)).html), username: typed, password: 'x'});
const failed = await value('steward_status', 'audit', {event: 'login.failure'}, seed.adminRead);
assert.equal(failed.rows[0].subject.username, '[not a known user]');
const emails = await value('steward_status', 'audit', {event: 'email.test', limit: 2}, seed.adminRead);
assert.deepEqual([emails.rows.length, emails.next_offset, emails.rows[0].actor.username], [2, 2, 'e2e-admin']);
assert.equal((await value('steward_status', 'audit', {start_date: '2099-01-01'})).total, 0);
await refused(/start_date/, 'steward_status', 'audit', {start_date: '2026-02-30'});
assert.equal((await call('steward_status', 'audit', {limit: 101})).ok, false);
const audit = `echo $container['db']->table('steward_audit')->count(), ' ', $container['db']->table('settings')->eq('option', 'steward_audit_last_prune')->findOneColumn('value');`;
const before = php(audit);
await value('steward_status', 'settings', {}, seed.adminRead);
await value('steward_status', 'audit', {}, seed.adminRead);
await value('steward_page_read', 'get', {project_id: project}, seed.leadRead, '/mcp');
assert.equal(php(audit), before);
pass('audit: filters, paging and limits work, a typed password stays out, reads add no rows');

// 7. Nothing any tool said carries a secret.
for (const secret of [token, KEY, KEY.slice(0, 10), typed, seed.password, 'login-link', '/var/www', '127.0.0.1:3999']) {
    assert.ok(!everything.some(text => text.includes(secret)), 'an answer carries ' + secret.slice(0, 12));
}
pass(`${everything.length} answers carry no project token, mail key, typed password, sign-in link or path`);
