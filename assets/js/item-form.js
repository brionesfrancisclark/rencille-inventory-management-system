/*
 * RENCILLE Inventory - Add / Edit Item conveniences (docs/PLAN.md Sections 4.1 and 10). The form works
 * without this file and the server checks everything again on save. Adds:
 *  - a Main category list that narrows the Subcategory list, and the next automatic code as a hint;
 *  - Specifications / Compatibility notes shown only for specification categories;
 *  - the profit per unit while typing the prices (same rules as the server: 1,500.50 yes, 1,50 no);
 *  - the similar-items warning while typing (asks items/api-similar.php).
 * Text from the server is always inserted with textContent, never as HTML.
 */
'use strict';

(function () {
    var form = document.getElementById('item-form');
    if (!form) { return; }

    var sub = document.getElementById('subcategory_id');
    var pick = form.querySelector('[data-category-pick]');
    var code = form.querySelector('[data-code-input]');
    var specs = document.getElementById('specifications');
    var notes = document.getElementById('compatibility_notes');

    // ---- main category -> subcategory ---------------------------------------------------------------
    function selectedOption() {
        return sub && sub.selectedIndex > 0 ? sub.options[sub.selectedIndex] : null;
    }
    function filterSubcategories() {
        if (!pick || !sub) { return; }
        var cat = pick.value;
        Array.prototype.forEach.call(sub.querySelectorAll('optgroup'), function (g) {
            var show = cat === '' || g.getAttribute('data-category') === cat;
            g.hidden = !show;
            g.disabled = !show;
        });
        var opt = selectedOption();
        if (opt && cat !== '' && opt.getAttribute('data-category') !== cat) {
            sub.value = '';
        }
        if (code) {
            var c = pick.selectedIndex > 0 ? pick.options[pick.selectedIndex].getAttribute('data-next-code') : '';
            code.placeholder = c ? 'Automatic: ' + c : 'Automatic';
        }
    }
    function syncCategory() {
        var opt = selectedOption();
        if (pick && opt && pick.value !== opt.getAttribute('data-category')) {
            pick.value = opt.getAttribute('data-category');
            filterSubcategories();
        }
    }

    // ---- fields by detail type -----------------------------------------------------------------------
    function hasSpecText() {
        return (specs && specs.value.trim() !== '') || (notes && notes.value.trim() !== '');
    }
    function toggleDetails() {
        var opt = selectedOption();
        var detail = opt ? opt.getAttribute('data-detail') : '';
        var specBox = form.querySelector('[data-detail-section="specifications"]');
        var phoneBox = form.querySelector('[data-detail-section="phone_compatibility"]');
        var warn = form.querySelector('[data-spec-warning]');
        var text = hasSpecText();
        if (specBox) { specBox.hidden = !(detail === 'specifications' || text); }
        if (phoneBox) { phoneBox.hidden = detail !== 'phone_compatibility'; }
        if (warn) { warn.hidden = !(detail === 'phone_compatibility' && text); }
    }

    // ---- live profit (whole centavos, like the server) ------------------------------------------------
    function parseMoney(value) {
        var s = String(value).replace(/\u00a0/g, ' ').trim().replace(/^(\u20b1|PHP|P)\s*/i, '').trim();
        if (s === '' || /^[-\u2212]/.test(s)) { return null; }
        var m = /^(\d{1,3}(?:,\d{3})+|\d+)(?:\.(\d+))?$/.exec(s);
        if (!m) { return null; }
        var dec = m[2] || '';
        if (dec.length > 2) { return null; }
        var whole = m[1].replace(/,/g, '').replace(/^0+/, '') || '0';
        if (whole.length > 10) { return null; }
        return parseInt(whole, 10) * 100 + parseInt((dec + '00').slice(0, 2), 10);
    }
    function formatCentavos(c) {
        var neg = c < 0;
        var a = Math.abs(c);
        var pesos = String(Math.floor(a / 100)).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
        var cents = a % 100;
        return (neg ? '\u2212' : '') + '\u20b1' + pesos + '.' + (cents < 10 ? '0' : '') + cents;
    }
    var capital = form.querySelector('[data-money="capital"]');
    var retail = form.querySelector('[data-money="retail"]');
    function updateProfit() {
        var box = form.querySelector('[data-profit-box]');
        var out = document.getElementById('profit-preview');
        var warn = form.querySelector('[data-profit-warning]');
        if (!capital || !retail || !box || !out || !warn) { return; }   // no profit box without View Profit Information
        var c = parseMoney(capital.value);
        var r = parseMoney(retail.value);
        var p = c === null || r === null ? null : r - c;
        out.textContent = p === null ? '\u2014' : formatCentavos(p);
        box.classList.toggle('is-negative', p !== null && p < 0);
        warn.hidden = !(p !== null && p < 0);
    }

    // ---- live similar items --------------------------------------------------------------------------
    var similarBox = form.querySelector('[data-similar-box]');
    var similarList = form.querySelector('[data-similar-list]');
    var timer = null;
    var seq = 0;
    function value(id) {
        var el = document.getElementById(id);
        return el ? el.value.trim() : '';
    }
    function renderSimilar(list) {
        while (similarList.firstChild) { similarList.removeChild(similarList.firstChild); }
        list.forEach(function (s) {
            var li = document.createElement('li');
            var a = document.createElement('a');
            a.href = s.url;
            a.target = '_blank';
            a.rel = 'noopener';
            var c = document.createElement('span');
            c.className = 'item-code d-inline';
            c.textContent = s.code;
            a.appendChild(c);
            a.appendChild(document.createTextNode(' ' + s.name));
            var note = document.createElement('span');
            note.className = 'cell-note';
            var parts = [s.category + ' \u203a ' + s.subcategory];
            if (s.brand) { parts.push(s.brand); }
            if (s.model_number) { parts.push(s.model_number); }
            note.textContent = parts.join(' \u00b7 ') + ' \u2014 ' + s.why + (s.archived ? ' (archived)' : '');
            li.appendChild(a);
            li.appendChild(note);
            similarList.appendChild(li);
        });
        similarBox.hidden = list.length === 0;
    }
    function askSimilar() {
        var name = value('name');
        var model = value('model_number');
        if (name.replace(/[^0-9A-Za-z\u00c0-\uffff]/g, '').length < 2 && model === '') {
            renderSimilar([]);
            return;
        }
        var params = new URLSearchParams({
            name: name, brand: value('brand'), model_number: model,
            subcategory_id: sub ? sub.value : '', exclude: form.getAttribute('data-exclude') || ''
        });
        var mine = ++seq;
        fetch(form.getAttribute('data-similar-url') + '?' + params.toString(), {
            headers: { 'Accept': 'application/json' }, credentials: 'same-origin'
        }).then(function (r) {
            return r.ok ? r.json() : Promise.reject(new Error('HTTP ' + r.status));
        }).then(function (res) {
            if (mine === seq && res && Array.isArray(res.similar)) { renderSimilar(res.similar); }
        }).catch(function () { /* the check on save still runs */ });
    }
    function scheduleSimilar() {
        window.clearTimeout(timer);
        timer = window.setTimeout(askSimilar, 350);
    }

    // ---- wire up -------------------------------------------------------------------------------------
    if (pick) {
        pick.addEventListener('change', function () { filterSubcategories(); toggleDetails(); scheduleSimilar(); });
    }
    if (sub) {
        sub.addEventListener('change', function () { syncCategory(); toggleDetails(); });
    }
    [specs, notes].forEach(function (el) {
        if (el) { el.addEventListener('input', toggleDetails); }
    });
    [capital, retail].forEach(function (el) {
        if (el) { el.addEventListener('input', updateProfit); }
    });
    if (similarBox && similarList && window.fetch && window.URLSearchParams) {
        Array.prototype.forEach.call(form.querySelectorAll('[data-similar-field]'), function (el) {
            el.addEventListener(el.tagName === 'SELECT' ? 'change' : 'input', scheduleSimilar);
        });
    }
    if (code) {
        code.addEventListener('input', function () {
            var start = code.selectionStart;
            var up = code.value.toUpperCase();
            if (up !== code.value) {
                code.value = up;
                code.setSelectionRange(start, start);
            }
        });
    }

    syncCategory();
    filterSubcategories();
    toggleDetails();
    updateProfit();
})();
