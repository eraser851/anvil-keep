// Keep's own page script. A file of its own, because the Content Security Policy
// allows no inline script. Everything works without it; it only helps.
//
//  - Ticking transactions (Spending, an account's page) updates the bulk bar's
//    count and its button, marks the ticked rows, and the box in the heading
//    ticks or clears every row on the page. With none ticked, the bar keeps
//    its own words (data-bulk-none), never "0 selected", and counts "3 ticked"
//    (Keep 0.3, WM24). While none is ticked, one quiet line stands in the
//    bar's place; while some are, the bar is fixed to the bottom of the window
//    and the count is said once the ticking pauses.
//  - A table folded under a chart opens when the chart's link to it is followed
//    (data-opens-for), and what is folded prints open.
//  - A split's lines (Keep 0.2): the sum under them follows what you type,
//    "Left to split", "Short by" or "Over by", in the install's currency and
//    its number of decimals, as the page gives them (data-currency-symbol and
//    data-currency-digits; Keep 0.3).
//  - Choosing a sale's lots (Keep 0.5): "Chosen: 18.000000 of 20.000000" follows
//    what you type, exactly, at the security's decimal places (data-pick-scale),
//    and is marked while it is off. The server checks it again.
//  - An account's kind (Keep 0.5): choosing Retirement ticks "Tax-advantaged";
//    choosing a kind that is not an investment kind clears it. You can change
//    it after.
//
// It never sets an inline style: it changes attributes, classes and text only.

function bulk(table) {
    const form = table.getAttribute('data-bulk-table');
    const bar = form ? document.getElementById(form) : null;

    if (!bar) {
        return;
    }

    const hint = document.querySelector(`[data-bulk-hint="${form}"]`);
    const said = document.querySelector(`[data-bulk-said="${form}"]`);
    const fold = bar.querySelector('[data-bulk-fold]');
    const clear = bar.querySelector('[data-bulk-clear]');
    const count = bar.querySelector('[data-bulk-count]');
    const apply = bar.querySelector('[data-bulk-apply]');
    const boxes = Array.from(table.querySelectorAll('tbody input[type="checkbox"]'));
    const all = table.querySelector('thead input[type="checkbox"]');
    // An answer that says what was wrong stays in sight, open above the table, until something is ticked.
    let refused = bar.querySelector('.error') !== null;
    let before = null;
    let saying = 0;

    // The bar comes, goes, or stays, with the count.
    function place(ticked) {
        refused = refused && ticked === 0;
        bar.classList.toggle('is-raised', ticked > 0);
        bar.hidden = ticked === 0 && !refused;

        if (hint) {
            hint.hidden = refused;
        }

        if (said && before !== null && before !== ticked) {
            clearTimeout(saying);
            saying = setTimeout(() => {
                said.textContent = ticked === 0 ? 'None ticked' : `${ticked} ticked`;
            }, 500);
        }

        before = ticked;
    }

    // Only a narrow or low window folds the fields (keep.css); elsewhere the class changes nothing.
    function setFold(folded) {
        bar.classList.toggle('is-folded', folded);
        fold?.setAttribute('aria-expanded', String(!folded));
    }

    function update() {
        let ticked = 0;

        boxes.forEach((box) => {
            const row = box.closest('tr');

            if (box.checked) {
                ticked++;
            }

            if (row) {
                row.classList.toggle('is-selected', box.checked);
            }
        });

        if (count) {
            count.textContent = ticked === 0 ? count.getAttribute('data-bulk-none') : `${ticked} ticked`;
        }

        if (apply) {
            apply.textContent = ticked === 0 ? apply.getAttribute('data-bulk-none') : `Apply to ${ticked}`;
        }

        if (all) {
            all.checked = ticked > 0 && ticked === boxes.length;
            all.indeterminate = ticked > 0 && ticked < boxes.length;
        }

        place(ticked);
    }

    boxes.forEach((box) => box.addEventListener('change', () => {
        update();
        // A row near the bottom of the window, now under the bar, moves just clear of it.
        box.scrollIntoView({ block: 'nearest' });
    }));

    fold?.addEventListener('click', () => setFold(!bar.classList.contains('is-folded')));

    clear?.addEventListener('click', (event) => {
        const last = boxes.findLast((box) => box.checked) ?? boxes[0];

        event.preventDefault();
        bar.reset();
        boxes.forEach((box) => {
            box.checked = false;
        });
        update();
        // The bar the link was in is gone: back to the last row that was ticked.
        last?.focus();
    });

    if (all) {
        all.hidden = false;
        all.addEventListener('change', () => {
            boxes.forEach((box) => {
                box.checked = all.checked;
            });
            update();
        });
    }

    setFold(!refused);
    update();
    // Going back to the page, the browser may put the ticks back after this has run.
    window.addEventListener('pageshow', update);
}

// A folded table that a link on the page leads to: the link's target is its heading, and following
// it opens the table too. Without this the heading is still reached, with the fold right under it.
function opensFor(details) {
    const target = `#${details.dataset.opensFor}`;
    const open = () => { details.open = true; };
    const follow = () => {
        if (window.location.hash === target) {
            open();
        }
    };

    document.querySelectorAll(`a[href="${target}"]`).forEach((link) => link.addEventListener('click', open));
    window.addEventListener('hashchange', follow);
    follow();
}

// What is folded prints open. keep.css does it where the browser can; this is for one that can't.
function printsOpen() {
    let opened = [];

    window.addEventListener('beforeprint', () => {
        opened = Array.from(document.querySelectorAll('.due-more:not([open]), .todo-more > details:not([open])'));
        opened.forEach((details) => { details.open = true; });
    });
    window.addEventListener('afterprint', () => {
        opened.forEach((details) => { details.open = false; });
        opened = [];
    });
}

// An amount typed in a split line in the currency's smallest unit: with two
// decimals "1,234.5" is 123450. Null when it can't be read.
function cents(text, symbol, digits) {
    let clean = String(text).replace(/−/g, '-');

    if (symbol !== '') {
        clean = clean.split(symbol).join('');
    }

    clean = clean.replace(/[,\s]/g, '');

    if (clean === '') {
        return 0;
    }

    const match = new RegExp(`^(-?)(\\d*)(?:\\.(\\d{0,${digits}}))?$`).exec(clean);

    if (!match || (match[2] === '' && (match[3] === undefined || match[3] === ''))) {
        return null;
    }

    const value = parseInt(match[2] || '0', 10) * 10 ** digits + parseInt((match[3] || '').padEnd(digits, '0') || '0', 10);

    return match[1] === '-' ? -value : value;
}

// An amount as the page writes one: the currency's symbol (or code), then
// the whole part with commas, then its decimals, if it has any.
function money(value, symbol, digits) {
    const abs = Math.abs(value);
    const unit = 10 ** digits;
    const whole = Math.floor(abs / unit).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ',');

    return digits === 0 ? `${symbol}${whole}` : `${symbol}${whole}.${String(abs % unit).padStart(digits, '0')}`;
}

function split(fieldset) {
    const sum = fieldset.querySelector('[data-split-sum]');

    if (!sum) {
        return;
    }

    const symbol = sum.getAttribute('data-currency-symbol') || '';
    const digits = parseInt(sum.getAttribute('data-currency-digits') || '2', 10);
    const total = cents(sum.getAttribute('data-total'), symbol.trim(), digits);
    const lines = sum.querySelector('[data-split-lines]');
    const left = sum.querySelector('[data-split-left]');
    const inputs = Array.from(fieldset.querySelectorAll('[data-split-amount]'));

    function update() {
        let added = 0;

        for (const input of inputs) {
            const value = cents(input.value, symbol.trim(), digits);

            if (value === null) {
                return;
            }

            added += value;
        }

        const difference = total - added;
        lines.textContent = money(added, symbol, digits);
        left.textContent = '';

        if (difference === 0) {
            left.append('Left to split: ');
            const strong = document.createElement('strong');
            strong.textContent = money(0, symbol, digits);
            left.append(strong);
        } else {
            const note = document.createElement('span');
            note.className = 'left-over';
            note.textContent = `${difference > 0 ? 'Short' : 'Over'} by ${money(difference, symbol, digits)}`;
            left.append(note);
        }
    }

    inputs.forEach((input) => input.addEventListener('input', update));
}

// A quantity typed as plain digits, as a whole number of its smallest unit
// (BigInt, so 18 decimal places stay exact); null when it can't be read.
function units(text, scale) {
    const clean = text.replace(/[,\s]/g, '');

    if (clean === '') {
        return 0n;
    }

    const match = /^(\d*)(?:\.(\d*))?$/.exec(clean);

    if (match === null || (match[1] === '' && (match[2] ?? '') === '') || (match[2] ?? '').length > scale) {
        return null;
    }

    return BigInt((match[1] || '0') + (match[2] ?? '').padEnd(scale, '0'));
}

function plain(value, scale) {
    const digits = value.toString().padStart(scale + 1, '0');

    return scale === 0 ? digits : `${digits.slice(0, -scale)}.${digits.slice(-scale)}`;
}

function picks(total) {
    const scale = Number.parseInt(total.dataset.pickScale ?? '', 10);
    const form = total.closest('form');

    if (! Number.isInteger(scale) || form === null) {
        return;
    }

    const inputs = Array.from(form.querySelectorAll('[data-pick-lot]'));
    const of = units(total.dataset.pickOf ?? '', scale);

    function update() {
        let sum = 0n;

        for (const input of inputs) {
            const value = units(input.value, scale);

            if (value === null) {
                total.textContent = 'A quantity can\'t be read: use digits and one decimal point.';
                total.classList.add('is-off');

                return;
            }

            sum += value;
        }

        total.textContent = of === null ? `Chosen: ${plain(sum, scale)}` : `Chosen: ${plain(sum, scale)} of ${plain(of, scale)}`;
        total.classList.toggle('is-off', of !== null && sum !== of);
    }

    inputs.forEach((input) => input.addEventListener('input', update));
    update();
}

function taxTick(box) {
    const kind = box.form?.querySelector('select[name="kind"]');

    if (! kind) {
        return;
    }

    kind.addEventListener('change', () => {
        const option = kind.selectedOptions[0];
        const investment = option?.parentElement?.getAttribute('label') === 'Investments';
        box.checked = investment && option.hasAttribute('data-tax-default');
    });
}

/*
 * After a wrong passphrase (Keep 0.7): the line that says how long to wait says when it is over. The server
 * keeps the time, whatever this says.
 */
function waits(line) {
    const seconds = Number(line.dataset.wait);

    if (seconds > 0) {
        setTimeout(() => { line.textContent = 'You can try again now.'; }, seconds * 1000);
    }
}

/* The recovery key's sheet: a button that prints it, where there is a script to do it. */
function prints(button) {
    button.hidden = false;
    button.addEventListener('click', () => window.print());
}

document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-wait]').forEach(waits);
    document.querySelectorAll('[data-print]').forEach(prints);
    document.querySelectorAll('[data-bulk-table]').forEach(bulk);
    document.querySelectorAll('[data-opens-for]').forEach(opensFor);
    printsOpen();
    document.querySelectorAll('[data-split]').forEach(split);
    document.querySelectorAll('[data-pick-total]').forEach(picks);
    document.querySelectorAll('[data-tax-tick]').forEach(taxTick);
});
