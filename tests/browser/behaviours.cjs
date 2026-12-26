// What a person does with a few of Keep's pages, for the browser test (accessibility.cjs calls
// these once, from its first worker): not how a page looks but that it does what it should, with
// the page script and, in a second browser context, without it.
//
//   tickedBar     the bar for ticked transactions on Spending: it comes with the first tick at the
//                 bottom of the window without moving the rows, counts, applies, says what was
//                 wrong, and goes with the last tick; nothing that takes the focus is under it;
//                 with no script it is open above the table and works
//   foldedTables  the debt schedule's folds: the chart's link reaches the table and opens it, the
//                 folds open by hand with no script, and everything folded is there on paper
//   phoneLists    a list on a phone leads with the amount: at the top right, level with the row's name,
//                 over nothing, its column's name under it, and still read in its own place in the row;
//                 a ticked row keeps one tint under the pointer
//
// Each returns a list of sentences, one for each thing that is not so; an empty list is a pass.

'use strict';

const WIDTHS = [1280, 768, 390];

/** A second, signed-in page of the same session in which no script runs. */
async function withoutScripts(page, work) {
  const context = page.context();
  const quiet = await context.browser().newContext({
    baseURL: new URL(page.url()).origin, javaScriptEnabled: false, reducedMotion: 'reduce',
    viewport: { width: 1280, height: 900 }, storageState: await context.storageState(),
  });
  try {
    await work(await quiet.newPage());
  } finally {
    await quiet.close();
  }
}

const load = (page) => page.waitForNavigation({ waitUntil: 'load' });

/** `memo` is what it types: a text the rows don't have yet, or nothing would change. */
async function tickedBar(page, url, memo) {
  const wrong = [];
  const sure = (ok, what) => { if (!ok) wrong.push(what); };
  const bar = page.locator('form.bulk-bar');
  const hint = page.locator('[data-bulk-hint]');
  const boxes = page.locator('table[data-bulk-table] tbody input[type="checkbox"]');
  const count = page.locator('[data-bulk-count]');
  const said = page.locator('[data-bulk-said]');
  const all = page.locator('table[data-bulk-table] thead input[type="checkbox"]');
  const top = (locator) => locator.evaluate((el) => el.getBoundingClientRect().top);

  for (const width of WIDTHS) {
    const at = `at ${width} px`;
    await page.setViewportSize({ width, height: 900 });
    await page.goto(url, { waitUntil: 'load' });
    sure(await bar.isHidden() && await hint.isVisible(), `${at}: with nothing ticked the page shows the quiet line and not the bar`);

    await boxes.nth(1).evaluate((el) => el.scrollIntoView({ block: 'center' }));
    const before = await top(boxes.nth(2));
    await boxes.nth(0).check();
    sure(await bar.isVisible() && await count.textContent() === '1 ticked', `${at}: the first tick brings the bar, saying "1 ticked"`);
    sure(await top(boxes.nth(2)) === before, `${at}: the rows stay where they are when the bar comes`);
    await boxes.nth(1).check();
    await boxes.nth(2).check();
    sure(await count.textContent() === '3 ticked', `${at}: three ticked, "3 ticked"`);
    const box = await bar.evaluate((el) => { const r = el.getBoundingClientRect(); return { fixed: getComputedStyle(el).position, bottom: r.bottom, share: r.height / window.innerHeight }; });
    sure(box.fixed === 'fixed' && Math.abs(box.bottom - 900) < 1, `${at}: the bar stands at the bottom of the window`);
    sure(box.share <= 0.4, `${at}: the bar leaves room to tick (it takes ${Math.round(box.share * 100)}% of the height)`);
    await page.waitForFunction(() => document.querySelector('[data-bulk-said]').textContent === '3 ticked', null, { timeout: 5000 }).catch(() => {});
    sure(await said.textContent() === '3 ticked', `${at}: the count is said once ticking pauses`);

    // Through the list by keyboard, from the first box: whatever takes the focus is clear of the bar.
    await boxes.nth(0).focus();
    const under = [];
    for (let i = 0; i < 130; i++) {
      await page.keyboard.press('Tab');
      const hidden = await page.evaluate(() => {
        const el = document.activeElement;
        const b = document.querySelector('form.bulk-bar');
        if (!el || el === document.body || b.contains(el)) return null;
        const r = el.getBoundingClientRect();
        const c = b.getBoundingClientRect();
        return r.height > 0 && r.right > c.left && r.bottom > c.top + 1 ? `${el.tagName.toLowerCase()} "${(el.getAttribute('aria-label') || el.textContent).trim().slice(0, 40)}"` : '';
      });
      if (hidden === null) break;
      if (hidden !== '') under.push(hidden);
    }
    sure(under.length === 0, `${at}: nothing that takes the focus is under the bar (${under.slice(0, 3).join('; ')})`);

    // The fields: there at once on a wide window, behind their button on a narrow one, and the
    // window is never covered.
    const fold = bar.locator('[data-bulk-fold]');
    const field = bar.locator('input[name="memo"]');
    if (width > 1050) {
      sure(await field.isVisible() && await fold.isHidden(), `${at}: the fields are there without a press`);
    } else {
      sure(await field.isHidden() && await fold.getAttribute('aria-expanded') === 'false', `${at}: the fields start folded`);
      await fold.press('Enter');
      sure(await field.isVisible() && await fold.getAttribute('aria-expanded') === 'true', `${at}: the button opens the fields`);
      const share = await bar.evaluate((el) => el.getBoundingClientRect().height / window.innerHeight);
      sure(share <= 0.601, `${at}: with its fields the bar takes at most 60% of the height (${Math.round(share * 100)}%)`);
    }

    // Every row, then none (up to 1000 px the list has no heading, so no box there: each row is cleared).
    if (await all.isVisible()) {
      await all.check();
      sure(await count.textContent() === `${await boxes.count()} ticked`, `${at}: the box in the heading ticks and counts every row`);
      await all.uncheck();
    } else {
      sure(width <= 1000, `${at}: the heading has a box for every row`);
      for (const i of [0, 1, 2]) await boxes.nth(i).uncheck();
    }
    sure(await bar.isHidden() && await hint.isVisible(), `${at}: the last tick cleared, the bar goes`);
    await boxes.nth(1).check();
    await boxes.nth(1).uncheck();
    sure(await bar.isHidden(), `${at}: one ticked and cleared again, the bar goes`);

    // Clear selection: no row ticked, and the focus is back in the list.
    await boxes.nth(1).check();
    await bar.locator('[data-bulk-clear]').click();
    sure(await bar.isHidden() && await boxes.nth(1).evaluate((el) => !el.checked && el === document.activeElement), `${at}: "Clear selection" clears the ticks and goes back to the row`);
  }

  // Sent with nothing chosen: the page comes back with the ticks, the bar and why.
  await page.setViewportSize({ width: 1280, height: 900 });
  await page.goto(url, { waitUntil: 'load' });
  await boxes.nth(0).check();
  await boxes.nth(1).check();
  await Promise.all([load(page), bar.locator('[data-bulk-apply]').click()]);
  sure(await bar.isVisible() && await count.textContent() === '2 ticked' && await bar.locator('.error').isVisible(), 'sent with nothing chosen: the bar is back with the two ticks and the reason');

  // Applied: the memo is on both rows, nothing is ticked, and the bar is gone.
  await bar.locator('input[name="memo"]').fill(memo);
  await Promise.all([load(page), bar.locator('[data-bulk-apply]').click()]);
  sure(/Set the memo on 2 transactions\./.test(await page.locator('main').innerText()), 'applied: the page says the memo was set on 2 transactions');
  sure(await page.locator('table[data-bulk-table] .memo', { hasText: memo }).count() === 2, 'applied: both rows show the memo');
  sure(await bar.isHidden() && await hint.isVisible() && await page.locator('table[data-bulk-table] tbody input:checked').count() === 0, 'applied: nothing is ticked and the bar is gone');

  // Away with two ticked and back again: the bar agrees with the ticks, whichever the browser keeps.
  await boxes.nth(0).check();
  await boxes.nth(1).check();
  await page.goto('/accounts', { waitUntil: 'load' });
  await page.goBack({ waitUntil: 'load' });
  const kept = await page.locator('table[data-bulk-table] tbody input:checked').count();
  sure(kept === 0 ? await bar.isHidden() : await bar.isVisible() && await count.textContent() === `${kept} ticked`, `back on the page: the bar agrees with the ${kept} ticked`);

  // On paper there is neither the bar nor its line.
  if (kept === 0) await boxes.nth(0).check();
  await page.emulateMedia({ media: 'print' });
  sure(await bar.isHidden() && await hint.isHidden(), 'on paper: no bar');
  await page.emulateMedia({ media: null });

  await withoutScripts(page, async (quiet) => {
    await quiet.goto(url, { waitUntil: 'load' });
    const form = quiet.locator('form.bulk-bar');
    const table = quiet.locator('table[data-bulk-table]');
    const [b, t] = [await form.boundingBox(), await table.boundingBox()];
    sure(b !== null && t !== null && b.y + b.height <= t.y, 'no script: the bar is open above the table');
    sure(await quiet.locator('[data-bulk-hint]').isHidden() && await form.locator('input[name="memo"]').isVisible() && await form.locator('[data-bulk-fold]').isHidden(), 'no script: its fields are there, with nothing that needs a script');
    await table.locator('tbody input[type="checkbox"]').nth(2).check();
    await form.locator('input[name="memo"]').fill(`${memo}, with no script`);
    await Promise.all([load(quiet), form.locator('[data-bulk-apply]').click()]);
    sure(/Set the memo on 1 transaction\./.test(await quiet.locator('main').innerText()), 'no script: the bar applies');
  });

  return wrong;
}

async function foldedTables(page, url) {
  const wrong = [];
  const sure = (ok, what) => { if (!ok) wrong.push(what); };
  const link = (pg) => pg.locator('a[href="#owed-table"]');
  const owed = (pg) => pg.locator('details[data-opens-for="owed-table"]');
  const inView = (pg) => pg.evaluate(() => { const r = document.getElementById('owed-table').getBoundingClientRect(); return r.top >= 0 && r.bottom <= window.innerHeight; });
  /** The rows in folded tables that take up no room, as they would on paper (the browser lays a fold's inside out a moment after the style that opens it). */
  const lost = async (pg) => {
    await pg.emulateMedia({ media: 'print' });
    const count = () => pg.locator('.due-more tr').evaluateAll((all) => all.filter((r) => !r.checkVisibility({ contentVisibilityAuto: true }) || r.getBoundingClientRect().height === 0).length);
    let rows = await count();
    for (let i = 0; rows > 0 && i < 20; i++) {
      await pg.waitForTimeout(100);
      rows = await count();
    }
    await pg.emulateMedia({ media: null });
    return rows;
  };

  await page.setViewportSize({ width: 1280, height: 900 });
  await page.goto(url, { waitUntil: 'load' });
  sure(await page.locator('details.due-more').count() === 2 && await page.locator('details.due-more[open]').count() === 0, 'the owed table and the months after the twelfth start closed');
  sure(await lost(page) === 0, 'on paper every folded row is there');
  await link(page).click();
  sure(await owed(page).evaluate((el) => el.open) && await owed(page).locator('tbody tr').first().isVisible(), 'the chart\'s link opens the table');
  sure(await inView(page), 'the chart\'s link goes to the table');
  await page.goto('about:blank');
  await page.goto(`${url}#owed-table`, { waitUntil: 'load' });
  sure(await owed(page).evaluate((el) => el.open), 'an address that names the table opens it');

  await withoutScripts(page, async (quiet) => {
    await quiet.goto(url, { waitUntil: 'load' });
    sure(await lost(quiet) === 0, 'no script: on paper every folded row is there');
    await link(quiet).click();
    sure(await inView(quiet), 'no script: the chart\'s link goes to the table\'s heading');
    await quiet.keyboard.press('Tab');
    await quiet.keyboard.press('Enter');
    sure(await owed(quiet).locator('tbody tr').first().isVisible(), 'no script: the next stop after the link opens the table');
  });

  return wrong;
}

/** `lists` are pages whose lists stack on a phone; `ticked` is a page with a list that has a ticked row in it. */
async function phoneLists(page, lists, ticked) {
  const wrong = [];
  const sure = (ok, what) => { if (!ok) wrong.push(what); };

  for (const width of [768, 390]) {
    await page.setViewportSize({ width, height: 900 });
    for (const url of lists) {
      await page.goto(url, { waitUntil: 'load' });
      const rows = await page.locator('main td.main-amount').evaluateAll((cells) => cells.filter((cell) => cell.checkVisibility()).map((cell) => {
        const row = cell.parentElement;
        const at = (el) => el.getBoundingClientRect();
        const text = (el) => at(el).top + parseFloat(getComputedStyle(el).paddingTop);
        const shown = [...row.children].filter((el) => el !== cell && el.checkVisibility() && at(el).width > 1);
        const name = shown.filter((el) => !el.matches('.col-tick, .col-select')).sort((a, b) => at(a).top - at(b).top)[0];
        const [a, r] = [at(cell), at(row)];
        return {
          words: row.innerText.replace(/\s+/g, ' ').slice(0, 50),
          right: Math.abs(a.right - r.right) < 2,
          level: Math.abs(text(cell) - text(name)) < 6,
          clear: shown.every((el) => at(el).right <= a.left + 0.5 || at(el).left >= a.right - 0.5 || at(el).top >= a.bottom - 0.5 || at(el).bottom <= a.top + 0.5),
          named: !cell.hasAttribute('data-label') || getComputedStyle(cell, '::before').content === JSON.stringify(cell.getAttribute('data-label')),
        };
      }));
      const at = `${url} at ${width} px`;
      sure(rows.length > 0, `${at}: there are rows with a main amount`);
      for (const [key, what] of [['right', 'at the right'], ['level', 'level with the name'], ['clear', 'over nothing else'], ['named', "given its column's name"]]) {
        const not = rows.filter((row) => !row[key]);
        sure(not.length === 0, `${at}: the amount is ${what} (not so in ${not.length} of ${rows.length}: ${not[0]?.words})`);
      }
    }
  }

  // The row's colour and its cells', before the pointer is on it and after.
  for (const width of WIDTHS) {
    await page.setViewportSize({ width, height: 900 });
    for (const url of [lists[0], ticked]) {
      await page.goto(url, { waitUntil: 'load' });
      if (url === lists[0]) await page.locator('table[data-bulk-table] tbody input[type="checkbox"]').nth(2).check();
      const row = page.locator('main tr:is(.is-selected, .is-ticked)').first();
      const tints = () => row.evaluate((el) => [el, ...el.children].map((one) => getComputedStyle(one).backgroundColor).join(' '));
      await row.evaluate((el) => el.scrollIntoView({ block: 'center' }));
      await page.mouse.move(1, 1);
      const before = await tints();
      await row.hover({ position: { x: 60, y: 8 } });
      sure(await tints() === before, `${url} at ${width} px: a ticked row keeps its tint under the pointer`);
    }
  }
  await page.mouse.move(1, 1);

  return wrong;
}

module.exports = { tickedBar, foldedTables, phoneLists };
