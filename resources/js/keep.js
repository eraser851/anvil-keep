// Keep's own page script. A file of its own, because the Content Security Policy
// allows no inline script. Everything works without it; it only helps.
//
//  - Ticking transactions (Spending, an account's page) updates the bulk bar's
//    count and its button, marks the ticked rows, and the box in the heading
//    ticks or clears every row on the page.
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

document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-bulk-table]').forEach(bulk);
});
