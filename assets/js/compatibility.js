/*
 * RENCILLE Inventory - phone-model search while typing (docs/PLAN.md Sections 7 and 9).
 * A convenience only: without JavaScript the same searches are normal GET forms and the server checks everything.
 * Nothing here creates a link: ticking a model only fills the Link form, which the owner sends.
 *
 * <input data-model-search="pick">  item page / Add compatible models: results as tick boxes, ticked models are
 *                                   kept as "chosen" (hidden model_ids[] fields) while searching again.
 * <input data-model-search="link">  Search by Phone Model: results as links to the model pages.
 * Text from the server is always inserted with textContent, never as HTML.
 */
'use strict';

(function () {
    function el(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) { n.className = cls; }
        if (text !== undefined && text !== null) { n.textContent = text; }
        return n;
    }

    function plural(n, one, many) { return n + ' ' + (n === 1 ? one : many); }

    // ---- shared search -------------------------------------------------------------------------------------
    function liveSearch(input, render, fail) {
        var api = input.getAttribute('data-api');
        var brandSel = input.getAttribute('data-brand-select') ? document.getElementById(input.getAttribute('data-brand-select')) : null;
        var item = input.getAttribute('data-item') || '';
        var timer = null;
        var seq = 0;
        var controller = null;

        function run() {
            var q = input.value.trim();
            var brand = brandSel ? brandSel.value : '';
            if (q === '' && brand === '') { seq++; render(null, ''); return; }
            if (!window.fetch) { return; }
            var mine = ++seq;
            if (controller) { controller.abort(); }
            controller = window.AbortController ? new AbortController() : null;
            var url = api + '?q=' + encodeURIComponent(q) + (brand ? '&brand=' + encodeURIComponent(brand) : '') + (item ? '&item=' + encodeURIComponent(item) : '');
            fetch(url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin', signal: controller ? controller.signal : undefined })
                .then(function (r) {
                    return r.json().then(function (body) { return { ok: r.ok, body: body }; });
                })
                .then(function (res) {
                    if (mine !== seq) { return; }
                    if (!res.ok) { fail(res.body && res.body.error ? res.body.error : 'The search did not work. Press Search instead.'); return; }
                    render(res.body, q);
                })
                .catch(function (err) {
                    if (err && err.name === 'AbortError') { return; }
                    if (mine === seq) { fail('The search did not work. Press Search instead.'); }
                });
        }
        function later() {
            window.clearTimeout(timer);
            timer = window.setTimeout(run, 250);
        }
        input.addEventListener('input', later);
        if (brandSel) { brandSel.addEventListener('change', later); }
        return run;
    }

    // ---- pick mode (item page) ------------------------------------------------------------------------------
    document.querySelectorAll('input[data-model-search="pick"]').forEach(function (input) {
        var results = document.getElementById(input.getAttribute('data-results'));
        var chosenBox = document.getElementById(input.getAttribute('data-chosen'));
        if (!results || !chosenBox) { return; }
        var chosen = {};       // id -> label
        var order = [];

        function renderChosen() {
            chosenBox.textContent = '';
            if (order.length === 0) { chosenBox.hidden = true; return; }
            chosenBox.hidden = false;
            chosenBox.appendChild(el('span', 'chosen-label', 'To link (' + order.length + '):'));
            order.forEach(function (id) {
                var chip = el('span', 'chosen-chip');
                chip.appendChild(el('span', null, chosen[id]));
                var hidden = el('input');
                hidden.type = 'hidden';
                hidden.name = 'model_ids[]';
                hidden.value = id;
                chip.appendChild(hidden);
                var x = el('button', 'btn-chip-remove');
                x.type = 'button';
                x.setAttribute('aria-label', 'Do not link ' + chosen[id]);
                x.title = 'Do not link';
                x.appendChild(el('i', 'bi bi-x', ''));
                x.addEventListener('click', function () { setChosen(id, null); });
                chip.appendChild(x);
                chosenBox.appendChild(chip);
            });
        }
        function setChosen(id, label) {
            if (label === null) {
                delete chosen[id];
                order = order.filter(function (x) { return x !== id; });
                var box = document.getElementById('pick-' + id);
                if (box) { box.checked = false; }
            } else if (!chosen[id]) {
                chosen[id] = label;
                order.push(id);
            }
            renderChosen();
        }
        function hook(box, label) {
            box.removeAttribute('name');   // the chosen chips carry model_ids[] instead
            box.addEventListener('change', function () { setChosen(box.value, box.checked ? label : null); });
            if (box.checked) { setChosen(box.value, label); }
        }
        // Tick boxes the server already printed (search without JavaScript, or the page shown again).
        results.querySelectorAll('input[type=checkbox][name="model_ids[]"]').forEach(function (box) {
            var lab = results.querySelector('label[for="' + box.id + '"]');
            var brand = lab ? lab.querySelector('.model-brand') : null;
            var text = lab ? (brand ? brand.textContent + ' ' + brand.nextSibling.textContent : lab.textContent) : box.value;
            hook(box, text.replace(/\s+/g, ' ').trim());
        });

        function message(text) {
            results.textContent = '';
            results.appendChild(el('p', 'text-body-secondary small mb-2', text));
        }
        var run = liveSearch(input, function (body, q) {
            if (body === null) { results.textContent = ''; return; }
            results.textContent = '';
            var models = body.models || [];
            if (models.length === 0) {
                message('No phone model matches “' + q + '”. Add it with “Model not in the list?” below.');
                return;
            }
            results.appendChild(el('p', 'visually-hidden', plural(models.length, 'model', 'models') + ' found.'));
            models.forEach(function (m) {
                var label = m.brand + ' ' + m.name;
                var row = el('div', 'form-check model-option');
                var box = el('input', 'form-check-input');
                box.type = 'checkbox';
                box.value = String(m.id);
                box.id = 'pick-' + m.id;
                box.disabled = !!m.linked;
                box.checked = !!chosen[box.value];
                var lab = el('label', 'form-check-label');
                lab.htmlFor = box.id;
                lab.appendChild(el('span', 'model-brand', m.brand));
                lab.appendChild(document.createTextNode(' ' + m.name));
                if (m.other_names) { lab.appendChild(el('span', 'cell-note', m.other_names)); }
                if (m.linked) { lab.appendChild(el('span', 'badge badge-ok', 'Already linked')); }
                row.appendChild(box);
                row.appendChild(lab);
                results.appendChild(row);
                box.addEventListener('change', function () { setChosen(box.value, box.checked ? label : null); });
            });
            if (body.more) { results.appendChild(el('p', 'small text-body-secondary mb-2', 'More models match — type more of the name.')); }
        }, message);

        // With JavaScript, Search shows the results here instead of reloading the page.
        var form = input.form;
        if (form) {
            form.addEventListener('submit', function (ev) {
                if (!window.fetch) { return; }
                ev.preventDefault();
                run();
            });
        }
    });

    // ---- link mode (Search by Phone Model) ------------------------------------------------------------------
    document.querySelectorAll('input[data-model-search="link"]').forEach(function (input) {
        var box = document.getElementById(input.getAttribute('data-results'));
        if (!box) { return; }
        function show(nodes) {
            box.textContent = '';
            nodes.forEach(function (n) { box.appendChild(n); });
            box.hidden = nodes.length === 0;
        }
        liveSearch(input, function (body, q) {
            if (body === null) { show([]); return; }
            var models = body.models || [];
            var head = el('p', 'live-models-head', models.length === 0
                ? 'No phone model matches' + (q ? ' “' + q + '”' : '') + '.'
                : plural(models.length, 'model matches', 'models match') + (body.more ? ' (first ' + models.length + ' shown)' : '') + ' — choose one, or press Search:');
            head.setAttribute('role', 'status');
            var list = el('ul', 'list-unstyled live-models-list mb-0');
            models.forEach(function (m) {
                var li = el('li');
                var a = el('a', 'live-model');
                a.href = m.url;
                var name = el('span', 'live-model-name');
                name.appendChild(el('span', 'model-brand', m.brand));
                name.appendChild(document.createTextNode(' ' + m.name));
                a.appendChild(name);
                if (m.other_names) { a.appendChild(el('span', 'cell-note', m.other_names)); }
                a.appendChild(el('span', 'count-pill', plural(m.parts, 'part', 'parts')));
                li.appendChild(a);
                list.appendChild(li);
            });
            show(models.length ? [head, list] : [head]);
        }, function (text) {
            show([el('p', 'live-models-head', text)]);
        });
    });

    // ---- "New brand…" in the add-a-model form ---------------------------------------------------------------
    document.querySelectorAll('select[data-new-brand-select]').forEach(function (sel) {
        var field = sel.form ? sel.form.querySelector('[data-new-brand-field]') : null;
        if (!field) { return; }
        var input = field.querySelector('input');
        var hint = field.querySelector('.optional');
        function sync() {
            var isNew = sel.value === 'new';
            field.hidden = !isNew;
            if (hint) { hint.hidden = true; }
            if (input) { input.required = isNew; }
        }
        sel.addEventListener('change', function () {
            sync();
            if (sel.value === 'new' && input) { input.focus(); }
        });
        sync();
    });
})();
