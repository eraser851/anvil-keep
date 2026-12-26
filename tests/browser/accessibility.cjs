// Anvil Keep's standing browser test, adopted from Anvil Books' (tests/browser at
// Books 5b156ba, brought up to Books f5d4234; Books 0.5 plan R8, R9; Keep 0.2 plan
// item 9): every page of Keep that exists, in every theme, light and dark (Terminal
// and Hearth are dark only), at 320, 390, 768 and 1280 px, in a real browser.
//
//   npm run test:browser                 the whole matrix
//   npm run test:browser -- --sample     a fixed sample (for pull requests): Harbor,
//                                        Glacier, High contrast and Custom, light and
//                                        dark, at 320 and 1280
//   options: --pages=home,setup   only page names that start with these
//            --themes=harbor,custom --modes=dark --widths=320,1280
//            --workers=4          servers and browser tabs in parallel (default 4)
//            --port=48190         the first server's port; the others follow it
//            --out=<folder>       where the report goes (default: a temporary folder)
//            --shard=2/4          one part of the cells: the theme, mode and width
//                                 cells in order, cut into n runs of nearly equal size;
//                                 the n parts together are the whole, each cell once
//                                 (CI runs the whole matrix in 4 parallel jobs this way;
//                                 tests/browser/shards.cjs checks the parts add up)
//            --report-only        exit 0 even when there are findings (a baseline run)
//            --keep               keep the temporary data folder for a look afterwards
//            --logs=<folder>      where the server's logs are copied when a page answers
//                                 500 or more, a server stops by itself, or the run fails
//                                 or is interrupted (default: <the --out folder>/server-logs;
//                                 see server-logs.cjs, which also says what is redacted)
//   environment: ANVIL_PHP (default "php"), ANVIL_CHROME (a browser to use instead of
//   the installed Chrome), ANVIL_BROWSER_DATA_DIR (an empty folder for the data).
//
// What it checks on every page, theme, mode and width:
//   - axe-core with the WCAG 2.0, 2.1 and 2.2 level A and AA rules;
//   - a visible focus indicator on every control in tab order: an outline (or a
//     ring) at least 2 px wide that reaches 3:1 against what is behind it;
//   - nothing cut: nothing reaches past the window's edge (the pages clip sideways
//     overflow rather than scroll), a control's own text fits in it, and text stays
//     in its box;
//   - no sideways scroll of the page;
//   - what axe cannot see (page-checks.cjs, gaps): every error tied to its field,
//     error summaries that link to their fields, the skip link to main as the first
//     stop, no text outside the landmarks, and targets of at least 24 px;
//   - no console errors, script errors, Content Security Policy violations or failed
//     requests, and the theme and mode asked for are the ones the page shows;
//   - no response of 500 or more (but maintenance mode's 503): each one is a finding,
//     and is printed at once with the app's log and the server's output (server-logs.cjs).
// And once per page (the first theme, light, at 1280 px), with forced colors on (a
// Windows contrast theme): every stop in the tab order still shows an outline, and
// the chosen theme card and the current page keep their mark.
//
// And once in the run, what a few pages do (behaviours.cjs), with the page script and without it: the
// bar for ticked transactions, the debt schedule's folded tables, and the lists that lead with the amount
// on a phone.
//
// The app runs from this working tree: PHP's built-in server, SQLite and a new data
// folder under the system's temporary folder (see app.cjs). It needs the front-end
// build (npm run build), PHP with pdo_sqlite, and Chrome. Nothing is downloaded.
// The run walks the setup wizard (checking each step on the way), finishes setup,
// signs in as the owner, checks every empty state, loads the sample household from
// Home's first run and checks Keep's screens with it (the budget, envelope mode, the
// bill calendar, rules, splits, subscriptions), then signs in as a second person who
// is not the owner, and last puts the app in maintenance mode for the 503 page.

'use strict';

const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { chromium } = require('playwright');
const { AxeBuilder } = require('@axe-core/playwright');
const App = require('./app.cjs');
const { ServerLogs } = require('./server-logs.cjs');
const { layout, focusState, gaps, forcedMarks, barContrast } = require('./page-checks.cjs');
const { tickedBar, foldedTables, phoneLists } = require('./behaviours.cjs');

const ALL_THEMES = ['harbor', 'fern', 'clay', 'glacier', 'orchid', 'volt', 'saffron', 'lagoon', 'claret', 'pewter', 'lichen', 'linen', 'contrast', 'terminal', 'hearth', 'custom'];
/** The presets with one mode only: the matrix draws them in dark only. */
const DARK_ONLY = ['terminal', 'hearth'];
const SAMPLE_THEMES = ['harbor', 'glacier', 'contrast', 'custom'];
const ALL_WIDTHS = [320, 390, 768, 1280];
const SAMPLE_WIDTHS = [320, 1280];
const AXE_TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22a', 'wcag22aa'];

/** The Custom theme the test uses: a pink accent that the derivation has to adjust in dark mode. */
const CUSTOM = { accent: '#c2185b', sidebar: null, tone: 'neutral', heading: 'montserrat', corners: 'soft' };

const OWNER = { name: 'Dana Moreno', email: 'owner@example.test', password: App.password() };
const VIEWER = { name: 'Sam Moreno', email: 'sam', password: App.password() };
const PERSON = { name: 'Alex Moreno', email: 'person@example.test', password: App.password() };
/** The documents passphrase, while the pages about it are checked. */
const PHRASE = App.password();

// ---------- Options ----------

const argv = process.argv.slice(2);
const opt = (name) => { const a = argv.find((x) => x.startsWith(`--${name}=`)); return a ? a.slice(name.length + 3) : null; };
const list = (name) => (opt(name) ? opt(name).split(',').map((s) => s.trim()).filter(Boolean) : null);
const sample = argv.includes('--sample');
const THEMES = list('themes') || (sample ? SAMPLE_THEMES : ALL_THEMES);
const MODES = list('modes') || ['light', 'dark'];
const WIDTHS = (list('widths') || (sample ? SAMPLE_WIDTHS : ALL_WIDTHS)).map(Number);
const PAGES = list('pages');
const WORKERS = Math.max(1, Number(opt('workers') || 4));
const OUT = path.resolve(opt('out') || fs.mkdtempSync(path.join(os.tmpdir(), 'anvil-browser-report-')));
const REPORT_ONLY = argv.includes('--report-only');
const PORT = Number(opt('port') || 48190);
const KEEP = argv.includes('--keep');
const LOGS = path.resolve(opt('logs') || path.join(OUT, 'server-logs'));
const SHARD = (() => {
  const s = opt('shard');
  if (s === null) return null;
  const m = /^(\d+)\/(\d+)$/.exec(s);
  if (!m || Number(m[1]) < 1 || Number(m[1]) > Number(m[2])) throw new Error(`--shard=${s}: give it as i/n, with i from 1 to n.`);
  return { index: Number(m[1]), of: Number(m[2]) };
})();

for (const t of THEMES) if (!ALL_THEMES.includes(t)) throw new Error(`Unknown theme ${t}.`);

const ALL_CELLS = [];
for (const theme of THEMES) for (const mode of MODES) for (const width of WIDTHS) {
  if (DARK_ONLY.includes(theme) && mode !== 'dark') continue;
  ALL_CELLS.push({ theme, mode, width });
}
/** The cells this run checks: all of them, or one part (--shard), a run of consecutive cells. */
const CELLS = SHARD
  ? ALL_CELLS.slice(Math.floor(((SHARD.index - 1) * ALL_CELLS.length) / SHARD.of), Math.floor((SHARD.index * ALL_CELLS.length) / SHARD.of))
  : ALL_CELLS;
if (CELLS.length === 0) throw new Error(`--shard=${SHARD.index}/${SHARD.of}: more parts than the ${ALL_CELLS.length} cells.`);
const cellName = (c) => `${c.theme} ${c.mode} ${c.width}`;
const shardLine = () => (SHARD ? `Part ${SHARD.index} of ${SHARD.of}: ${CELLS.length} of the ${ALL_CELLS.length} cells, from ${cellName(CELLS[0])} to ${cellName(CELLS[CELLS.length - 1])}.` : null);

const wanted = (name) => !PAGES || PAGES.some((p) => name.startsWith(p));

/** The server's own error output (server-logs.cjs); maintenance mode's 503 is meant. */
const narrowed = PAGES || opt('themes') || opt('modes') || opt('widths');
const logs = new ServerLogs({ folder: LOGS, run: SHARD ? `part ${SHARD.index} of ${SHARD.of}` : narrowed ? 'a narrowed run' : sample ? 'sample' : 'whole matrix' });
let maintenance = false;
logs.expect((status) => maintenance && status === 503);

// ---------- One render ----------

const findings = [];
let renders = 0;
const axeStats = { runs: 0, rules: 0, passes: 0 };

function add(f) { findings.push(f); }

async function setLook(w, cell) {
  if (w.look === `${cell.theme} ${cell.mode}`) return;
  const url = w.base;
  const cookies = [
    { name: 'anvil_palette', value: cell.theme, url },
    { name: 'anvil_theme', value: cell.mode, url },
  ];
  if (cell.theme === 'custom') cookies.push({ name: 'anvil_custom', value: encodeURIComponent(w.customCookie), url });
  await w.context.addCookies(cookies);
  await w.page.emulateMedia({ colorScheme: cell.mode, reducedMotion: 'reduce' });
  w.look = `${cell.theme} ${cell.mode}`;
}

/** Tab through the page from the top; every stop needs a 2 px indicator at 3:1. */
async function focusWalk(page) {
  await page.evaluate(() => { if (document.activeElement) document.activeElement.blur(); window.scrollTo(0, 0); });
  const stops = [];
  const seen = new Set();
  for (let i = 0; i < 200; i++) {
    await page.keyboard.press('Tab');
    const st = await page.evaluate(focusState);
    if (!st || seen.has(st.key)) break;
    seen.add(st.key);
    stops.push(st);
  }
  return stops;
}

async function check(w, name, cell, prepare) {
  const { page } = w;
  await setLook(w, cell);
  await page.setViewportSize({ width: cell.width, height: 900 });
  w.log = { console: [], errors: [], failed: [] };
  w.state = `${name}, ${cellName(cell)}`;
  const status = await prepare(page);
  await page.evaluate(() => document.fonts.ready);
  const where = { page: name, theme: cell.theme, mode: cell.mode, width: cell.width };
  renders++;

  if (status >= 500 && !(maintenance && status === 503)) add({ ...where, rule: 'server-error', source: 'server', target: `HTTP ${status}`, detail: `HTTP ${status} for ${new URL(page.url()).pathname}; the app's log and the server's output are printed above and copied to ${LOGS}` });

  const shown = await page.evaluate(() => [document.documentElement.dataset.palette, document.documentElement.dataset.theme]);
  const wantedMode = DARK_ONLY.includes(cell.theme) ? 'dark' : cell.mode;
  if (shown[0] !== cell.theme || shown[1] !== wantedMode) add({ ...where, rule: 'theme-not-applied', source: 'test', target: 'html', detail: `HTTP ${status}; the page shows ${shown.filter(Boolean).join(' ') || 'no theme'}` });

  const axe = await new AxeBuilder({ page }).withTags(AXE_TAGS).analyze();
  axeStats.runs++;
  axeStats.rules = Math.max(axeStats.rules, axe.passes.length + axe.violations.length + axe.incomplete.length + axe.inapplicable.length);
  axeStats.passes += axe.passes.length;
  for (const v of axe.violations) {
    for (const node of v.nodes) {
      add({ ...where, rule: v.id, source: 'axe', impact: v.impact, help: v.help, helpUrl: v.helpUrl, tags: v.tags.filter((t) => /^wcag/.test(t)), target: node.target.join(' '), detail: (node.failureSummary || '').replace(/\s+/g, ' ').slice(0, 300) });
    }
  }
  for (const v of axe.incomplete.filter((x) => x.id === 'color-contrast')) {
    for (const node of v.nodes) {
      // axe can't judge text on a bar fixed over the page when its lines lie over different rows, though
      // the bar hides them: measured here, against the bar's own color, and still a finding below 4.5:1.
      const data = node.any[0] && node.any[0].data;
      const ratio = data && data.messageKey === 'elmPartiallyObscuring' ? await w.page.evaluate(barContrast, node.target.join(' ')) : null;
      if (ratio !== null && ratio >= 4.5) continue;
      if (ratio !== null) add({ ...where, rule: 'color-contrast', source: 'bar', target: node.target.join(' '), detail: `${ratio.toFixed(2)}:1 on the bar it is in` });
      else add({ ...where, rule: 'color-contrast (needs review)', source: 'axe-review', impact: 'review', help: v.help, target: node.target.join(' '), detail: (node.any[0] && node.any[0].message || '').slice(0, 200) });
    }
  }

  const lay = await page.evaluate(layout);
  if (lay.overflow > 0) add({ ...where, rule: 'page-scrolls-sideways', source: 'layout', target: lay.culprit || 'html', detail: `${lay.overflow} px wider than the window` });
  for (const o of lay.outside) add({ ...where, rule: 'cut-off-at-the-edge', source: 'layout', target: o.split(' spans ')[0], detail: o });
  for (const c of lay.cut) add({ ...where, rule: 'control-text-cut', source: 'layout', target: c.split(' "')[0], detail: c });
  for (const s of lay.spilled) add({ ...where, rule: 'text-out-of-its-box', source: 'layout', target: s.split(' "')[0], detail: s });

  const gap = await page.evaluate(gaps);
  for (const g of gap.untied) add({ ...where, rule: 'error-not-tied-to-its-field', source: 'gaps', target: g.split(' ')[0], detail: g });
  for (const g of gap.summaries) add({ ...where, rule: 'error-summary-not-linked', source: 'gaps', target: g.split(' links')[0].split(' is not')[0], detail: g });
  for (const g of gap.landmarks) add({ ...where, rule: 'skip-link-or-landmarks', source: 'gaps', target: g.slice(0, 60), detail: g });
  for (const g of gap.targets) add({ ...where, rule: 'target-under-24px', source: 'gaps', target: g.split(' "')[0], detail: g });

  const stops = await focusWalk(page);
  for (const s of stops) {
    if (s.zero) continue;
    if (s.width < 2 || s.ratio < 3) {
      add({ ...where, rule: s.width === 0 ? 'focus-not-visible' : 'focus-indicator-weak', source: 'focus', target: s.target, detail: `${s.text ? `"${s.text}": ` : ''}${s.kind}${s.color ? `, ${s.color} on ${s.behind}, ${s.ratio.toFixed(2)}:1` : ''}` });
    }
  }

  // Forced colors (a Windows contrast theme), once per page: the focus outline and the marks stay.
  if (cell.theme === THEMES[0] && cell.mode === MODES[0] && cell.width === Math.max(...WIDTHS)) {
    await page.emulateMedia({ forcedColors: 'active' });
    try {
      for (const s of await focusWalk(page)) {
        if (!s.zero && (s.width < 2 || !/^outline/.test(s.kind))) add({ ...where, rule: 'forced-colors-focus-lost', source: 'forced-colors', target: s.target, detail: `${s.text ? `"${s.text}": ` : ''}${s.kind} with forced colors` });
      }
      for (const m of await page.evaluate(forcedMarks)) add({ ...where, rule: 'forced-colors-mark-lost', source: 'forced-colors', target: m.slice(0, 40), detail: m });
    } finally {
      await page.emulateMedia({ forcedColors: 'none' });
    }
  }

  const csp = await page.evaluate(() => window.__anvilCsp || []);
  for (const c of csp) add({ ...where, rule: 'csp-violation', source: 'console', target: c, detail: c });
  for (const e of w.log.errors) add({ ...where, rule: 'script-error', source: 'console', target: e.slice(0, 120), detail: e });
  for (const e of w.log.console) {
    // The browser reports the HTTP status of an error page as a console error; that is the page under test, not a fault.
    if (/^Failed to load resource: the server responded with a status of (403|404|419|503)/.test(e) && status >= 400) continue;
    add({ ...where, rule: 'console-error', source: 'console', target: e.slice(0, 120), detail: e });
  }
  for (const f of w.log.failed) add({ ...where, rule: 'request-failed', source: 'network', target: f, detail: f });
}

async function each(w, name, cells, prepare) {
  if (!wanted(name)) return;
  for (const cell of cells) {
    try {
      await check(w, name, cell, prepare);
    } catch (error) {
      add({ page: name, theme: cell.theme, mode: cell.mode, width: cell.width, rule: 'test-error', source: 'test', target: name, detail: String(error.message).split('\n')[0] });
    }
  }
  w.state = `between page states, after "${name}"`;
}

/** What a page does (behaviours.cjs), once in the run, by the first worker; each thing that isn't so is a finding. */
async function behaves(w, name, check) {
  if (w.index !== 0 || !wanted(name)) return;
  const cell = { theme: THEMES[0], mode: MODES[0], width: 1280 };
  w.state = name;
  await setLook(w, cell);
  w.log = { console: [], errors: [], failed: [] };
  let wrong;
  try {
    wrong = await check(w.page);
  } catch (error) {
    wrong = [`the check stopped: ${String(error.message).split('\n')[0]}`];
  }
  for (const what of [...wrong, ...w.log.errors]) add({ page: name, ...cell, rule: 'behaviour', source: 'behaviour', target: what.slice(0, 120), detail: what });
  await w.page.emulateMedia({ media: null });
  console.log(`${name}: ${wrong.length === 0 ? 'as it should be' : `${wrong.length} thing(s) not so`}`);
}

// ---------- Steps through the app ----------

async function go(page, url) {
  const res = await page.goto(url, { waitUntil: 'load' });
  return res ? res.status() : 0;
}

/** Fill the named fields of the page's main form and press its submit button with this label. */
async function submit(page, label, fields = {}) {
  for (const [name, value] of Object.entries(fields)) {
    const field = page.locator(`main [name="${name}"]`).first();
    const type = await field.getAttribute('type');
    if (type === 'radio') await page.locator(`main [name="${name}"][value="${value}"]`).check({ force: true });
    else await field.fill(value);
  }
  const [res] = await Promise.all([
    page.waitForNavigation({ waitUntil: 'load' }),
    page.locator('main button[type="submit"]:not([tabindex="-1"])', { hasText: label }).first().click(),
  ]);
  return res ? res.status() : 0;
}

async function expectPath(page, wantedPath, what) {
  const now = new URL(page.url()).pathname;
  if (now !== wantedPath) throw new Error(`${what}: expected ${wantedPath}, got ${now}`);
}

/**
 * A form posted without its token, as a forged one would be: the 419 page. The
 * framework also accepts a post that the browser marks as coming from the same
 * origin (Sec-Fetch-Site), and the browser will not let a page change that header,
 * so this one post is sent by the test without it and its answer shown in the page.
 */
async function post419(page) {
  await go(page, '/settings/appearance');
  const handler = async (route) => {
    const headers = { ...(await route.request().allHeaders()) };
    delete headers['sec-fetch-site'];
    await route.fulfill({ response: await route.fetch({ headers, maxRedirects: 0 }) });
  };
  await page.route('**/logout', handler);
  const [res] = await Promise.all([
    page.waitForNavigation({ waitUntil: 'load' }),
    page.evaluate(() => {
      const form = document.createElement('form');
      form.method = 'post';
      form.action = '/logout';
      document.body.append(form);
      form.submit();
    }),
  ]);
  await page.unroute('**/logout', handler);
  return res ? res.status() : 0;
}

async function signIn(page, who) {
  await go(page, '/login');
  await submit(page, 'Sign in', { email: who.email, password: who.password });
  await expectPath(page, '/', `signing in as ${who.name}`);
}

/** Sign whoever is signed in out, from Home (or from the page where a new person chooses a password). */
async function signOut(page) {
  await page.setViewportSize({ width: 1280, height: 900 });
  await go(page, '/');
  const here = new URL(page.url()).pathname;
  if (here === '/login') return;
  // Sign out is one of the top line's buttons (while the app lock is on, "Lock now" is another,
  // so the form is named).
  const button = here === '/first-sign-in' ? page.locator('main button[type="submit"]', { hasText: 'Sign out instead' }) : page.locator('.utilities form.sign-out button[type="submit"]');
  await button.click();
  await page.waitForURL('**/login');
}

// ---------- The run ----------

function barrier(n) {
  let waiting = 0; let release; let promise = new Promise((r) => { release = r; });
  return async () => {
    waiting++;
    const mine = promise;
    if (waiting === n) { waiting = 0; const r = release; promise = new Promise((x) => { release = x; }); r(); }
    await mine;
  };
}

async function worker(w, sync, app) {
  const cells = CELLS.filter((_, i) => i % WORKERS === w.index);
  const { page } = w;
  const at = (p) => async (pg) => go(pg, p);

  // Setup, step by step. Each worker walks the wizard in its own session; only the
  // first one finishes it, once every worker has checked every step.
  await each(w, 'setup: welcome, before the code', cells, at('/install'));
  await each(w, 'setup: welcome, the server help open', cells, async (pg) => {
    const status = await go(pg, '/install');
    await pg.locator('main details.disclosure > summary').click();
    return status;
  });
  await go(page, '/install');
  const code = fs.readFileSync(path.join(app.data, 'setup-code.txt'), 'utf8').trim();
  await submit(page, 'Continue', { code });
  await expectPath(page, '/install/database', 'the setup code');
  await each(w, 'setup: welcome, after the code', cells, at('/install'));
  await each(w, 'setup: database', cells, at('/install/database'));
  await go(page, '/install/database');
  await submit(page, 'Continue');
  await expectPath(page, '/install/owner', 'the database step');
  await each(w, 'setup: owner', cells, at('/install/owner'));
  await each(w, 'setup: owner, with errors', cells, async (pg) => { await go(pg, '/install/owner'); return submit(pg, 'Continue', { name: '', email: 'not an email', password: 'short', password_confirmation: 'other' }); });
  await each(w, 'setup: import an export', cells, at('/install/import'));
  await each(w, 'setup: restore a backup', cells, at('/install/restore'));
  await go(page, '/install/owner');
  await submit(page, 'Continue', { name: OWNER.name, email: OWNER.email, password: OWNER.password, password_confirmation: OWNER.password });
  await expectPath(page, '/install/business', 'the owner step');
  await each(w, 'setup: household', cells, at('/install/business'));
  await each(w, 'setup: household, with errors', cells, async (pg) => {
    await go(pg, '/install/business');
    // A zone that is not on the list, as a form that was tampered with would send.
    await pg.evaluate(() => { const option = document.querySelector('#field-timezone option'); option.value = 'Mars/Olympus'; option.selected = true; });
    return submit(pg, 'Continue', { name: '' });
  });
  await go(page, '/install/business');
  await submit(page, 'Continue', { name: 'Moreno household' });
  await expectPath(page, '/install/currency', 'the household step');
  await each(w, 'setup: currency', cells, at('/install/currency'));
  await go(page, '/install/currency');
  await submit(page, 'Continue');
  await expectPath(page, '/install/done', 'the currency step');
  await each(w, 'setup: review and finish', cells, at('/install/done'));
  await sync();
  if (w.index === 0) {
    await go(page, '/install/done');
    await submit(page, 'Finish setup');
    await expectPath(page, '/login', 'finishing setup');
  }
  await sync();

  // Signed out.
  await each(w, 'sign in', cells, at('/login'));
  await each(w, 'sign in, with errors', cells, async (pg) => { await go(pg, '/login'); return submit(pg, 'Sign in', { email: OWNER.email, password: 'not the password' }); });
  await signIn(page, OWNER);

  // Before any account: the first run and every empty state (Keep 0.2, VM17 and VM18).
  await each(w, 'home, first run', cells, at('/'));
  await each(w, 'home, the phone menu open', cells, async (pg) => {
    const status = await go(pg, '/');
    // The menu at the start of the top line is shown up to 760 px; above that the rail is.
    const menu = pg.locator('.phone-menu > summary');
    if (await menu.isVisible()) await menu.click();
    return status;
  });
  await each(w, 'spending, nothing yet', cells, at('/spending'));
  await each(w, 'accounts, none yet', cells, at('/accounts'));
  await each(w, 'add an account', cells, at('/accounts/new'));
  await each(w, 'imports, none yet', cells, at('/imports'));
  await each(w, 'import a statement', cells, at('/imports/new'));
  await each(w, 'categories', cells, at('/categories'));
  await each(w, 'budget, no budget yet', cells, at('/budget'));
  await each(w, 'bills, none yet', cells, at('/budget/bills'));
  await each(w, 'what repeats, nothing yet', cells, at('/budget/bills/repeats'));
  await each(w, 'subscriptions, none yet', cells, at('/spending/subscriptions'));
  await each(w, 'rules, none yet', cells, at('/spending/rules'));
  await each(w, 'add a rule', cells, at('/spending/rules/new'));
  await each(w, 'add a rule, with errors', cells, async (pg) => { await go(pg, '/spending/rules/new'); return submit(pg, 'Make it a rule', { match_text: '' }); });
  // Keep 0.4, step 7: Plan › Goals before any goal, the form; step 9: Debt with no debts.
  await each(w, 'plan: goals, nothing yet', cells, at('/plan'));
  await each(w, 'plan: add a goal', cells, at('/plan/goals/new'));
  await each(w, 'plan: add a goal, with errors', cells, async (pg) => { await go(pg, '/plan/goals/new'); return submit(pg, 'Add the goal', { name: '' }); });
  await each(w, 'plan: debt, no loans or cards', cells, at('/plan/debt'));
  // Keep 0.4, step 8: Plan › Cash flow with no account included.
  await each(w, 'plan: cash flow, no account', cells, at('/plan/cash-flow'));
  // Keep 0.5: Plan › Investments before any investment account (mockups YM1, YM30, YM35 to YM41).
  await each(w, 'plan: investments, nothing yet', cells, at('/plan/investments'));
  await each(w, 'plan: investments, activity, nothing yet', cells, at('/plan/investments/activity'));
  await each(w, 'plan: investments, add an activity', cells, at('/plan/investments/activity/new'));
  await each(w, 'plan: investments, import activity, no account', cells, at('/plan/investments/activity/import'));
  await each(w, 'plan: investments, past imports, none yet', cells, at('/plan/investments/activity/imports'));
  await each(w, 'plan: investments, securities, none yet', cells, at('/plan/investments/securities'));
  await each(w, 'plan: investments, add a security', cells, at('/plan/investments/securities/new'));
  await each(w, 'plan: investments, add a security, with errors', cells, async (pg) => { await go(pg, '/plan/investments/securities/new'); return submit(pg, 'Add security', { symbol: 'TWO WORDS' }); });
  await each(w, 'plan: investments, prices, none yet', cells, at('/plan/investments/prices'));
  await each(w, 'plan: investments, import prices', cells, at('/plan/investments/prices/import'));
  await each(w, 'plan: investments, gains, no sales yet', cells, at('/plan/investments/gains'));
  await each(w, 'plan: investments, gains, unrealized, nothing held', cells, at('/plan/investments/gains/unrealized'));
  await each(w, 'plan: investments, gains, the summary, nothing yet', cells, at('/plan/investments/gains/summary'));
  await each(w, 'plan: investments, received coins, nothing yet', cells, at('/plan/investments/gains/received'));
  await each(w, 'taxes: year, first use', cells, at('/taxes'));
  await each(w, 'taxes: tags, none yet', cells, at('/taxes/tags'));
  await each(w, 'settings', cells, at('/settings'));
  await each(w, 'settings: appearance', cells, at('/settings/appearance'));
  await each(w, 'settings: household', cells, at('/settings/branding'));
  await each(w, 'settings: export', cells, at('/settings/export'));
  await each(w, 'settings: backups, no key yet', cells, at('/settings/backups'));
  await each(w, 'settings: updates', cells, at('/settings/updates'));
  await each(w, 'settings: general', cells, at('/settings/general'));
  await each(w, 'settings: general, with errors', cells, async (pg) => {
    await go(pg, '/settings/general');
    await pg.evaluate(() => { const option = document.querySelector('#field-timezone option'); option.value = 'Mars/Olympus'; option.selected = true; });
    return submit(pg, 'Save');
  });
  await each(w, 'settings: security', cells, at('/settings/security'));
  await each(w, 'settings: security, with errors', cells, async (pg) => {
    await go(pg, '/settings/security');
    // A choice that is not on the page, as a form that was tampered with would send.
    await pg.evaluate(() => { const radio = document.querySelector('main input[name="lock"][value="60"]'); radio.value = '30'; radio.checked = true; });
    return submit(pg, 'Save');
  });

  // The app lock (the shared platform's, Books 290fc8c): on (60 minutes, so nothing locks by
  // itself) for these states only, each worker's own session locked with "Lock now", which
  // while the lock is on is one of the top line's buttons (the form is submitted directly
  // here). Wrong passwords are not counted here: the
  // test's cache forgets them after each request; the PHP tests count them.
  const lockOn = wanted('lock: ');
  if (w.index === 0 && lockOn) {
    await go(page, '/settings/security');
    await submit(page, 'Save', { lock: '60' });
  }
  await sync();
  const locked = async (pg) => {
    const status = await go(pg, '/lock');
    if (new URL(pg.url()).pathname === '/lock') return status;
    const [res] = await Promise.all([
      pg.waitForNavigation({ waitUntil: 'load' }),
      pg.evaluate(() => document.querySelector('form[action$="/lock/now"]').submit()),
    ]);
    return res ? res.status() : 0;
  };
  await each(w, 'lock: locked', cells, locked);
  await each(w, 'lock: wrong password', cells, async (pg) => { await locked(pg); return submit(pg, 'Unlock', { password: 'not the password' }); });
  if (lockOn) {
    await go(page, '/lock');
    if (new URL(page.url()).pathname === '/lock') await submit(page, 'Unlock', { password: OWNER.password });
    await expectPath(page, '/', 'unlocking');
  }
  await sync();
  if (w.index === 0 && lockOn) {
    await go(page, '/settings/security');
    await submit(page, 'Save', { lock: 'off' });
  }
  await sync();

  await each(w, 'settings: about', cells, at('/settings/about'));
  await each(w, 'error 404', cells, at('/no-such-page'));
  await each(w, 'error 419', cells, post419);
  await sync();

  // The sample household, loaded the way Home offers it (V11).
  if (w.index === 0) {
    await go(page, '/');
    await submit(page, 'Look around with sample data');
    await expectPath(page, '/', 'loading the sample data');
  }
  await sync();
  const ids = JSON.parse(App.helper(app.env, ['ids']));

  await each(w, 'home, with the sample', cells, at('/'));
  await each(w, 'spending, October', cells, at('/spending?month=2026-10'));
  await each(w, 'spending, nothing matches', cells, at('/spending?month=2026-09&q=zoo'));
  await each(w, 'spending, what a rule set', cells, at(`/spending?rule=${ids.rule}&month=all`));
  await each(w, 'accounts', cells, at('/accounts'));
  await each(w, 'an account', cells, at(`/accounts/${ids.checking}`));
  await each(w, 'a split transaction', cells, at(`/transactions/${ids.costco}`));
  // Keep 0.4, step 11: a split transaction's delete page lists its lines (it said "Needs a category").
  await each(w, 'delete a split transaction', cells, at(`/transactions/${ids.costco}/delete`));
  await each(w, 'a split, rebalancing', cells, at(`/transactions/${ids.costco}/rebalance?amount=231.58&direction=out`));
  await each(w, 'splitting a transaction', cells, at(`/transactions/${ids.plain}/split`));
  await each(w, 'a transfer', cells, at(`/transactions/${ids.transfer}`));
  await each(w, 'imports', cells, at('/imports'));
  await each(w, 'an import', cells, at(`/imports/${ids.import}`));
  await each(w, 'rules', cells, at('/spending/rules'));
  await each(w, 'a rule', cells, at(`/spending/rules/${ids.rule}/edit`));
  await each(w, 'rules, changing the order', cells, at('/spending/rules?order=1'));
  await each(w, 'rules, apply to the past', cells, at('/spending/rules/apply'));
  await each(w, 'subscriptions', cells, at('/spending/subscriptions'));
  await each(w, 'budget, October', cells, at('/budget?month=2026-10'));
  await each(w, 'budget, before the first', cells, at('/budget?month=2025-12'));
  await each(w, 'budget, set up November', cells, at('/budget/setup?month=2026-11'));
  await each(w, 'budget, a category', cells, at(`/budget/categories/${ids.travel}?month=2026-10`));
  await each(w, 'bills, the month grid', cells, at('/budget/bills?month=2026-10'));
  await each(w, 'bills, the list', cells, at('/budget/bills?month=2026-10&view=list'));
  await each(w, 'add a bill', cells, at('/budget/bills/new'));
  await each(w, 'a bill', cells, at(`/budget/bills/${ids.item}/edit`));
  await each(w, 'what repeats', cells, at('/budget/bills/repeats'));
  await each(w, 'remove the sample data', cells, at('/sample/remove'));
  await each(w, 'settings, with the sample', cells, at('/settings'));
  await each(w, 'export', cells, at('/spending/export?month=2026-10'));
  await each(w, 'reconcile, start', cells, at(`/reconcile?account=${ids.checking}`));
  // Keep 0.3, steps 8 and 9: the three reports, the budget's pace and a folded group, the bulk bar with rows ticked.
  await each(w, 'reports: spending by category', cells, at('/spending/reports?from=2025-11&to=2026-10'));
  await each(w, 'reports: money in and out', cells, at('/spending/reports/in-and-out?from=2025-11&to=2026-10'));
  await each(w, 'reports: net worth', cells, at('/spending/reports/net-worth?from=2025-11&to=2026-10'));
  await each(w, 'budget, this month with its pace', cells, at('/budget'));
  await each(w, 'budget, a group folded', cells, async (pg) => {
    const status = await go(pg, '/budget?month=2026-10');
    await pg.locator('details.budget-group > summary').first().click();
    return status;
  });
  await each(w, 'spending, three ticked', cells, async (pg) => {
    const status = await go(pg, '/spending?month=2026-10');
    const boxes = pg.locator('table[data-bulk-table] tbody input[type="checkbox"]');
    for (let i = 0; i < 3; i++) await boxes.nth(i).check({ force: true });
    return status;
  });
  // The bar's fields fold on a narrow window: opened there (elsewhere they are there already).
  await each(w, 'spending, three ticked, the fields open', cells, async (pg) => {
    const status = await go(pg, '/spending?month=2026-10');
    const boxes = pg.locator('table[data-bulk-table] tbody input[type="checkbox"]');
    for (let i = 0; i < 3; i++) await boxes.nth(i).check({ force: true });
    const fold = pg.locator('[data-bulk-fold]');
    if (await fold.isVisible()) await fold.click();
    return status;
  });
  await sync();
  await behaves(w, 'spending, the bar for ticked transactions', (pg) => tickedBar(pg, '/spending?month=2026-10', 'Set from the bar'));
  await sync();

  // Keep 0.4, step 7: the fixture's goals on the sample; the gauge's first use, then with the
  // suggested essential categories saved.
  if (w.index === 0) fs.writeFileSync(path.join(app.data, 'browser-goals.json'), App.helper(app.env, ['plan-goals']));
  await sync();
  const goals = JSON.parse(fs.readFileSync(path.join(app.data, 'browser-goals.json'), 'utf8'));
  await each(w, 'plan: goals, the gauge first used', cells, at('/plan'));
  await each(w, 'plan: essential categories, first use', cells, at('/plan/emergency-fund/essential'));
  await sync();
  if (w.index === 0) App.helper(app.env, ['plan-essentials']);
  await sync();
  await each(w, 'plan: goals', cells, at('/plan'));
  await each(w, 'plan: a goal', cells, at(`/plan/goals/${goals.trip}`));
  await each(w, 'plan: a goal whose date has passed', cells, at(`/plan/goals/${goals.car}`));
  await each(w, 'plan: a goal recorded by hand', cells, at(`/plan/goals/${goals.laptop}`));
  await each(w, 'plan: change a goal', cells, at(`/plan/goals/${goals.trip}/edit`));
  await each(w, 'plan: emergency fund', cells, at('/plan/emergency-fund'));
  await each(w, 'plan: essential categories', cells, at('/plan/emergency-fund/essential'));

  // Keep 0.4, step 8: cash flow on the sample, Wallet cash's warning on, a one-time item, a skip.
  if (w.index === 0) fs.writeFileSync(path.join(app.data, 'browser-cash-flow.json'), App.helper(app.env, ['plan-cash-flow']));
  await sync();
  const flow = JSON.parse(fs.readFileSync(path.join(app.data, 'browser-cash-flow.json'), 'utf8'));
  await each(w, 'plan: cash flow', cells, at('/plan/cash-flow'));
  await each(w, 'plan: cash flow, the folds open', cells, async (pg) => {
    const status = await go(pg, '/plan/cash-flow');
    await pg.evaluate(() => document.querySelectorAll('main details').forEach((d) => { d.open = true; }));
    return status;
  });
  await each(w, 'plan: cash flow, Wallet cash', cells, at(`/plan/cash-flow?account=${flow.wallet}`));
  await each(w, 'plan: cash flow, 90 days added up', cells, at('/plan/cash-flow?account=all&days=90&shown=1&everyday=1'));
  await each(w, 'plan: cash flow, every day', cells, at('/plan/cash-flow?every=1'));
  await each(w, 'plan: cash flow, the accounts counted', cells, at('/plan/cash-flow/accounts'));
  if (flow.overdue) await each(w, 'plan: an overdue bill', cells, at(`/plan/cash-flow/overdue/${flow.overdue.item}?date=${flow.overdue.date}`));
  if (flow.card) await each(w, 'add a card\'s payment', cells, at(`/budget/bills/new?kind=transfer&transfer=${flow.card}&name=Payment`));
  await each(w, 'bills, a skip and a one-time item', cells, at('/budget/bills'));
  await each(w, 'add a one-time item', cells, at('/budget/bills/once/new'));
  await each(w, 'a one-time item, its payment', cells, at(`/budget/bills/once/${flow.once}/link`));
  // Keep 0.4, step 11 (XM1): Home leads with the low-balance warning and the gauge's line
  // (Wallet cash's cushion raised for it, then put back).
  await sync();
  if (w.index === 0) App.helper(app.env, ['plan-home', 'on']);
  await sync();
  await each(w, 'home with the plan\'s two lines', cells, at('/'));
  await sync();
  if (w.index === 0) App.helper(app.env, ['plan-home', 'off']);
  await sync();

  // Keep 0.4, step 9: the debt planner on the sample. Two debts with terms, then all three: a
  // plan worked out, your own order, its schedule; the terms form; a card's page and the
  // statement's balance; then a plan kept and tracked, and two plans kept from snapshots the
  // sample never reaches on its own (never paid off; minimums above the monthly amount).
  if (w.index === 0) fs.writeFileSync(path.join(app.data, 'browser-debt.json'), App.helper(app.env, ['plan-debt', 'some']));
  await sync();
  const debt = JSON.parse(fs.readFileSync(path.join(app.data, 'browser-debt.json'), 'utf8'));
  await each(w, 'plan: debt, debts without terms', cells, at('/plan/debt'));
  await each(w, 'plan: debt, add its terms', cells, at(`/plan/debt/terms/${debt.car}`));
  await each(w, 'plan: debt, terms with errors', cells, async (pg) => { await go(pg, `/plan/debt/terms/${debt.car}`); return submit(pg, 'Save the terms', { apr: 'abc', due_day: '40' }); });
  await sync();
  if (w.index === 0) App.helper(app.env, ['plan-debt', 'all']);
  await sync();
  // shown=1 says the form was sent, so the debts ticked go with it: without them the page is
  // the form again with "Choose at least one debt", and no plan is worked out.
  const ticked = `debts[]=${debt.visa}&debts[]=${debt.mc}&debts[]=${debt.car}`;
  await each(w, 'plan: debt, a new plan', cells, at(`/plan/debt?shown=1&extra=200.00&order=snowball&${ticked}`));
  await each(w, 'plan: debt, your own order', cells, at(`/plan/debt?shown=1&extra=200.00&order=custom&${ticked}&own[]=${debt.car}&own[]=${debt.visa}&own[]=${debt.mc}`));
  await each(w, 'plan: debt, the schedule', cells, at(`/plan/debt/schedule?shown=1&extra=200.00&order=snowball&${ticked}`));
  await each(w, 'plan: debt, the schedule, the folds open', cells, async (pg) => {
    const status = await go(pg, `/plan/debt/schedule?shown=1&extra=200.00&order=snowball&${ticked}`);
    await pg.evaluate(() => document.querySelectorAll('main details').forEach((d) => { d.open = true; }));
    return status;
  });
  await behaves(w, 'plan: debt, the folded tables', (pg) => foldedTables(pg, `/plan/debt/schedule?shown=1&extra=200.00&order=snowball&${ticked}`));
  await each(w, 'plan: an account, its debt terms', cells, at(`/accounts/${debt.visa}`));
  await each(w, 'plan: the statement\'s balance', cells, at(`/accounts/${debt.car}/statement-balance`));
  await each(w, 'plan: the statement\'s balance, worked out', cells, async (pg) => { await go(pg, `/accounts/${debt.car}/statement-balance`); return submit(pg, 'Work out the difference', { balance: '15000.00' }); });
  await sync();
  if (w.index === 0) fs.writeFileSync(path.join(app.data, 'browser-debt-kept.json'), App.helper(app.env, ['plan-debt', 'kept']));
  await sync();
  const kept = JSON.parse(fs.readFileSync(path.join(app.data, 'browser-debt-kept.json'), 'utf8'));
  await each(w, 'plan: debt, tracking', cells, at('/plan/debt'));
  await each(w, 'plan: debt, a kept plan', cells, at(`/plan/debt/plans/${kept.tracked}`));
  await each(w, 'plan: debt, never paid off', cells, at(`/plan/debt/plans/${kept.never}`));
  await each(w, 'plan: debt, minimums above the monthly amount', cells, at(`/plan/debt/plans/${kept.over}`));
  await each(w, 'plan: debt, starting again', cells, at(`/plan/debt/new?from=${kept.tracked}`));
  await sync();

  // Keep 0.4, step 10: files kept with transactions (XM34 to XM37). The fixture's three
  // receipts on Costco, ten files on another transaction; then each refusal: a ZIP named as
  // a PDF and an eleventh file, sent from the page as a person would, and the page a file
  // over 10 MB is sent back to (refused by the server's request limit before Keep sees it).
  // None is added.
  if (w.index === 0) fs.writeFileSync(path.join(app.data, 'browser-attachments.json'), App.helper(app.env, ['attachments']));
  await sync();
  const files = JSON.parse(fs.readFileSync(path.join(app.data, 'browser-attachments.json'), 'utf8'));
  const attach = (id, name, buffer) => async (pg) => {
    await go(pg, `/transactions/${id}`);
    await pg.locator('main input[type="file"][name="file"]').setInputFiles({ name, mimeType: 'application/pdf', buffer });
    return submit(pg, 'Attach');
  };
  await each(w, 'a transaction with three files', cells, at(`/transactions/${files.costco}`));
  await each(w, 'attach: not the type its name says', cells, attach(files.costco, 'receipt.pdf', Buffer.concat([Buffer.from('PK\x03\x04', 'latin1'), Buffer.alloc(60)])));
  // The page a body over the server's limit is sent back to. (Sending 11 MB from the page
  // here left PHP's one-request-at-a-time test server now and then too slow for the next
  // state's requests; the redirect itself has its PHP test.)
  await each(w, 'attach: too large', cells, at(`/transactions/${files.costco}?too_large=1`));
  await each(w, 'attach: ten files already', cells, attach(files.full, 'one-more.pdf', Buffer.from('%PDF-1.4\n%%EOF\n')));
  await each(w, 'remove a file', cells, at(`/transactions/${files.costco}/attachments/${files.pdf}/remove`));
  await each(w, 'delete a transaction with files', cells, at(`/transactions/${files.costco}/delete`));
  if (files.import) await each(w, 'undo an import with files', cells, at(`/imports/${files.import}/undo`));
  await sync();

  // Keep 0.5, step 13: the fixture's investments on the sample (tests/Support/HouseholdInvest, as
  // the suite adds them), so every investment page is seen with figures: Holdings with each warning,
  // a holding's own page, the activity list and the form of every kind, choosing a sale's lots,
  // securities, prices, gains, each import step, the investment accounts' pages, Home and net worth.
  if (w.index === 0) fs.writeFileSync(path.join(app.data, 'browser-investments.json'), App.helper(app.env, ['investments']));
  await sync();
  const inv = JSON.parse(fs.readFileSync(path.join(app.data, 'browser-investments.json'), 'utf8'));
  await each(w, 'plan: investments, holdings', cells, at('/plan/investments?date=2026-10-31'));
  await each(w, 'plan: investments, holdings today', cells, at('/plan/investments'));
  await each(w, 'plan: investments, holdings with an old price', cells, at('/plan/investments?date=2026-03-31'));
  await each(w, 'plan: investments, holdings with a basis missing', cells, at('/plan/investments?date=2026-01-31'));
  await each(w, 'plan: investments, holdings, a day with errors', cells, at('/plan/investments?date=2026-02-30'));
  await each(w, 'plan: investments, a holding', cells, at(`/plan/investments/holdings/${inv.brokerage}/${inv.qrtz}?date=2026-10-31`));
  await each(w, 'plan: investments, a holding at average cost', cells, at(`/plan/investments/holdings/${inv.brokerage}/${inv.mwidx}?date=2026-10-31`));
  await each(w, 'plan: investments, a holding moved in', cells, at(`/plan/investments/holdings/${inv.wallet}/${inv.btc}?date=2026-10-31`));
  await each(w, 'plan: investments, activity', cells, at('/plan/investments/activity'));
  await each(w, 'plan: investments, activity of one account', cells, at(`/plan/investments/activity?account=${inv.brokerage}`));
  for (const kind of ['buy', 'sell', 'dividend', 'reinvested_dividend', 'interest', 'fee', 'split', 'cash_in_lieu', 'symbol_change', 'transfer', 'received', 'trade', 'opening']) {
    await each(w, `plan: investments, the form: ${kind}`, cells, at(`/plan/investments/activity/new/${kind}?account=${inv.brokerage}&security=${inv.qrtz}`));
  }
  await each(w, 'plan: investments, the form, with errors', cells, async (pg) => { await go(pg, `/plan/investments/activity/new/sell?account=${inv.brokerage}&security=${inv.qrtz}`); return submit(pg, 'Save', { quantity: '9999', total: 'lots' }); });
  // The preview makes the sale and undoes it in one transaction; the workers send theirs at
  // about the same moment, as two windows could (each waits for the other's write lock).
  await each(w, 'plan: investments, the form, its preview', cells, async (pg) => { await go(pg, `/plan/investments/activity/new/sell?account=${inv.brokerage}&security=${inv.qrtz}`); return submit(pg, 'Preview', { quantity: '4', total: '249.20', fee: '0' }); });
  await each(w, 'plan: investments, change a sale', cells, at(`/plan/investments/activity/${inv.sale}/edit`));
  await each(w, 'plan: investments, choose a sale\'s lots', cells, at(`/plan/investments/activity/${inv.sale}/lots`));
  await each(w, 'plan: investments, remove an activity', cells, at(`/plan/investments/activity/${inv.buy}/delete`));
  await each(w, 'plan: investments, import activity', cells, at('/plan/investments/activity/import'));
  await each(w, 'plan: investments, import activity, the columns', cells, at(`/plan/investments/activity/import/${inv.map}/map`));
  await each(w, 'plan: investments, import activity, the review', cells, at(`/plan/investments/activity/import/${inv.review}/review`));
  await each(w, 'plan: investments, securities', cells, at('/plan/investments/securities'));
  await each(w, 'plan: investments, a security', cells, at(`/plan/investments/securities/${inv.qrtz}/edit`));
  await each(w, 'plan: investments, remove a security', cells, at(`/plan/investments/securities/${inv.qrtz}/delete`));
  await each(w, 'plan: investments, prices', cells, at('/plan/investments/prices'));
  await each(w, 'plan: investments, a security\'s prices', cells, at(`/plan/investments/prices?security=${inv.qrtz}`));
  await each(w, 'plan: investments, a price', cells, at(`/plan/investments/prices/${inv.price}/edit`));
  await each(w, 'plan: investments, add a price, with errors', cells, async (pg) => { await go(pg, '/plan/investments/prices'); return submit(pg, 'Add the price', { date: '', price: 'lots' }); });
  await each(w, 'plan: investments, import prices, the columns', cells, at(`/plan/investments/prices/import/${inv.columns}/columns`));
  await each(w, 'plan: investments, a positions file, its preview', cells, at(`/plan/investments/prices/import/${inv.preview}/preview`));
  await each(w, 'plan: investments, gains', cells, at('/plan/investments/gains'));
  await each(w, 'plan: investments, gains of 2026, long term', cells, at('/plan/investments/gains?year=2026&term=long'));
  await each(w, 'plan: investments, gains, unrealized', cells, at('/plan/investments/gains/unrealized?date=2026-10-31'));
  await each(w, 'plan: investments, gains, the summary', cells, at('/plan/investments/gains/summary?year=2026'));
  await each(w, 'plan: investments, received coins', cells, at('/plan/investments/gains/received'));
  // Keep 0.5, step 14: "How Keep works out gains" (mockup YM41).
  await each(w, 'plan: investments, how Keep works out gains', cells, at('/plan/investments/gains/how'));
  await each(w, 'plan: investments, an investment account', cells, at(`/accounts/${inv.brokerage}`));
  await each(w, 'plan: investments, change an investment account', cells, at(`/accounts/${inv.brokerage}/edit`));
  await each(w, 'plan: investments, accounts', cells, at('/accounts'));
  await each(w, 'plan: investments, home', cells, at('/'));
  await each(w, 'plan: investments, net worth', cells, at('/spending/reports/net-worth?from=2025-11&to=2026-10'));
  await sync();

  // Keep 0.6, steps 5 and 6: tax tags on the sample (tests/browser/helper.php taxes), so every
  // Taxes page and every tag control is seen with content: the Tags and Year tabs with totals,
  // a tag's list (and one with an item moved in), a transaction with two tags and its split page,
  // a split with its tag on one line, a category's Tax tag page with its preview, a rule that adds
  // a tag, the bulk bar's tag and Spending filtered by a tag, and the import review's Tax tag column;
  // step 8's payments, withholding, a target, a gift not in money (helper.php taxes, its second part).
  if (w.index === 0) fs.writeFileSync(path.join(app.data, 'browser-taxes.json'), App.helper(app.env, ['taxes']));
  await sync();
  const tax = JSON.parse(fs.readFileSync(path.join(app.data, 'browser-taxes.json'), 'utf8'));
  await each(w, 'taxes: tags, with tags', cells, at('/taxes/tags?year=2026'));
  await each(w, 'taxes: tags, changing the order', cells, at('/taxes/tags?year=2026&order=1'));
  await each(w, 'taxes: year, with totals', cells, at('/taxes?year=2026'));
  await each(w, 'taxes: year, an item counted in another year', cells, at(`/taxes?year=${tax.movedFrom}`));
  await each(w, 'taxes: a tag\'s list', cells, at(`/taxes/tags/${tax.medical}?year=2026`));
  await each(w, 'taxes: a tag\'s list, an item moved in', cells, at(`/taxes/tags/${tax.giving}?year=2026`));
  await each(w, 'taxes: a tag\'s list, nothing that year', cells, at(`/taxes/tags/${tax.giving}?year=2027`));
  await each(w, 'taxes: edit a tag', cells, at(`/taxes/tags/${tax.medical}/edit`));
  await each(w, 'taxes: make a tag, the name used', cells, async (pg) => { await go(pg, '/taxes/tags'); return submit(pg, 'Add the tag', { name: 'Childcare' }); });
  await each(w, 'a transaction with tax tags', cells, at(`/transactions/${tax.two}`));
  await each(w, 'splitting a tagged transaction', cells, at(`/transactions/${tax.two}/split`));
  await each(w, 'a split with a tag on one line', cells, at(`/transactions/${tax.split}`));
  await each(w, 'a category\'s tax tag', cells, at(`/categories/${tax.doctor}/tax-tag?from=2025-01-01`));
  await each(w, 'a rule that adds a tag', cells, at(`/spending/rules/${tax.rule}/edit`));
  await each(w, 'spending, one tax tag', cells, at(`/spending?tag=${tax.medical}&month=all`));
  // The bar at its fullest: with tags there are two more fields and the sentence about them.
  await each(w, 'spending, three ticked, with a tag to add', cells, async (pg) => {
    const status = await go(pg, '/spending?month=2026-10');
    const boxes = pg.locator('table[data-bulk-table] tbody input[type="checkbox"]');
    for (let i = 0; i < 3; i++) await boxes.nth(i).check({ force: true });
    const fold = pg.locator('[data-bulk-fold]');
    if (await fold.isVisible()) await fold.click();
    return status;
  });
  await behaves(w, 'spending, the bar with a tag to add', (pg) => tickedBar(pg, '/spending?month=2026-10', 'Set from the fuller bar'));
  await sync();
  await each(w, 'categories, with tax tags', cells, at('/categories'));
  await each(w, 'import review, the tax tag column', cells, at(`/imports/pending/${tax.review}/review`));
  // Keep 0.6, step 8: the Payments tab and its forms, Medical, Charitable giving, Money in and Gains,
  // each with content and in its empty and first-use states (mockups payments, payments-empty,
  // payments-first, payment-record, payment-mismatch, medical, charitable, gains, gains-empty, year-empty).
  await each(w, 'taxes: payments, with a target and withholding', cells, at('/taxes/payments?year=2026'));
  await each(w, 'taxes: payments, copied periods waiting', cells, at('/taxes/payments?year=2027'));
  await each(w, 'taxes: payments, the first time, copy last year\'s periods', cells, at('/taxes/payments?year=2028'));
  await each(w, 'taxes: payments, none', cells, at('/taxes/payments?year=2020'));
  await each(w, 'taxes: record a payment from its transaction', cells, at(`/taxes/payments/new?transaction=${tax.unrecorded}&year=2026`));
  await each(w, 'taxes: record a payment, the amount differs', cells, async (pg) => { await go(pg, `/taxes/payments/new?transaction=${tax.unrecorded}&year=2026`); return submit(pg, 'Record the payment', { amount: '99999.99' }); });
  await each(w, 'taxes: record a payment, typed', cells, at('/taxes/payments/new?year=2026'));
  await each(w, 'taxes: change a payment', cells, at(`/taxes/payments/${tax.payment}/edit`));
  await each(w, 'taxes: record a copied period', cells, at(`/taxes/payments/${tax.waiting}/edit`));
  await each(w, 'taxes: withholding from a statement', cells, at(`/taxes/payments/${tax.statement}/edit`));
  await each(w, 'taxes: your target', cells, at('/taxes/payments/target?year=2026&paid_to=Federal'));
  await each(w, 'taxes: the paychecks', cells, at('/taxes/payments/paychecks?year=2026'));
  await each(w, 'taxes: medical', cells, at('/taxes/medical?year=2026'));
  await each(w, 'taxes: medical, one paying account', cells, at(`/taxes/medical?year=2026&account=${tax.checking}`));
  await each(w, 'taxes: medical, none', cells, at('/taxes/medical?year=2020'));
  await each(w, 'taxes: charitable giving', cells, at('/taxes/charitable?year=2026'));
  await each(w, 'taxes: add a gift not in money', cells, at('/taxes/charitable/gifts/new?year=2026'));
  await each(w, 'taxes: add a gift not in money, with errors', cells, async (pg) => { await go(pg, '/taxes/charitable/gifts/new?year=2026'); return submit(pg, 'Add the gift', { recipient: '', amount: 'lots' }); });
  await each(w, 'taxes: change a gift not in money', cells, at(`/taxes/charitable/gifts/${tax.item}/edit`));
  await each(w, 'taxes: money in by category', cells, at('/taxes/income?year=2026'));
  await each(w, 'taxes: gains', cells, at('/taxes/gains?year=2026'));
  await each(w, 'taxes: gains, no sales', cells, at('/taxes/gains?year=2020'));
  await each(w, 'taxes: year, nothing', cells, at('/taxes?year=2020'));
  await each(w, 'a transaction recorded as a payment', cells, at(`/transactions/${tax.paid}`));
  await each(w, 'a transaction to record as a payment', cells, at(`/transactions/${tax.unrecorded}`));
  await each(w, 'a paycheck with withholding lines', cells, at(`/transactions/${tax.paycheck}`));
  await sync();

  // Keep 0.6, steps 7 and 9: the vault and the package (tests/browser/helper.php tax-documents):
  // Documents with content, removed, waiting and empty, adding (with the too-large refusal), a
  // document's page (opening, waiting for its file, can't be opened, removing for good), the Year
  // tab's Documents and Package sections with "changed since", Charitable giving's document marks,
  // and Package made, changed, failed, empty and its list of changes (mockups documents*, document*,
  // package*, year); and the damaged-document mark: a document whose file is missing (found on every
  // view), "Check the files" finding the damaged one and an attachment, each listed with a link.
  if (w.index === 0) fs.writeFileSync(path.join(app.data, 'browser-tax-documents.json'), App.helper(app.env, ['tax-documents']));
  await sync();
  const vault = JSON.parse(fs.readFileSync(path.join(app.data, 'browser-tax-documents.json'), 'utf8'));
  await each(w, 'taxes: documents', cells, at('/taxes/documents?year=2026'));
  await each(w, 'taxes: documents, copied and waiting', cells, at('/taxes/documents?year=2027'));
  await each(w, 'taxes: documents, none', cells, at('/taxes/documents?year=2020'));
  await each(w, 'taxes: documents, add one', cells, at('/taxes/documents?year=2020&add=1'));
  await each(w, 'taxes: documents, a file too large', cells, at('/taxes/documents?year=2026&too_large=1'));
  await each(w, 'taxes: documents, add one, with errors', cells, async (pg) => { await go(pg, '/taxes/documents?year=2020&add=1'); return submit(pg, 'Add the document', { title: '' }); });
  await each(w, 'taxes: a document', cells, at(`/taxes/documents/${vault.receipt}`));
  await each(w, 'taxes: a document waiting for its file', cells, at(`/taxes/documents/${vault.waiting}`));
  await each(w, 'taxes: a document that can\'t be opened', cells, at(`/taxes/documents/${vault.damaged}`));
  await each(w, 'taxes: a document whose file is missing', cells, at(`/taxes/documents/${vault.missing}`));
  await each(w, 'taxes: documents, after check the files', cells, async (pg) => { await go(pg, '/taxes/documents?year=2026'); return submit(pg, 'Check the files'); });
  await each(w, 'taxes: a removed document', cells, at(`/taxes/documents/${vault.gone}`));
  await each(w, 'taxes: remove a document for good', cells, at(`/taxes/documents/${vault.gone}/delete`));
  await each(w, 'taxes: year, with documents and a package changed since', cells, at('/taxes?year=2026'));
  await each(w, 'taxes: charitable giving, with documents', cells, at('/taxes/charitable?year=2026'));
  await each(w, 'taxes: package, changed since', cells, at('/taxes/package?year=2026'));
  await each(w, 'taxes: package, what changed', cells, at('/taxes/package/changes?year=2026'));
  await each(w, 'taxes: package, not made yet', cells, at('/taxes/package?year=2025'));
  await each(w, 'taxes: package, nothing recorded', cells, at('/taxes/package?year=2020'));
  await each(w, 'taxes: package, failed', cells, async (pg) => {
    await go(pg, '/taxes/package?year=2026');
    await pg.locator('main input[name="documents"]').check({ force: true });
    const [res] = await Promise.all([
      pg.waitForNavigation({ waitUntil: 'load' }),
      pg.locator('main button[type="submit"]', { hasText: 'Make the package' }).first().click(),
    ]);
    return res ? res.status() : 0;
  });
  await sync();

  // Keep 0.3: a statement reconciled and the next one being worked, and another app's file waiting.
  const recon = w.index === 0 ? App.helper(app.env, ['reconcile']) : null;
  if (w.index === 0) fs.writeFileSync(path.join(app.data, 'browser-reconcile.json'), recon);
  await sync();
  const r = JSON.parse(fs.readFileSync(path.join(app.data, 'browser-reconcile.json'), 'utf8'));
  await each(w, 'reconcile, working', cells, at(`/reconciliations/${r.open}`));
  await behaves(w, 'lists on a phone', (pg) => phoneLists(pg, ['/spending?month=2026-10', '/budget/bills?month=2026-10&view=list', '/spending/subscriptions', '/accounts', `/reconciliations/${r.open}`], `/reconciliations/${r.open}`));
  await each(w, 'reconcile, what may be missing', cells, at(`/reconciliations/${r.open}?help=1`));
  await each(w, 'an account, reconciling', cells, at(`/accounts/${ids.checking}`));
  await each(w, 'home, a reconciliation unfinished', cells, at('/'));
  await each(w, 'delete a reconciled transaction', cells, at(`/transactions/${r.reconciled}/delete`));
  await each(w, 'import from another app: categories', cells, at(`/imports/pending/${r.qif}/categories`));
  await each(w, 'import from another app: review', cells, at(`/imports/pending/${r.qifReview}/review`));
  await each(w, 'import review, only what needs a category', cells, at(`/imports/pending/${r.qifReview}/review?needs=1`));
  await sync();
  if (w.index === 0) App.helper(app.env, ['budget-mode', 'envelope']);
  await sync();
  await each(w, 'budget, envelope mode', cells, at('/budget?month=2026-10'));
  await sync();
  if (w.index === 0) App.helper(app.env, ['budget-mode', 'classic']);
  await sync();

  // Backups once there is a key and a backup. (From Keep 0.6 the backup stops on the document and
  // the attachment the tax-documents helper damaged, so this page also shows Keep's notice naming them.)
  if (w.index === 0 && (wanted('settings: backups, with a key') || wanted('home, with the backup key reminder'))) {
    try {
      await go(page, '/settings/backups');
      await submit(page, 'Create a key file');
      await go(page, '/settings/backups');
      await submit(page, 'Back up now');
    } catch (error) {
      add({ page: 'settings: backups', theme: '-', mode: '-', width: 0, rule: 'test-error', source: 'test', target: 'making a key and a backup', detail: String(error.message).split('\n')[0] });
    }
  }
  await sync();
  await each(w, 'settings: backups, with a key and a backup', cells, at('/settings/backups'));

  // Keep 0.7: Settings › Documents passphrase, and Taxes › Documents and the pages around it while the vault is
  // locked. Turned on for these pages only: every page after them is seen with it off, as in 0.6.
  const settings = '/settings/documents-passphrase';
  await each(w, 'passphrase, off', cells, at(settings));
  if (!PAGES || PAGES.some((x) => 'passphrase'.startsWith(x) || x.startsWith('passphrase'))) {
    const phrase = PHRASE;
    const atKey = async (pg) => {
      const status = await go(pg, `${settings}/recovery-key`);
      if (new URL(pg.url()).pathname === `${settings}/recovery-key`) return status;
      // None on screen in this session, or its 15 minutes are over: choose a passphrase again. One is worked on at a time.
      for (let i = 0; i < 20; i++) {
        await go(pg, `${settings}/set`);
        const answer = await submit(pg, 'Next: the recovery key', { passphrase: phrase, passphrase_again: phrase, understood: 'I understand' });
        if (new URL(pg.url()).pathname === `${settings}/recovery-key`) return answer;
        await pg.waitForTimeout(500);
      }
      throw new Error('the recovery key was not shown');
    };
    await each(w, 'passphrase, set one', cells, at(`${settings}/set`));
    await each(w, 'passphrase, set one, with errors', cells, async (pg) => { await go(pg, `${settings}/set`); return submit(pg, 'Next: the recovery key', { passphrase: 'eleven char', passphrase_again: 'eleven char', understood: 'i undrestand' }); });
    await each(w, 'passphrase, the recovery key', cells, atKey);
    await each(w, 'passphrase, the recovery key, a group wrong', cells, async (pg) => { await atKey(pg); return submit(pg, 'Turn on the passphrase', { recovery_key_group_3: 'ZZZU', recovery_key_group_7: 'ZZZU' }); });
    await each(w, 'passphrase, the printed sheet', cells, async (pg) => { await atKey(pg); return go(pg, `${settings}/recovery-key/print`); });
    await sync();
    if (w.index === 0) fs.writeFileSync(path.join(app.data, 'browser-passphrase.json'), App.helper(app.env, ['passphrase', 'on'], { ANVIL_BROWSER_PASSPHRASE: phrase }));
    await sync();

    // Locked.
    await each(w, 'passphrase, on, locked', cells, at(settings));
    await each(w, 'passphrase, documents locked', cells, at('/taxes/documents?year=2026'));
    await each(w, 'passphrase, documents locked, none for the year', cells, at('/taxes/documents?year=2020'));
    await each(w, 'passphrase, documents locked, one asked for', cells, at(`/taxes/documents/${vault.receipt}/open`));
    await each(w, 'passphrase, documents locked, a wrong one', cells, async (pg) => { await go(pg, '/taxes/documents?year=2026'); return submit(pg, 'Unlock', { passphrase: 'not the right passphrase' }); });
    await each(w, 'passphrase, documents, with the recovery key', cells, at('/taxes/documents/recover?year=2026'));
    await each(w, 'passphrase, documents, with the recovery key, with errors', cells, async (pg) => { await go(pg, '/taxes/documents/recover?year=2026'); return submit(pg, 'Unlock and save the new passphrase', { recovery_key: 'not one', new_passphrase: 'eleven char', new_passphrase_again: 'eleven char' }); });
    await each(w, 'passphrase, a document, locked', cells, at(`/taxes/documents/${vault.receipt}`));
    await each(w, 'passphrase, a transaction with files, locked', cells, at(`/transactions/${files.costco}`));
    await each(w, 'passphrase, package, locked', cells, at('/taxes/package?year=2026'));
    await each(w, 'passphrase, change', cells, at(`${settings}/change`));
    await each(w, 'passphrase, change, with errors', cells, async (pg) => { await go(pg, `${settings}/change`); return submit(pg, 'Change the passphrase', { new_passphrase: 'eleven char' }); });
    await each(w, 'passphrase, change, with the recovery key', cells, at(`${settings}/change?with=recovery-key`));
    await each(w, 'passphrase, turn off', cells, at(`${settings}/off`));
    await each(w, 'passphrase, turn off, with errors', cells, async (pg) => { await go(pg, `${settings}/off`); return submit(pg, 'Turn off the passphrase'); });
    await each(w, 'passphrase, older backups', cells, at(`${settings}/older-backups`));

    // Unlocked, each worker in its own session.
    for (let i = 0; i < 20; i++) {
      await go(page, '/taxes/documents?year=2026&after=settings');
      await submit(page, 'Unlock', { passphrase: phrase });
      if (new URL(page.url()).pathname === settings) break;
      await page.waitForTimeout(500);
    }
    await expectPath(page, settings, 'unlocking the vault');
    await each(w, 'passphrase, on, unlocked', cells, at(settings));
    await each(w, 'passphrase, documents unlocked', cells, at('/taxes/documents?year=2026'));
    await each(w, 'passphrase, make a new recovery key', cells, at(`${settings}/new-recovery-key`));
    await each(w, 'passphrase, the new recovery key', cells, async (pg) => { await go(pg, `${settings}/new-recovery-key`); return submit(pg, 'Make a new recovery key'); });
    await sync();
    if (w.index === 0) App.helper(app.env, ['passphrase', 'off'], { ANVIL_BROWSER_PASSPHRASE: phrase });
    await sync();
  }

  // Keep 0.7: Settings › People, the Whose choice, what a viewer sees, and a first sign-in. The people
  // sign in with plain sign-in names ("sam", "noor"), which the shared sign-in page takes.
  const household = ['people', 'whose', 'viewer', 'first sign-in'].some((p) => !PAGES || PAGES.some((x) => p.startsWith(x) || x.startsWith(p)));
  await each(w, 'people, only the owner', cells, at('/settings/people'));
  await sync();
  if (w.index === 0 && household) fs.writeFileSync(path.join(app.data, 'browser-people.json'), App.helper(app.env, ['people'], { ANVIL_BROWSER_PASSWORD: VIEWER.password }));
  await sync();
  if (household) {
    const h = JSON.parse(fs.readFileSync(path.join(app.data, 'browser-people.json'), 'utf8'));
    await each(w, 'people', cells, at('/settings/people'));
    await each(w, 'people, add a person', cells, at('/settings/people/new'));
    await each(w, 'people, add a person, with errors', cells, async (pg) => { await go(pg, '/settings/people/new'); return submit(pg, 'Add and make a one-time code', { name: 'Luis Moreno', sign_in_name: 'luis', role: 'viewer' }); });
    await each(w, 'people, a one-time code', cells, async (pg) => { await go(pg, `/settings/people/${h.priya}`); return submit(pg, 'Make a new code'); });
    await each(w, 'people, change', cells, at(`/settings/people/${h.luis}`));
    await each(w, 'people, change, turned off', cells, at(`/settings/people/${h.elena}`));
    await each(w, 'people, change, waiting for a password', cells, at(`/settings/people/${h.noor}`));
    await each(w, 'people, what they did', cells, at(`/settings/people/${h.luis}/history`));
    await each(w, 'whose, accounts', cells, at('/accounts'));
    await each(w, 'whose, accounts, Luis', cells, at(`/accounts?whose=${h.luisUser}`));
    await each(w, 'whose, accounts, Sam, who has none', cells, at(`/accounts?whose=${h.samUser}`));
    await each(w, 'whose, home, Luis', cells, at(`/?whose=${h.luisUser}`));
    await each(w, 'whose, home, everyone', cells, at('/'));
    await each(w, 'whose, spending, shared', cells, at('/spending?whose=shared&month=2026-10'));
    await each(w, 'whose, spending, Sam, who has none', cells, at(`/spending?whose=${h.samUser}`));
    await each(w, 'whose, report of spending, shared', cells, at('/spending/reports?whose=shared'));
    await each(w, 'whose, report of money in and out, Luis', cells, at(`/spending/reports/in-and-out?whose=${h.luisUser}`));
    await each(w, 'whose, report of net worth, shared', cells, at('/spending/reports/net-worth?whose=shared'));
    await each(w, 'whose, an account\'s form', cells, at(`/accounts/${h.wallet}/edit`));
    await sync();

    // Sam, a viewer: every page to look at, and no control that changes anything.
    await signOut(page);
    await signIn(page, VIEWER);
    for (const [name, url] of [
      ['home', '/'], ['accounts', '/accounts'], ['an account', `/accounts/${ids.checking}`], ['spending', '/spending?month=2026-10'], ['categories', '/categories'],
      ['imports', '/imports'], ['an import', `/imports/${ids.import}`], ['rules', '/spending/rules'], ['reconcile, working', `/reconciliations/${r.open}`],
      ['budget', '/budget?month=2026-10'], ['bills', '/budget/bills'], ['what repeats', '/budget/bills/repeats'], ['goals', '/plan'], ['emergency fund', '/plan/emergency-fund'],
      ['cash flow', '/plan/cash-flow'], ['debt', '/plan/debt'], ['holdings', '/plan/investments'], ['prices', '/plan/investments/prices'],
      ['taxes', '/taxes'], ['tax tags', '/taxes/tags'], ['tax payments', '/taxes/payments'], ['documents', '/taxes/documents?year=2026'], ['settings', '/settings'],
      ['refused, a page', `/accounts/${h.wallet}/edit`], ['refused, a file', '/taxes/documents/1/open'], ['refused, the owner\'s', '/settings/people'],
    ]) await each(w, `viewer, ${name}`, cells, at(url));

    // Noor, with a one-time code: the page to choose a password, and the code once it ran out.
    const noor = { name: 'Noor Haddad', email: 'noor', password: h.code };
    const withCode = async (pg) => { await go(pg, '/login'); return submit(pg, 'Sign in', { email: noor.email, password: noor.password }); };
    await signOut(page);
    await withCode(page);
    await expectPath(page, '/first-sign-in', 'signing in with a one-time code');
    await each(w, 'first sign-in', cells, at('/first-sign-in'));
    await each(w, 'first sign-in, with errors', cells, async (pg) => { await go(pg, '/first-sign-in'); return submit(pg, 'Save and go on', { password: 'too short', password_confirmation: 'too short' }); });
    await signOut(page);
    await sync();
    if (w.index === 0) App.helper(app.env, ['code-ran-out', String(h.noor)]);
    await sync();
    await each(w, 'first sign-in, the code ran out', cells, withCode);
    await each(w, 'first sign-in, the code ran out, opened by anyone', cells, at('/first-sign-in/code-ran-out'));
  }

  // Someone who is not the owner.
  const notOwner = wanted('error 403') || wanted('settings, not the owner') || wanted('settings: about, not the owner') || wanted('settings: appearance, not the owner');
  if (w.index === 0 && notOwner) App.helper(app.env, ['add-person', PERSON.name, PERSON.email], { ANVIL_BROWSER_PASSWORD: PERSON.password });
  await sync();
  if (notOwner) {
    await signOut(page);
    await signIn(page, PERSON);
  }
  await each(w, 'error 403 (backups, not the owner)', cells, at('/settings/backups'));
  await each(w, 'error 403 (general, not the owner)', cells, at('/settings/general'));
  await each(w, 'settings, not the owner', cells, at('/settings'));
  await each(w, 'settings: appearance, not the owner', cells, at('/settings/appearance'));
  await each(w, 'settings: about, not the owner', cells, at('/settings/about'));
  await sync();

  // Maintenance mode, last.
  if (w.index === 0 && wanted('error 503')) { App.artisan(app.env, ['down']); maintenance = true; }
  await sync();
  await each(w, 'error 503 (maintenance)', cells, at('/'));
  await sync();
  if (w.index === 0 && wanted('error 503')) { App.artisan(app.env, ['up']); maintenance = false; }
}

function summarise(meta) {
  // One instance is a rule, a page and a target; it may show in many renders.
  const instances = new Map();
  for (const f of findings) {
    const k = `${f.rule}\u0000${f.page}\u0000${f.target}`;
    const i = instances.get(k) || { rule: f.rule, source: f.source, impact: f.impact, help: f.help, helpUrl: f.helpUrl, tags: f.tags, page: f.page, target: f.target, detail: f.detail, renders: [] };
    i.renders.push(`${f.theme} ${f.mode} ${f.width}`);
    instances.set(k, i);
  }
  const all = [...instances.values()];
  const byRule = {};
  for (const i of all) {
    const r = byRule[i.rule] || (byRule[i.rule] = { rule: i.rule, source: i.source, impact: i.impact, help: i.help, helpUrl: i.helpUrl, tags: i.tags, instances: 0, occurrences: 0, pages: {} });
    r.instances++;
    r.occurrences += i.renders.length;
    (r.pages[i.page] = r.pages[i.page] || []).push(i);
  }
  const byPage = {};
  for (const i of all) {
    const p = byPage[i.page] || (byPage[i.page] = { page: i.page, instances: 0, occurrences: 0, rules: new Set() });
    p.instances++; p.occurrences += i.renders.length; p.rules.add(i.rule);
  }
  const cellCount = CELLS.length;
  const where = (renders) => {
    const set = new Set(renders);
    if (set.size === cellCount) return `every render (${cellCount})`;
    const themes = [...new Set(renders.map((r) => r.split(' ')[0]))];
    const modes = [...new Set(renders.map((r) => r.split(' ')[1]))];
    const widths = [...new Set(renders.map((r) => r.split(' ')[2]))];
    return `${set.size} of ${cellCount}: ${themes.length === THEMES.length ? 'all themes' : themes.join(', ')}; ${modes.length === MODES.length ? 'both modes' : modes.join(', ')}; ${widths.length === WIDTHS.length ? 'all widths' : widths.join(', ') + ' px'}`;
  };
  const rules = Object.values(byRule).sort((a, b) => b.instances - a.instances || b.occurrences - a.occurrences);
  const pages = Object.values(byPage).map((p) => ({ ...p, rules: [...p.rules] })).sort((a, b) => b.instances - a.instances);

  const lines = [];
  lines.push(`Anvil Keep browser test: ${meta.result}`);
  lines.push(`${meta.started} to ${meta.finished} (${meta.minutes} minutes); ${renders} renders: ${meta.pages} page states x ${CELLS.length} theme, mode and width cells (${THEMES.length} themes, ${MODES.join(' and ')}, ${WIDTHS.join(', ')} px).`);
  lines.push(`Themes: ${THEMES.join(', ')} (${THEMES.filter((t) => DARK_ONLY.includes(t)).join(' and ') || 'none'} dark only; Custom: accent ${CUSTOM.accent}, ${CUSTOM.tone}, ${CUSTOM.heading}, ${CUSTOM.corners}). axe-core ${meta.axe} with ${AXE_TAGS.join(', ')}; Playwright ${meta.playwright}; ${meta.browser}.`);
  if (SHARD) lines.push(shardLine());
  lines.push(`Commit ${meta.commit}${meta.dirty ? ' with uncommitted changes' : ''}. ${WORKERS} workers. axe ran ${meta.axeRuns} times, up to ${meta.axeRules} rules a page (${meta.axePassedChecks} rule passes in all).`);
  lines.push('');
  lines.push(`Findings: ${all.length} (a rule, a page and an element), seen ${findings.length} times across the renders.`);
  lines.push('');
  lines.push('By rule (findings / times seen / pages):');
  for (const r of rules) lines.push(`  ${r.rule.padEnd(34)} ${String(r.instances).padStart(5)} ${String(r.occurrences).padStart(7)}  ${Object.keys(r.pages).length} pages${r.impact ? `, ${r.impact}` : ''}${r.tags && r.tags.length ? `, ${r.tags.join(' ')}` : ''}`);
  lines.push('');
  lines.push('By page (findings / times seen / rules):');
  for (const p of pages) lines.push(`  ${p.page.padEnd(46)} ${String(p.instances).padStart(5)} ${String(p.occurrences).padStart(7)}  ${p.rules.join(', ')}`);
  lines.push('');
  lines.push('Every finding, by rule and page:');
  for (const r of rules) {
    lines.push('');
    lines.push(`== ${r.rule}${r.help ? `: ${r.help}` : ''}${r.helpUrl ? ` (${r.helpUrl.replace(/\?.*$/, '')})` : ''}`);
    for (const [pageName, list] of Object.entries(r.pages)) {
      lines.push(`  ${pageName}`);
      for (const i of list) lines.push(`    ${i.target}\n      ${where(i.renders)}\n      ${i.detail}`);
    }
  }
  fs.mkdirSync(OUT, { recursive: true });
  fs.writeFileSync(path.join(OUT, 'browser-report.txt'), lines.join('\n') + '\n');
  fs.writeFileSync(path.join(OUT, 'browser-report.json'), JSON.stringify({ meta, byRule: rules.map((r) => ({ ...r, pages: Object.fromEntries(Object.entries(r.pages).map(([k, v]) => [k, v.map((i) => ({ target: i.target, detail: i.detail, where: where(i.renders), renders: i.renders }))])) })), byPage: pages }, null, 2));
  return { lines, instances: all.length };
}

/** What an interruption (Ctrl+C, or the CI runner stopping the job) has to clean up. */
const running = { app: null, browser: null, stopping: false };

// Interrupted: the logs are copied out before the data folder goes, then the servers stop.
// (Playwright is launched with its own SIGINT and SIGTERM handling off, which would exit at
// once and leave the data folder; the browser is closed here instead.)
for (const signal of ['SIGINT', 'SIGTERM']) {
  process.on(signal, async () => {
    if (running.stopping) return;
    running.stopping = true;
    if (running.app) {
      // Ctrl+C reaches the PHP servers too: their stopping now is not a server error.
      for (const s of running.app.servers) s.stopping = true;
      logs.collect({ kind: 'interrupted', detail: `the run got ${signal}` });
      if (running.browser) await Promise.race([running.browser.close().catch(() => {}), new Promise((r) => setTimeout(r, 5000))]);
      await App.stop({ ...running.app, keep: KEEP });
    }
    process.exit(130);
  });
}

(async () => {
  const startedAt = new Date();
  if (SHARD) console.log(shardLine());
  let app;
  try {
    app = await App.start({ count: WORKERS, port: PORT });
  } catch (error) {
    // A server that could not start: its output says why (app.cjs keeps that install, as before).
    if (error.install) logs.use(error.install).collect({ kind: 'start-failed', detail: String(error.message).split('\n')[0] });
    throw error;
  }
  running.app = app;
  logs.use(app);
  let browser;
  let exitCode = 1;
  let failure = null;
  let instances = 0;
  try {
    const customCookie = App.helper(app.env, ['custom-cookie', JSON.stringify(CUSTOM)]);
    browser = await chromium.launch({ ...(process.env.ANVIL_CHROME ? { executablePath: process.env.ANVIL_CHROME } : { channel: 'chrome' }), handleSIGINT: false, handleSIGTERM: false });
    running.browser = browser;
    const workers = [];
    for (let index = 0; index < WORKERS; index++) {
      const base = app.servers[index].base;
      const context = await browser.newContext({ baseURL: base, viewport: { width: 1280, height: 900 }, deviceScaleFactor: 1, reducedMotion: 'reduce' });
      await context.addInitScript(() => {
        window.__anvilCsp = [];
        document.addEventListener('securitypolicyviolation', (e) => window.__anvilCsp.push(`${e.violatedDirective} ${e.blockedURI || 'inline'}`));
      });
      const page = await context.newPage();
      page.setDefaultTimeout(30000);
      const w = { index, base, context, page, customCookie, look: null, log: { console: [], errors: [], failed: [] } };
      page.on('console', (m) => { if (m.type() === 'error') w.log.console.push(m.text()); });
      page.on('pageerror', (e) => w.log.errors.push(e.message));
      page.on('requestfailed', (r) => { if (!/^data:/.test(r.url())) w.log.failed.push(`${r.method()} ${new URL(r.url()).pathname} ${r.failure() ? r.failure().errorText : ''}`); });
      page.on('response', (r) => { if (r.request().resourceType() !== 'document' && r.status() >= 400) w.log.failed.push(`${r.request().method()} ${new URL(r.url()).pathname} ${r.status()}`); });
      logs.attach(page, w);
      workers.push(w);
    }
    const sync = barrier(WORKERS);
    await Promise.all(workers.map((w) => worker(w, sync, app)));
    const finishedAt = new Date();
    const pageStates = new Set(findings.map((f) => f.page)).size;
    const run = (cmd) => { try { return require('node:child_process').execFileSync('git', cmd, { cwd: App.REPO }).toString().trim(); } catch { return ''; } };
    const meta = {
      started: startedAt.toISOString(), finished: finishedAt.toISOString(),
      minutes: ((finishedAt - startedAt) / 60000).toFixed(1),
      renders, pages: Math.round(renders / CELLS.length), pageStatesWithFindings: pageStates,
      themes: THEMES, modes: MODES, widths: WIDTHS, workers: WORKERS,
      axe: JSON.parse(fs.readFileSync(path.join(App.REPO, 'node_modules', 'axe-core', 'package.json'), 'utf8')).version,
      playwright: JSON.parse(fs.readFileSync(path.join(App.REPO, 'node_modules', 'playwright', 'package.json'), 'utf8')).version,
      browser: `${browser.browserType().name()} ${browser.version()}`,
      commit: run(['rev-parse', '--short', 'HEAD']), dirty: run(['status', '--porcelain']) !== '',
      axeRuns: axeStats.runs, axeRules: axeStats.rules, axePassedChecks: axeStats.passes,
      shard: SHARD ? { index: SHARD.index, of: SHARD.of, cells: CELLS.map(cellName), allCells: ALL_CELLS.length } : null,
      result: findings.length ? 'FINDINGS' : 'PASS',
    };
    const summary = summarise(meta);
    instances = summary.instances;
    console.log(summary.lines.slice(0, summary.lines.indexOf('Every finding, by rule and page:')).join('\n'));
    console.log(`\nReport: ${path.join(OUT, 'browser-report.txt')}`);
    exitCode = instances && !REPORT_ONLY ? 1 : 0;
  } catch (error) {
    failure = error;
    throw error;
  } finally {
    if (running.stopping) await new Promise(() => {}); // the signal handler is cleaning up and exits
    if (browser) await browser.close();
    // Before the data folder is removed: the logs, when there was a server error or the run failed.
    if (failure || exitCode !== 0 || logs.serverErrors().length) {
      logs.collect({ kind: failure || exitCode !== 0 ? 'run-failed' : 'run-finished', detail: failure ? `the test stopped: ${String(failure.message).split('\n')[0]}` : `${instances} finding(s)${logs.serverErrors().length ? `, ${logs.serverErrors().length} server error(s)` : ''}` });
    }
    await App.stop({ ...app, keep: KEEP });
    if (KEEP) console.log(`Data folder kept: ${app.data}`);
  }
  process.exit(exitCode);
})().catch((error) => { console.error(error); process.exit(2); });
