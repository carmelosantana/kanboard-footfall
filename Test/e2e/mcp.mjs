// Live check of Footfall's MCP tools: a throwaway Kanboard container on loopback, McpServer 0.7 or later and this
// checkout mounted read-only, a real browser as the visitor. Made-up data only. Never prints a token.
//
//   PLAYWRIGHT=<path to playwright> KB_IMAGE=<local Kanboard image> MCPSERVER=<McpServer checkout> \
//     KB_ENTRY=<harness>/testing/entrypoint-dev.sh node Test/e2e/mcp.mjs
//
// PORT picks the loopback port (default 18231). SUBNET=10.21x.y.0/24 creates a network of its own for hosts whose
// Docker address pools are used up. REAL_GEO=0 skips the one real DB-IP download.
import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
import {execFileSync} from 'node:child_process';
import {once} from 'node:events';
import {createServer} from 'node:http';
import {resolve} from 'node:path';

const {chromium} = createRequire(import.meta.url)(process.env.PLAYWRIGHT || 'playwright');
const plugin = resolve(import.meta.dirname, '../..');
const {KB_IMAGE, MCPSERVER, KB_ENTRY, SUBNET} = process.env;
assert.ok(KB_IMAGE && MCPSERVER && KB_ENTRY, 'set KB_IMAGE, MCPSERVER and KB_ENTRY');
const port = Number(process.env.PORT || 18231);
const origin = 'http://127.0.0.1:' + port;
const name = 'footfall-mcp-' + process.pid;
const docker = (...args) => execFileSync('docker', args, {encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe']});
const php = code => docker('exec', '-u', 'nginx', name, 'php', '-r', 'require "/var/www/app/app/common.php"; $c=$container; ' + code);
const sql = query => JSON.parse(php(`echo json_encode($c["db"]->getConnection()->query(${JSON.stringify(query).replaceAll('$', '\\$')})->fetchAll(PDO::FETCH_ASSOC));`));

const OURS = ['footfall_stats', 'footfall_sites', 'footfall_site_removal', 'footfall_countries', 'footfall_countries_setup'];
const DENIED = /access denied/i;
let tokens, site, browser, id = 0;

async function rpc(who, path, method, params = {}) {
    const response = await fetch(origin + '/mcp' + path, {
        method: 'POST', redirect: 'error', signal: AbortSignal.timeout(60000),
        headers: {'Content-Type': 'application/json', Accept: 'application/json, text/event-stream', Authorization: 'Bearer ' + tokens[who]},
        body: JSON.stringify({jsonrpc: '2.0', id: ++id, method, params}),
    });
    const text = await response.text();
    assert.equal(response.status, 200, `${who} ${method}: HTTP ${response.status} ${text.slice(0, 300)}`);
    assert.ok(!text.includes('kbmcp_'), 'no reply may carry a token');
    return JSON.parse(text);
}
const call = (who, tool, args, path = '') => rpc(who, path, 'tools/call', {name: tool, arguments: args});
async function ok(who, tool, args, path = '') {
    const reply = await call(who, tool, args, path);
    assert.ok(reply.result && !reply.result.isError, `${who} ${tool} ${args.action}: ${JSON.stringify(reply.error ?? reply.result)}`);
    return JSON.parse(reply.result.content[0].text);
}
async function refused(who, tool, args, pattern, path = '') {
    const reply = await call(who, tool, args, path);
    assert.ok(reply.error || reply.result.isError, `${who} ${tool} ${args.action} was not refused`);
    assert.match(reply.error?.message ?? reply.result.content[0].text, pattern, `${who} ${tool} ${args.action}`);
}
async function tools(who, path = '') {
    return (await rpc(who, path, 'tools/list')).result.tools.filter(tool => OURS.includes(tool.name));
}

try {
    const network = SUBNET ? (docker('network', 'create', '--subnet', SUBNET, name), ['--network', name]) : [];
    docker('run', '--pull=never', '-d', '--rm', '--name', name, ...network, '-p', `127.0.0.1:${port}:80`,
        '-v', name + '-data:/var/www/app/data', '--tmpfs', '/var/www/app/plugins:mode=0777',
        '-v', `${resolve(MCPSERVER)}:/var/www/app/plugins/McpServer:ro`, '-v', `${plugin}:/var/www/app/plugins/Footfall:ro`,
        '-v', `${resolve(KB_ENTRY)}:/tmp/entry.sh:ro`, '--entrypoint', '/bin/bash', KB_IMAGE, '/tmp/entry.sh');
    for (let i = 0; ; i++) {
        const health = await fetch(origin + '/mcp/health').then(r => r.text(), () => '');
        if (health.includes('"status":"ok"')) break;
        assert.ok(i < 90, 'no MCP health response: ' + health.slice(0, 200));
        await new Promise(done => setTimeout(done, 500));
    }

    const seed = JSON.parse(php(`
        $c["configModel"]->save(["application_url" => "${origin}/"]);
        $project = $c["projectModel"]->create(["name" => "Harborlight website"]);
        $foreign = $c["projectModel"]->create(["name" => "Other team"]);
        $store = new Kanboard\\Plugin\\McpServer\\Auth\\TokenStore($c["db"]);
        $tokens = ["admin" => $store->issue(1, "e2e", "write", null)["token"], "adminRead" => $store->issue(1, "read", "read", null)["token"]];
        foreach (["manager" => "project-manager", "viewer" => "project-viewer", "outsider" => null] as $name => $role) {
            $user = $c["userModel"]->create(["username" => $name, "password" => bin2hex(random_bytes(12))]);
            if ($role) { $c["projectUserRoleModel"]->addUser($project, $user, $role); }
            $tokens[$name] = $store->issue($user, "e2e", "write", null)["token"];
            if ($name === "manager") { $tokens["managerRead"] = $store->issue($user, "read", "read", null)["token"]; }
        }
        echo json_encode(compact("project", "foreign", "tokens"));`));
    tokens = Object.fromEntries(Object.entries(seed.tokens).map(([who, token]) => [who, who.replace('Read', '') + ':' + token]));
    const project_id = Number(seed.project);
    console.log('versions', JSON.stringify(sql('SELECT plugin, version FROM plugin_schema_versions')));

    // 1. What each credential sees.
    const names = async (who, path) => (await tools(who, path)).map(tool => tool.name).sort();
    assert.deepEqual(await names('manager'), ['footfall_site_removal', 'footfall_sites', 'footfall_stats']);
    assert.deepEqual(await names('admin', '/admin'), [...OURS].sort());
    assert.deepEqual(await names('managerRead'), ['footfall_stats']);
    assert.deepEqual(await names('adminRead', '/admin'), ['footfall_countries', 'footfall_stats']);
    for (const tool of await tools('admin', '/admin')) {
        const bytes = Buffer.byteLength(JSON.stringify(tool.inputSchema));
        assert.ok(bytes < 5000, `${tool.name} schema is ${bytes} bytes`);
        assert.match(tool.title ?? tool.annotations.title ?? '', /^Footfall /, tool.name + ' title');
        assert.equal(tool.annotations.destructiveHint, tool.name === 'footfall_site_removal', tool.name);
        if (tool.name === 'footfall_site_removal') assert.ok(tool.inputSchema.required.includes('confirm') || tool.inputSchema.properties.confirm);
    }
    console.log('PASS tools/list: 3 on /mcp, 5 on /mcp/admin, 1 and 2 for read-only tokens, titles, schemas under 5000 bytes');

    // 2. A manager goes from nothing to counted visits.
    assert.deepEqual(await ok('manager', 'footfall_stats', {action: 'sites', project_id}), {sites: []});
    await refused('manager', 'footfall_sites', {action: 'create', project_id, name: 'Site', domain: 'not a domain'}, /Enter one domain/);
    await refused('manager', 'footfall_sites', {action: 'create', project_id, name: 'x'.repeat(81), domain: 'localhost'}, /name/i);
    const created = await ok('manager', 'footfall_sites', {action: 'create', project_id, name: 'Marketing', domain: 'https://WWW.localhost/pricing'});
    const site_id = Number(created.site.id);
    assert.equal(created.state, 'waiting');
    assert.deepEqual(created.accepted_hosts, ['localhost', 'www.localhost']);
    assert.ok(created.hint.includes('script-src and connect-src'), created.hint);
    assert.deepEqual(created.dropped_7d, {});
    assert.ok(created.tag.includes(`${origin}/plugins/Footfall/Assets/js/footfall.js`) && created.tag.includes(created.site.public_id), created.tag);

    site = createServer((req, res) => {
        res.setHeader('Content-Type', 'text/html; charset=utf-8');
        res.end(`<!doctype html><title>Harborlight</title>${created.tag}<h1>Harborlight</h1><button data-footfall-event="signup">Sign up</button>`);
    }).listen(0, '127.0.0.1');
    await once(site, 'listening');
    const page = `http://localhost:${site.address().port}`;
    browser = await chromium.launch();
    const visitor = await (await browser.newContext({
        userAgent: 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36',
    })).newPage();
    const hit = action => Promise.all([visitor.waitForResponse(r => r.url().includes('action=collect')), action()]);
    await hit(() => visitor.goto(page + '/pricing'));
    const setup = who => ok(who, 'footfall_stats', {action: 'setup', site_id});
    const receiving = await setup('manager');
    assert.deepEqual([receiving.state, receiving.hits_24h, receiving.hint], ['receiving', 1, '']);
    assert.ok(Math.abs(receiving.last_hit_at - Date.now() / 1000) < 30);
    const summary = await ok('manager', 'footfall_stats', {action: 'summary', site_id, range: '24h'});
    assert.deepEqual([summary.totals.views, summary.totals.visitors, summary.series.length], [1, 1, 24]);
    const top = await ok('manager', 'footfall_stats', {action: 'top', site_id});
    assert.deepEqual(top.rows, [{label: '/pricing', views: 1, visitors: 1}]);
    await hit(() => visitor.click('button'));
    assert.deepEqual((await ok('manager', 'footfall_stats', {action: 'top', site_id, dimension: 'event'})).rows[0].label, 'signup');
    console.log('PASS create > setup waiting > tag in a browser > setup receiving > summary and top');

    // 3. Drops, pause and resume.
    const post = (body, headers = {}) => fetch(`${origin}/?controller=FootfallCollectController&action=collect&plugin=Footfall`, {
        method: 'POST', body: JSON.stringify(body),
        headers: {'Content-Type': 'text/plain', 'User-Agent': 'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0', ...headers},
    });
    await post({s: created.site.public_id, h: 'evil.example', p: '/'});
    await post({s: 'z'.repeat(16), h: 'localhost', p: '/'});
    assert.deepEqual((await setup('manager')).dropped_7d, {domain: 1}, 'the shared row for unknown ids stays hidden');
    const paused = await ok('manager', 'footfall_sites', {action: 'pause', site_id});
    assert.equal(paused.state, 'paused');
    assert.match(paused.hint, /paused/);
    await hit(() => visitor.reload());
    const whilePaused = await setup('manager');
    assert.deepEqual([whilePaused.hits_24h, whilePaused.dropped_7d.site], [2, 1]);
    assert.equal((await ok('manager', 'footfall_sites', {action: 'resume', site_id})).state, 'receiving');
    await hit(() => visitor.reload());
    assert.equal((await setup('manager')).hits_24h, 3);
    const renamed = await ok('manager', 'footfall_sites', {action: 'update', site_id, name: 'Marketing site'});
    assert.deepEqual([renamed.site.name, renamed.site.domain], ['Marketing site', 'localhost']);
    console.log('PASS wrong host counted as a drop, pause stops counting, resume counts again, update keeps the domain');

    // 4. Who may do what.
    assert.equal((await setup('viewer')).site.name, 'Marketing site');
    assert.equal((await setup('managerRead')).site.name, 'Marketing site');
    for (const [tool, args] of [
        ['footfall_sites', {action: 'create', project_id, name: 'New', domain: 'new.example'}],
        ['footfall_sites', {action: 'update', site_id, name: 'Changed'}],
        ['footfall_sites', {action: 'pause', site_id}],
        ['footfall_sites', {action: 'resume', site_id}],
        ['footfall_site_removal', {action: 'remove', site_id, confirm: String(site_id)}],
    ]) {
        await refused('viewer', tool, args, DENIED);
        await refused('outsider', tool, args, DENIED);
        await refused('managerRead', tool, args, /unknown tool|not found|not available|read-only|scope/i);
    }
    for (const args of [{action: 'setup', site_id}, {action: 'summary', site_id}, {action: 'top', site_id}, {action: 'sites', project_id}]) {
        await refused('outsider', 'footfall_stats', args, DENIED);
    }
    await refused('manager', 'footfall_stats', {action: 'sites', project_id: Number(seed.foreign)}, DENIED);
    await refused('manager', 'footfall_stats', {action: 'setup', site_id: 999999}, DENIED);
    await refused('manager', 'footfall_stats', {action: 'top', site_id, dimension: 'visitor'}, /dimension/);
    assert.equal(sql('SELECT name FROM footfall_sites')[0].name, 'Marketing site');
    console.log('PASS viewer reads but cannot write, outsider denied, read-only token has no write tools, foreign ids denied');

    // 5. Countries, for administrators.
    const geo = (action, args = {}) => ok('admin', action === 'status' ? 'footfall_countries' : 'footfall_countries_setup', {action, ...args}, '/admin');
    assert.equal((await geo('status')).status, 'idle');
    assert.equal((await ok('adminRead', 'footfall_countries', {action: 'status'}, '/admin')).active, 'off');
    await refused('admin', 'footfall_countries_setup', {action: 'retry'}, /no failed install/i, '/admin');
    assert.equal((await geo('choose', {source: 'header'})).active, 'header');
    if (process.env.REAL_GEO !== '0') {
        let state = await geo('choose', {source: 'dbip'});
        assert.equal(state.status, 'running');
        let longest = 0, calls = 0;
        while (state.status === 'running') {
            assert.ok(++calls <= 60, 'install did not finish in 60 calls: ' + JSON.stringify(state));
            const started = performance.now();
            state = await geo('continue');
            longest = Math.max(longest, performance.now() - started);
            for (const secret of ['url', 'etag', 'sha256']) assert.ok(!(secret in state), 'the state leaks ' + secret);
        }
        assert.deepEqual([state.status, state.active], ['installed', 'dbip'], state.message);
        assert.equal((await ok('manager', 'footfall_stats', {action: 'top', site_id, dimension: 'country'})).attribution.text, 'IP Geolocation by DB-IP');
        console.log(`PASS real DB-IP install over MCP: ${calls} calls, longest ${Math.round(longest)} ms, credit on country rows`);
    }
    assert.equal((await geo('choose', {source: 'off'})).active, 'off');
    console.log('PASS countries: status, choose, continue, retry refused without a failure');

    // 6. Removal needs the id twice.
    await refused('manager', 'footfall_site_removal', {action: 'remove', site_id}, /confirm/);
    await refused('manager', 'footfall_site_removal', {action: 'remove', site_id, confirm: '999'}, /confirm/);
    assert.equal(sql('SELECT COUNT(*) AS n FROM footfall_sites')[0].n, 1);
    const removed = await ok('manager', 'footfall_site_removal', {action: 'remove', site_id, confirm: String(site_id)});
    assert.equal(removed.removed, true);
    await refused('manager', 'footfall_stats', {action: 'setup', site_id}, DENIED);
    assert.equal(Number(sql('SELECT COUNT(*) AS n FROM footfall_events')[0].n), 0);
    console.log('PASS removal refused without the right confirm, then accepted, and the site is gone');

    const logs = docker('logs', name);
    assert.ok(!/PHP (Fatal|Warning|Deprecated|Notice)/.test(logs), logs.split('\n').filter(line => /PHP /.test(line)).slice(0, 5).join('\n'));
    console.log('PASS no PHP errors in the container log');
} catch (error) {
    try { console.error(docker('logs', '--tail', '30', name)); } catch { /* the container never started */ }
    throw error;
} finally {
    await browser?.close();
    site?.close();
    for (const args of [['rm', '-fv', name], ['volume', 'rm', '-f', name + '-data'], ...(SUBNET ? [['network', 'rm', name]] : [])]) {
        try { docker(...args); } catch { /* already gone */ }
    }
}
