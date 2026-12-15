// Screenshots of Keep's screens with the sample household, for a look by eye
// (the README's framed screenshots are made separately, see scripts/README.md): a throwaway install as the browser test makes
// one (app.cjs), set up, signed in, the sample loaded, then each page at each width.
//
//   node tests/browser/shots.cjs --out=<folder> [--widths=1280,390] [--theme=glacier] [--mode=light]
//       [--pages=budget,bills]   only these (names below)
//
// It needs what the browser test needs (see accessibility.cjs). Nothing is downloaded.

'use strict';

const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('playwright');
const App = require('./app.cjs');

const argv = process.argv.slice(2);
const opt = (name, fallback) => { const a = argv.find((x) => x.startsWith(`--${name}=`)); return a ? a.slice(name.length + 3) : fallback; };
const OUT = path.resolve(opt('out', 'shots'));
const WIDTHS = opt('widths', '1280,390').split(',').map(Number);
const THEME = opt('theme', 'glacier');
const MODE = opt('mode', 'light');
const ONLY = opt('pages', '') ? opt('pages', '').split(',') : null;
const OWNER = { name: 'Dana Moreno', email: 'owner@example.test', password: App.password() };

async function submit(page, label, fields = {}) {
  for (const [name, value] of Object.entries(fields)) await page.locator(`main [name="${name}"]`).first().fill(value);
  await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.locator('main button[type="submit"]', { hasText: label }).first().click()]);
}

(async () => {
  const app = await App.start({ count: 1, port: Number(opt('port', '48290')) });
  const browser = await chromium.launch(process.env.ANVIL_CHROME ? { executablePath: process.env.ANVIL_CHROME } : { channel: 'chrome' });
  try {
    const base = app.servers[0].base;
    const context = await browser.newContext({ baseURL: base, viewport: { width: 1280, height: 900 }, reducedMotion: 'reduce' });
    await context.addCookies([{ name: 'anvil_palette', value: THEME, url: base }, { name: 'anvil_theme', value: MODE, url: base }]);
    const page = await context.newPage();
    await page.emulateMedia({ colorScheme: MODE });

    await page.goto('/install');
    await submit(page, 'Continue', { code: fs.readFileSync(path.join(app.data, 'setup-code.txt'), 'utf8').trim() });
    await submit(page, 'Continue');
    await submit(page, 'Continue', { name: OWNER.name, email: OWNER.email, password: OWNER.password, password_confirmation: OWNER.password });
    await submit(page, 'Continue', { name: 'Moreno household' });
    await submit(page, 'Continue');
    await submit(page, 'Finish setup');
    await page.goto('/login');
    await submit(page, 'Sign in', { email: OWNER.email, password: OWNER.password });

    const shoot = async (name, url) => {
      if (ONLY && !ONLY.some((o) => name.startsWith(o))) return;
      for (const width of WIDTHS) {
        await page.setViewportSize({ width, height: 900 });
        await page.goto(url, { waitUntil: 'load' });
        await page.evaluate(() => document.fonts.ready);
        fs.mkdirSync(OUT, { recursive: true });
        await page.screenshot({ path: path.join(OUT, `${name}-${width}.png`), fullPage: true });
      }
    };

    await shoot('home-first-run', '/');
    await shoot('budget-empty', '/budget');
    await shoot('bills-empty', '/budget/bills');
    await shoot('rules-empty', '/spending/rules');
    await page.goto('/');
    await submit(page, 'Look around with sample data');
    const ids = JSON.parse(App.helper(app.env, ['ids']));

    await shoot('home', '/');
    await shoot('budget', '/budget?month=2026-10');
    await shoot('budget-setup', '/budget/setup?month=2026-11');
    await shoot('budget-category', `/budget/categories/${ids.travel}?month=2026-10`);
    await shoot('bills', '/budget/bills?month=2026-10');
    await shoot('bills-list', '/budget/bills?month=2026-10&view=list');
    await shoot('recurring', '/budget/bills/repeats');
    await shoot('subscriptions', '/spending/subscriptions');
    await shoot('rules', '/spending/rules');
    await shoot('rule-form', `/spending/rules/${ids.rule}/edit`);
    await shoot('transaction-split', `/transactions/${ids.costco}`);
    await shoot('transaction-rebalance', `/transactions/${ids.costco}/rebalance?amount=231.58&direction=out`);
    await shoot('spending', '/spending?month=2026-10');
    await shoot('spending-no-results', '/spending?month=2026-09&q=zoo');
    await shoot('sample-remove', '/sample/remove');
    App.helper(app.env, ['budget-mode', 'envelope']);
    await shoot('budget-envelope', '/budget?month=2026-10');
    console.log(`Screenshots in ${OUT}`);
  } finally {
    await browser.close();
    await App.stop(app);
  }
})().catch((error) => { console.error(error); process.exit(1); });
