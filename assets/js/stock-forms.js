/*
 * RENCILLE Inventory - Stock In / Stock Out / Adjust conveniences (docs/PLAN.md M9, M10, Section 10). Every page works
 * without this file: the item picker is a search form, Stock In has a "Preview" button, Stock Out and Adjust show their
 * figures on the confirmation page, and the server checks everything again when saving. Adds:
 *   - the item picker's matches while typing (stock/items.php; text inserted with textContent, never as HTML);
 *   - "Before and after" updated while typing: the new quantity; for Stock In the new weighted-average capital price (D2);
 *     for Stock Out the sales value, cost and recorded parts profit (D3); low / out-of-stock warnings;
 *   - Stock Out: the price field shown only for Sold and Used in repair.
 * Amounts are whole centavos, read with the same rules as the server (App\Core\Money::parse): 1,500.50 yes, 1,50 no, at
 * most 2 decimals, never negative. Products of quantities and amounts can pass 2^53, so they use BigInt; a browser
 * without BigInt keeps the server's Preview button and shows no computed figures.
 */
'use strict';

(function () {
    var HAS_BIGINT = typeof BigInt === 'function';
    var MINUS = '−';

    function el(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) { n.className = cls; }
        if (text !== undefined && text !== null) { n.textContent = text; }
        return n;
    }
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
    function parseQty(value) {
        var s = String(value).trim();
        return /^\d{1,9}$/.test(s) ? parseInt(s, 10) : null;
    }
    // Centavos (a Number or a BigInt) as pesos, from the digits: 123456 -> ₱1,234.56; -5000 -> −₱50.00.
    function peso(c) {
        var s = String(c);
        var neg = s.charAt(0) === '-';
        if (neg) { s = s.slice(1); }
        while (s.length < 3) { s = '0' + s; }
        var pesos = s.slice(0, -2).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
        return (neg && /[1-9]/.test(s) ? MINUS : '') + '₱' + pesos + '.' + s.slice(-2);
    }
    function count(n) { return String(n).replace(/\B(?=(\d{3})+(?!\d))/g, ','); }
    function signed(n) { return (n > 0 ? '+' : MINUS) + count(Math.abs(n)); }
    function isNeg(big) { return String(big).charAt(0) === '-'; }

    // ---- item picker ------------------------------------------------------------------------------------------
    document.querySelectorAll('input[data-item-search]').forEach(function (input) {
        var results = document.getElementById(input.getAttribute('data-results'));
        var api = input.getAttribute('data-api');
        var page = input.getAttribute('data-page');
        if (!results || !api || !page || !window.fetch) { return; }
        var timer = null;
        var seq = 0;
        var controller = null;

        function card(body) {
            results.textContent = '';
            var c = el('div', 'card');
            c.appendChild(body);
            results.appendChild(c);
            return c;
        }
        function message(icon, text) {
            var b = el('div', 'card-body empty-state');
            var i = el('i', 'bi ' + icon);
            i.setAttribute('aria-hidden', 'true');
            b.appendChild(i);
            b.appendChild(el('p', null, text));
            card(b);
        }
        function render(body, q) {
            if (body.items.length === 0) {
                message('bi-inbox', 'No active item matches “' + q + '”. Check the spelling, or search with fewer words.');
                return;
            }
            var wrap = el('div', 'table-responsive');
            var table = el('table', 'table table-hover align-middle mb-0 pick-table');
            var cap = el('caption', 'visually-hidden', 'Items matching “' + q + '”');
            table.appendChild(cap);
            var head = el('thead');
            var hr = el('tr');
            hr.appendChild(el('th', null, 'Item'));
            hr.appendChild(el('th', 'text-end', 'On hand'));
            var th3 = el('th');
            th3.appendChild(el('span', 'visually-hidden', 'Choose'));
            hr.appendChild(th3);
            hr.querySelectorAll('th').forEach(function (th) { th.setAttribute('scope', 'col'); });
            head.appendChild(hr);
            table.appendChild(head);
            var tb = el('tbody');
            body.items.forEach(function (it) {
                var tr = el('tr');
                var td1 = el('td');
                td1.appendChild(el('span', 'item-code', it.code));
                td1.appendChild(el('span', 'item-name', it.name));
                td1.appendChild(el('span', 'cell-note', it.category));
                var td2 = el('td', 'text-end text-nowrap', count(it.quantity) + ' ' + it.unit);
                var note = el('span', 'cell-note');
                note.appendChild(el('span', 'badge badge-' + it.status, it.status_label));
                td2.appendChild(note);
                var td3 = el('td', 'text-end');
                var a = el('a', 'btn btn-sm btn-primary', 'Choose');
                a.href = page + '?item=' + encodeURIComponent(it.id);
                a.setAttribute('aria-label', 'Choose ' + it.code + ' ' + it.name);
                td3.appendChild(a);
                tr.appendChild(td1);
                tr.appendChild(td2);
                tr.appendChild(td3);
                tb.appendChild(tr);
            });
            table.appendChild(tb);
            wrap.appendChild(table);
            var c = card(wrap);
            if (body.more) {
                c.appendChild(el('div', 'card-footer small text-body-secondary',
                    'More items match: only the first ' + body.items.length + ' are shown. Type more words to narrow the list.'));
            }
        }
        function run() {
            var q = input.value.trim();
            var mine = ++seq;
            if (q === '') {
                message('bi-search', 'Type a code (e.g. CP-00012), a name or a brand, then choose the item.');
                return;
            }
            if (controller) { controller.abort(); }
            controller = window.AbortController ? new AbortController() : null;
            fetch(api + '?q=' + encodeURIComponent(q), { headers: { 'Accept': 'application/json' }, credentials: 'same-origin', signal: controller ? controller.signal : undefined })
                .then(function (r) { return r.json().then(function (body) { return { ok: r.ok, body: body }; }); })
                .then(function (res) {
                    if (mine !== seq) { return; }
                    if (!res.ok || !res.body || !Array.isArray(res.body.items)) {
                        message('bi-exclamation-triangle', res.body && res.body.error ? res.body.error : 'The search did not work. Press Search instead.');
                        return;
                    }
                    render(res.body, q);
                })
                .catch(function (err) {
                    if (err && err.name === 'AbortError') { return; }
                    if (mine === seq) { message('bi-exclamation-triangle', 'The search did not work. Press Search instead.'); }
                });
        }
        input.addEventListener('input', function () {
            window.clearTimeout(timer);
            timer = window.setTimeout(run, 250);
        });
    });

    // ---- the stock forms --------------------------------------------------------------------------------------
    var form = document.querySelector('form[data-stock-form]');
    if (!form) { return; }
    var mode = form.getAttribute('data-stock-form');
    function num(attr) { return parseInt(form.getAttribute(attr), 10); }
    var qty = num('data-qty');
    var level = num('data-level');
    var unit = form.getAttribute('data-unit') || '';
    function out(name) { return form.querySelector('[data-out="' + name + '"]'); }
    function set(name, text) { var n = out(name); if (n) { n.textContent = text; } }
    function show(name, visible) { var n = out(name); if (n) { n.hidden = !visible; } }
    function field(name) { return form.querySelector('[data-field="' + name + '"]'); }
    function alertText(after) {
        if (after === 0) { return 'After this, the item will be out of stock.'; }
        if (after <= level) { return 'After this, the item will be low on stock (' + count(after) + ' left; low-stock level ' + count(level) + ').'; }
        return null;
    }
    if (isNaN(qty) || isNaN(level)) { return; }

    if (mode === 'in' && HAS_BIGINT) {
        var capital = num('data-capital');
        var retail = num('data-retail');
        var max = num('data-qty-max');
        var qIn = field('quantity');
        var cost = field('cost');
        // Update 0004: without View Capital Cost the page has no data-capital (and no data-retail): only the quantity follows.
        var capKnown = !isNaN(capital);
        var update = function () {
            var n = parseQty(qIn.value);
            var c = parseMoney(cost.value);
            if (n !== null && (n < 1 || qty + n > max)) { n = null; }
            var ok = n !== null && c !== null;
            var avg = null;
            if (ok && capKnown) {
                if (qty === 0) {
                    avg = BigInt(c);
                } else {
                    var total = BigInt(qty) * BigInt(capital) + BigInt(n) * BigInt(c);
                    var units = BigInt(qty + n);
                    avg = (BigInt(2) * total + units) / (BigInt(2) * units);   // half up, as the server
                }
            }
            set('qty-after', ok || n !== null ? count(qty + n) + ' ' + unit : '—');
            set('qty-diff', n !== null ? '+' + count(n) : '');
            set('capital-after', avg === null ? '—' : peso(avg));
            var d = avg === null ? null : avg - BigInt(capital);
            set('capital-diff', d === null ? '' : (d === BigInt(0) ? 'unchanged' : (d > BigInt(0) ? '+' : '') + peso(d)));
            var profit = avg === null || isNaN(retail) ? null : BigInt(retail) - avg;
            set('profit-after', profit === null ? '—' : peso(profit));
            var cell = form.querySelector('[data-out-cell="profit-after"]');
            if (cell) { cell.classList.toggle('money-negative', profit !== null && isNeg(profit)); }
            set('formula-text', !ok || avg === null ? '' : (qty === 0
                ? 'Nothing on hand, so the capital price becomes this batch\'s cost.'
                : '(' + count(qty) + ' × ' + peso(capital) + ' + ' + count(n) + ' × ' + peso(c) + ') ÷ ' + count(qty + n) + ' = ' + peso(avg)));
            show('formula', ok && avg !== null);
            show('same-cost', d !== null && d === BigInt(0));
            show('price-row', d !== null && d !== BigInt(0));
            show('loss', profit !== null && isNeg(profit));
            show('invalid', !ok);
        };
        if (qIn && cost && !isNaN(max)) {
            qIn.addEventListener('input', update);
            cost.addEventListener('input', update);
            update();
            form.classList.add('is-live');   // the figures follow the typing: the server's Preview button is not needed
        }
    }

    if (mode === 'out') {
        var capitalOut = num('data-capital');
        var qOut = field('quantity');
        var reason = field('reason');
        var price = field('price');
        var priceBox = form.querySelector('[data-price-field]');
        var priced = (form.getAttribute('data-priced') || '').split(' ');
        var updateOut = function () {
            var n = parseQty(qOut.value);
            if (n !== null && n < 1) { n = null; }
            var isPriced = priced.indexOf(reason.value) !== -1;
            if (priceBox) { priceBox.hidden = reason.value !== '' && !isPriced; }
            var tooMany = n !== null && n > qty;
            var after = n !== null && !tooMany ? qty - n : null;
            set('qty-after', after === null ? '—' : count(after) + ' ' + unit);
            set('qty-diff', after === null ? '' : MINUS + count(n));
            show('too-many', tooMany);
            var p = parseMoney(price.value);
            var sale = HAS_BIGINT && after !== null && isPriced && p !== null && !isNaN(capitalOut);   // no data-capital: no sale figures (0004)
            if (sale) {
                var profit = (BigInt(p) - BigInt(capitalOut)) * BigInt(n);
                set('sales', peso(BigInt(p) * BigInt(n)));
                set('cost', peso(BigInt(capitalOut) * BigInt(n)));
                set('profit', peso(profit));
                var dd = out('profit');
                if (dd) { dd.classList.toggle('money-negative', isNeg(profit)); }
                show('loss', isNeg(profit));
            } else {
                show('loss', false);
            }
            show('sale', sale);
            show('no-price', after !== null && reason.value !== '' && !isPriced);
            var a = after === null ? null : alertText(after);
            set('alert-text', a || '');
            show('alert', a !== null);
            show('invalid', after === null && !tooMany);
        };
        if (qOut && reason && price) {
            qOut.addEventListener('input', updateOut);
            reason.addEventListener('change', updateOut);
            price.addEventListener('input', updateOut);
            updateOut();
        }
    }

    if (mode === 'adjust') {
        var counted = field('counted');
        var maxAdj = num('data-qty-max');
        var updateAdj = function () {
            var c = parseQty(counted.value);
            if (c !== null && c > maxAdj) { c = null; }
            var change = c === null ? null : c - qty;
            set('qty-after', c === null ? '—' : count(c) + ' ' + unit);
            set('qty-diff', change === null ? '—' : (change === 0 ? 'no change' : signed(change)));
            show('nothing', change === 0);
            var a = c === null || change === 0 ? null : alertText(c);
            set('alert-text', a || '');
            show('alert', a !== null);
            show('invalid', c === null);
        };
        if (counted && !isNaN(maxAdj)) {
            counted.addEventListener('input', updateAdj);
            updateAdj();
        }
    }
})();
