/**
 * Arrow-key navigation through the items of a saved invoice before «تعديل» is pressed.
 *
 * While an invoice is only shown, its fields sit in a disabled <fieldset data-invoice-lock>, so the
 * grid inputs cannot take focus. The item rows (sales: tr[data-invoice-row], purchases: tr[data-cart-key])
 * take focus instead: ArrowDown / ArrowUp move row by row, Home / End jump to the first / last item,
 * and clicking a row selects it. The row keeps clear of the table's sticky header and entry row.
 */
const LOCK = 'fieldset[data-invoice-lock]';
const ROW = 'tr[data-invoice-row], tr[data-cart-key]';
const KEYS = ['ArrowDown', 'ArrowUp', 'Home', 'End'];

function lockedFieldset() {
    return [...document.querySelectorAll(LOCK)].find((fieldset) => fieldset.disabled && rowsIn(fieldset).length > 0) ?? null;
}

function rowsIn(fieldset) {
    return [...fieldset.querySelectorAll(ROW)].filter((row) => row.getClientRects().length > 0);
}

/** Scrolls the row into view between the table's sticky header and its sticky entry row. */
function revealInvoiceRow(row) {
    const scroller = row.closest('.app-table-scroll, .overflow-auto, .overflow-y-auto');
    if (!scroller) {
        row.scrollIntoView({ block: 'nearest' });
        return;
    }

    const table = row.closest('table');
    const headerHeight = table?.tHead?.getBoundingClientRect().height ?? 0;
    const footerHeight = table?.tFoot?.getBoundingClientRect().height ?? 0;
    const view = scroller.getBoundingClientRect();
    const box = row.getBoundingClientRect();
    const top = view.top + headerHeight;
    const bottom = view.bottom - footerHeight;

    if (box.top < top) {
        scroller.scrollTop -= top - box.top;
    } else if (box.bottom > bottom) {
        scroller.scrollTop += box.bottom - bottom;
    }
}

window.revealInvoiceRow = revealInvoiceRow;

function focusRow(row) {
    if (!row) return;
    if (!row.hasAttribute('tabindex')) row.setAttribute('tabindex', '-1');
    row.focus({ preventScroll: true });
    revealInvoiceRow(row);
}

document.addEventListener('keydown', (event) => {
    if (!KEYS.includes(event.key) || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;

    const fieldset = lockedFieldset();
    if (!fieldset) return;

    const target = event.target instanceof Element ? event.target : null;
    const onBody = !target || target === document.body || target === document.documentElement;
    if (!onBody && !fieldset.contains(target)) return;
    if (target?.closest('[role="dialog"], [role="listbox"], [role="menu"]')) return;
    if (target?.matches('input:not([disabled]), textarea:not([disabled]), select:not([disabled]), [contenteditable="true"]')) return;

    const rows = rowsIn(fieldset);
    if (!rows.length) return;

    const current = target?.closest(ROW);
    const index = current ? rows.indexOf(current) : -1;
    const destination = {
        ArrowDown: rows[index < 0 ? 0 : Math.min(rows.length - 1, index + 1)],
        ArrowUp: rows[index < 0 ? rows.length - 1 : Math.max(0, index - 1)],
        Home: rows[0],
        End: rows[rows.length - 1],
    }[event.key];

    event.preventDefault();
    event.stopPropagation();
    focusRow(destination);
}, true);

document.addEventListener('click', (event) => {
    const row = event.target instanceof Element ? event.target.closest(ROW) : null;
    const fieldset = row?.closest(LOCK);
    if (!row || !fieldset?.disabled) return;
    if (event.target.closest('a[href], button:not([disabled])')) return;

    focusRow(row);
});
