// Keep's own page script. A file of its own, because the Content Security Policy
// allows no inline script. Everything works without it; it only helps.
//
//  - Ticking transactions (Spending, an account's page) updates the bulk bar's
//    count and its button, marks the ticked rows, and the box in the heading
//    ticks or clears every row on the page. With none ticked, the bar keeps
//    its own words (data-bulk-none), never "0 selected", and counts "3 ticked"
//    (Keep 0.3, WM24).
//  - A split's lines (Keep 0.2): the sum under them follows what you type,
//    "Left to split", "Short by" or "Over by", in the install's currency and
//    its number of decimals, as the page gives them (data-currency-symbol and
//    data-currency-digits; Keep 0.3).
//
// It never sets an inline style: it changes attributes, classes and text only.

function bulk(table) {
    const form = table.getAttribute('data-bulk-table');
    const bar = form ? document.getElementById(form) : null;

    if (!bar) {
        return;
    }

    const count = bar.querySelector('[data-bulk-count]');
    const apply = bar.querySelector('[data-bulk-apply]');
    const boxes = Array.from(table.querySelectorAll('tbody input[type="checkbox"]'));
    const all = table.querySelector('thead input[type="checkbox"]');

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
    }

    boxes.forEach((box) => box.addEventListener('change', update));

    if (all) {
        all.hidden = false;
        all.addEventListener('change', () => {
            boxes.forEach((box) => {
                box.checked = all.checked;
            });
            update();
        });
    }

    update();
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

document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-bulk-table]').forEach(bulk);
    document.querySelectorAll('[data-split]').forEach(split);
});
