/*
 * RENCILLE Inventory - Change price conveniences (docs/PLAN.md M7 and Section 4.1). The form works without this
 * file ("Preview" asks the server) and the server checks everything again on save. Adds: "Before and after"
 * updated while typing — the new prices, their difference, the new profit per unit and of the stock on hand,
 * the loss warning, and hints for "nothing changed" and amounts that are not valid yet.
 * Amounts are whole centavos here, read with the same rules as the server (App\Core\Money::parse and
 * assets/js/item-form.js): 1,500.50 yes, 1,50 no, at most 2 decimals, never negative. No floating point: prices
 * stay below 2^53 centavos; the profit of the stock on hand (up to 999,999 units) is multiplied with BigInt.
 */
'use strict';

(function () {
    var form = document.getElementById('price-form');
    if (!form) { return; }

    function parseMoney(value) {
        var s = String(value).replace(/ /g, ' ').trim().replace(/^(₱|PHP|P)\s*/i, '').trim();
        if (s === '' || /^[-−]/.test(s)) { return null; }
        var m = /^(\d{1,3}(?:,\d{3})+|\d+)(?:\.(\d+))?$/.exec(s);
        if (!m) { return null; }
        var dec = m[2] || '';
        if (dec.length > 2) { return null; }
        var whole = m[1].replace(/,/g, '').replace(/^0+/, '') || '0';
        if (whole.length > 10) { return null; }
        return parseInt(whole, 10) * 100 + parseInt((dec + '00').slice(0, 2), 10);
    }
    // Centavos (a whole Number or a BigInt) as pesos, from the digits: 123456 -> ₱1,234.56; -5000 -> −₱50.00.
    function formatCentavos(c) {
        var s = String(c);
        var neg = s.charAt(0) === '-';
        if (neg) { s = s.slice(1); }
        while (s.length < 3) { s = '0' + s; }
        var pesos = s.slice(0, -2).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
        return (neg && /[1-9]/.test(s) ? '−' : '') + '₱' + pesos + '.' + s.slice(-2);
    }
    // c × q exactly, or null when it cannot be computed exactly in this browser.
    function times(c, q) {
        if (typeof BigInt === 'function') { return BigInt(c) * BigInt(q); }
        return Number.isSafeInteger(c * q) ? c * q : null;
    }
    function num(attr) { return parseInt(form.getAttribute(attr), 10); }
    var oldC = num('data-current-capital');
    var oldR = num('data-current-retail');
    var qty = num('data-qty');
    var capital = form.querySelector('[data-money="capital"]');
    var retail = form.querySelector('[data-money="retail"]');

    function set(sel, text) {
        var el = form.querySelector(sel);
        if (el) { el.textContent = text; }
    }
    function negative(sel, isNeg) {
        var el = form.querySelector(sel);
        if (el) { el.classList.toggle('money-negative', isNeg); }
    }
    function show(sel, visible) {
        var el = form.querySelector(sel);
        if (el) { el.hidden = !visible; }
    }
    function diff(oldValue, newValue) {
        if (newValue === null) { return ''; }
        var d = newValue - oldValue;
        return d === 0 ? 'unchanged' : (d > 0 ? '+' : '') + formatCentavos(d);
    }

    // Update 0004: a staff account changes the retail price only (no capital field). The capital price is then the current
    // one, and known here only when the page may show capital prices or profit (data-current-capital); otherwise no profit.
    function update() {
        var c = capital ? parseMoney(capital.value) : (isNaN(oldC) ? null : oldC);
        var r = parseMoney(retail.value);
        var p = c === null || r === null ? null : r - c;
        var stock = p === null ? null : times(p, qty);
        set('[data-new="capital"]', c === null ? '—' : formatCentavos(c));
        set('[data-new="retail"]', r === null ? '—' : formatCentavos(r));
        set('[data-diff="capital"]', diff(oldC, c));
        set('[data-diff="retail"]', diff(oldR, r));
        set('[data-new="profit"]', p === null ? '—' : formatCentavos(p));
        negative('[data-new-cell="profit"]', p !== null && p < 0);
        set('[data-new="stock-profit"]', stock === null ? '—' : formatCentavos(stock));
        negative('[data-new-cell="stock-profit"]', p !== null && p < 0 && qty > 0);
        show('[data-loss-warning]', p !== null && p < 0);
        show('[data-nothing-hint]', r !== null && r === oldR && (capital ? c !== null && c === oldC : true));
        show('[data-invalid-hint]', r === null || (capital !== null && c === null));
    }

    if (retail && !isNaN(oldR) && !isNaN(qty) && (!capital || !isNaN(oldC))) {
        if (capital) { capital.addEventListener('input', update); }
        retail.addEventListener('input', update);
        update();
        // The figures now follow the typing, so the server's "Preview" button is not needed.
        form.classList.add('is-live');
    }
})();
