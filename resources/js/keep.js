// Keep's own page script. A file of its own, because the Content Security Policy
// allows no inline script. Everything works without it; it only helps.
//
//  - Ticking transactions (Spending, an account's page) updates the bulk bar's
//    count and its button, marks the ticked rows, and the box in the heading
//    ticks or clears every row on the page.
//  - A split's lines (Keep 0.2): the sum under them follows what you type,
//    "Left to split", "Short by" or "Over by", in whole cents.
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
            count.textContent = ticked === 1 ? '1 selected' : `${ticked} selected`;
        }

        if (apply) {
            apply.textContent = `Apply to ${ticked}`;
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

// An amount typed in a split line as whole cents: "1,234.5" is 123450. Null when it can't be read.
function cents(text) {
    const clean = String(text).replace(/[$,\s]/g, '').replace(/−/g, '-');

    if (clean === '') {
        return 0;
    }

    const match = /^(-?)(\d*)(?:\.(\d{0,2}))?$/.exec(clean);

    if (!match || (match[2] === '' && (match[3] === undefined || match[3] === ''))) {
        return null;
    }

    const value = parseInt(match[2] || '0', 10) * 100 + parseInt((match[3] || '').padEnd(2, '0') || '0', 10);

    return match[1] === '-' ? -value : value;
}

function money(value) {
    const abs = Math.abs(value);
    const whole = Math.floor(abs / 100).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ',');

    return `$${whole}.${String(abs % 100).padStart(2, '0')}`;
}

function split(fieldset) {
    const sum = fieldset.querySelector('[data-split-sum]');

    if (!sum) {
        return;
    }

    const total = cents(sum.getAttribute('data-total'));
    const lines = sum.querySelector('[data-split-lines]');
    const left = sum.querySelector('[data-split-left]');
    const inputs = Array.from(fieldset.querySelectorAll('[data-split-amount]'));

    function update() {
        let added = 0;

        for (const input of inputs) {
            const value = cents(input.value);

            if (value === null) {
                return;
            }

            added += value;
        }

        const difference = total - added;
        lines.textContent = money(added);
        left.textContent = '';

        if (difference === 0) {
            left.append('Left to split: ');
            const strong = document.createElement('strong');
            strong.textContent = '$0.00';
            left.append(strong);
        } else {
            const note = document.createElement('span');
            note.className = 'left-over';
            note.textContent = `${difference > 0 ? 'Short' : 'Over'} by ${money(difference)}`;
            left.append(note);
        }
    }

    inputs.forEach((input) => input.addEventListener('input', update));
}

document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-bulk-table]').forEach(bulk);
    document.querySelectorAll('[data-split]').forEach(split);
});
