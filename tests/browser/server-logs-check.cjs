// The browser test's own check that a server error explains itself (server-logs.cjs):
//
//   node tests/browser/server-logs-check.cjs [--port=48490] [--keep]
//
// It makes a throwaway install as the browser test does (app.cjs, one server), sets it up
// and signs in, in Chrome, with the same watcher the browser test puts on every page. Then
// it breaks that install from outside the app: the install's database file is overwritten
// with bytes that are not a database, so the next page is a real 500 from the app's own
// code. Nothing is added to the app for this (no route, no setting): a page that fails on
// purpose cannot exist in a build, because the breaking is done here, to a folder that is
// thrown away.
//
// It passes only when:
//   - nothing was a server error while setting up and signing in;
//   - the broken page is HTTP 500, and the watcher noted it with the time, GET, the address,
//     the worker, its port and the page state, and printed at once the app's log with the
//     database's error and its stack trace, and the end of the server's output;
//   - stopping the server from outside (as a crash would) is noted as a server that stopped
//     by itself;
//   - collect() copied laravel.log (with the error and its stack trace), server-0.log,
//     what-happened.txt and events.json out of the install, and the install's data folder is
//     gone afterwards while the copies stay;
//   - no session id of the install, and no password hash, is in the copies, and redact()
//     hides the values it promises to (cookies, tokens, passwords, keys).
// Exit codes: 0 pass, 1 a check failed (the copied logs are kept, and their folder named),
// 2 it could not run. It needs what the browser test needs (see accessibility.cjs).

'use strict';

const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { chromium } = require('playwright');
const App = require('./app.cjs');
const { ServerLogs, redact } = require('./server-logs.cjs');

const argv = process.argv.slice(2);
const opt = (name, fallback) => { const a = argv.find((x) => x.startsWith(`--${name}=`)); return a ? a.slice(name.length + 3) : fallback; };
const PORT = Number(opt('port', '48490'));
const KEEP = argv.includes('--keep');
const OWNER = { name: 'Dana Moreno', email: 'owner@example.test', password: App.password() };

const problems = [];
const check = (ok, what) => { console.log(`${ok ? 'ok  ' : 'FAIL'}  ${what}`); if (!ok) problems.push(what); };

async function submit(page, label, fields = {}) {
  for (const [name, value] of Object.entries(fields)) await page.locator(`main [name="${name}"]`).first().fill(value);
  await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.locator('main button[type="submit"]', { hasText: label }).first().click()]);
}

/** Every file under a folder, as [name, text]. */
const filesIn = (dir) => fs.readdirSync(dir).map((name) => [name, fs.readFileSync(path.join(dir, name), 'utf8')]);

(async () => {
  const folder = fs.mkdtempSync(path.join(os.tmpdir(), 'anvil-browser-logs-check-'));
  const printed = [];
  const logs = new ServerLogs({ folder, run: 'self-check', annotate: false, print: (line) => { printed.push(line); console.log(line.split('\n').map((l) => `    | ${l}`).join('\n')); } });

  const app = await App.start({ count: 1, port: PORT });
  logs.use(app);
  let browser;
  try {
    browser = await chromium.launch(process.env.ANVIL_CHROME ? { executablePath: process.env.ANVIL_CHROME } : { channel: 'chrome' });
    const base = app.servers[0].base;
    const context = await browser.newContext({ baseURL: base, viewport: { width: 1280, height: 900 } });
    const page = await context.newPage();
    page.setDefaultTimeout(30000);
    const w = { index: 0, state: 'setting up and signing in' };
    logs.attach(page, w);

    await page.goto('/install');
    await submit(page, 'Continue', { code: fs.readFileSync(path.join(app.data, 'setup-code.txt'), 'utf8').trim() });
    await submit(page, 'Continue');
    await submit(page, 'Continue', { name: OWNER.name, email: OWNER.email, password: OWNER.password, password_confirmation: OWNER.password });
    await submit(page, 'Continue', { name: 'Moreno household' });
    await submit(page, 'Continue');
    await submit(page, 'Finish setup');
    await page.goto('/login');
    await submit(page, 'Sign in', { email: OWNER.email, password: OWNER.password });
    check(new URL(page.url()).pathname === '/', 'set up and signed in');
    check(logs.events.length === 0, 'no server error while setting up and signing in');

    // The harness-side break: this throwaway install's database is no longer a database.
    fs.writeFileSync(path.join(app.data, 'database.sqlite'), 'This is not a database: the browser test broke it on purpose.\n'.repeat(512));
    w.state = 'the broken database';
    const response = await page.goto('/');
    const status = response ? response.status() : 0;
    check(status === 500, `the page on the broken database answers 500 (it answered ${status})`);

    const event = logs.events.find((e) => e.kind === 'response');
    check(Boolean(event), 'the watcher noted the 500');
    if (event) {
      check(event.status === 500 && event.method === 'GET' && event.url === '/', `it noted HTTP 500 GET / (${event.status} ${event.method} ${event.url})`);
      check(event.worker === 0 && event.port === PORT && event.run === 'self-check' && event.state === 'the broken database', 'it noted the worker, the port, the run and the page state');
      check(!Number.isNaN(Date.parse(event.time)) && Math.abs(Date.now() - Date.parse(event.time)) < 120000, `it noted the time (${event.time})`);
    }
    const shown = printed.join('\n');
    check(shown.includes(`Server error 1: HTTP 500 GET / (document; worker 0; port ${PORT}; self-check; page state "the broken database")`), 'the run printed the failing response at once');
    check(shown.includes("The app's log (storage/logs) gained") && /file is not a database/i.test(shown), "the excerpt has the app log's error");
    check(shown.includes('[stacktrace]') && /\n\s+#0 /.test(shown), 'the excerpt has its stack trace');
    check(shown.includes(`The last lines of the PHP server's output for port ${PORT}`), "the excerpt has the end of the server's output");

    // A server that stops without being asked to, as a crash would.
    const sessions = fs.readdirSync(path.join(app.data, 'storage', 'framework', 'sessions')).filter((n) => !n.startsWith('.'));
    await new Promise((resolve) => { app.servers[0].child.once('exit', resolve); app.servers[0].child.kill(); });
    check(logs.events.some((e) => e.kind === 'server-exit' && e.port === PORT), 'a server that stopped by itself is noted');

    const copied = logs.collect({ kind: 'self-check', detail: 'done; the copies are checked next' });
    await browser.close();
    browser = null;
    await App.stop(app);
    check(copied === logs.folder && !fs.existsSync(app.data), "the install's data folder is gone and the copies stay");

    const files = Object.fromEntries(filesIn(folder));
    check(['laravel.log', 'server-0.log', 'what-happened.txt', 'events.json'].every((n) => n in files), `the copies: ${Object.keys(files).sort().join(', ')}`);
    const appLog = files['laravel.log'] || '';
    check(/file is not a database/i.test(appLog) && appLog.includes('[stacktrace]') && /\n#0 /.test(appLog), 'laravel.log has the error with its stack trace');
    check((files['server-0.log'] || '').includes('URI: /'), "server-0.log has the server's output");
    const what = files['what-happened.txt'] || '';
    check(what.includes('HTTP 500 GET / (document; worker 0;') && what.includes(`the PHP server for port ${PORT} stopped by itself`), 'what-happened.txt lists both events');
    const events = JSON.parse(files['events.json'] || '[]');
    check(events.length === 3 && events[0].status === 500 && events[1].kind === 'server-exit', `events.json has the 3 events (${events.map((e) => e.kind).join(', ')})`);

    const everything = Object.values(files).join('\n') + shown;
    check(sessions.length > 0 && sessions.every((id) => !everything.includes(id)), `none of the install's ${sessions.length} session id(s) is in the copies or the output`);
    check(!/\$2[aby]\$|\$argon2/.test(everything), 'no password hash is in the copies or the output');

    const samples = [
      ['Cookie: laravel_session=abc; XSRF-TOKEN=def', 'abc'],
      ['set-cookie: anvil_keep_session=eyJpdiI6IkFCQyIsInZhbHVlIjoiREVGIn0%3D; path=/', 'eyJpdiI6'],
      ['GET /reset-password?token=s3cr3t&email=a@example.test', 's3cr3t'],
      ['{"_token":"tok123","password":"hunter2-made-up","passphrase":"made up words"}', 'hunter2'],
      ["['password' => 'made-up-pass', 'csrf_token' => 'csrf123']", 'made-up-pass'],
      ['remember_web_59ba36addc2b2f9401580f014c7f58ea4e30989d=value123', 'value123'],
      ['values (Dana, $2y$12$abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUVWXYZ01234)', '$2y$'],
      ['APP_KEY=base64:QUJDREVGR0hJSktMTU5PUFFSU1RVVldYWVowMTIzNDU2Nzg5', 'QUJDREVG'],
      ['sessions/Ab3dEf6hIj9kLm2nOp5qRs8tUv1wXy4zAb7cDe0f', 'Ab3dEf6hIj9kLm2nOp5qRs8tUv1wXy4zAb7cDe0f'],
    ];
    check(samples.every(([text, secret]) => !redact(text).includes(secret)), 'redact() hides cookies, tokens, passwords, hashes, keys and session ids');
    check(redact('views-0/0f1e2d3c4b5a69788796a5b4c3d2e1f0a1b2c3d4.php line 12') === 'views-0/0f1e2d3c4b5a69788796a5b4c3d2e1f0a1b2c3d4.php line 12', "redact() keeps a compiled view's hex name");
  } finally {
    if (browser) await browser.close();
    await App.stop(app);
  }

  if (problems.length) {
    console.log(`FAIL: ${problems.length} check(s) failed. The copied logs are in ${folder}`);
    process.exit(1);
  }
  if (KEEP) console.log(`The copied logs are kept in ${folder}`);
  else fs.rmSync(folder, { recursive: true, force: true });
  console.log('PASS: a 500 in a browser run is printed with the app\'s log and the server\'s output, and the logs are copied out before the install is removed.');
  process.exit(0);
})().catch((error) => { console.error(error); process.exit(2); });
