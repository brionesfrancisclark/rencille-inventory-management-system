/*
 * RENCILLE Inventory - small conveniences (docs/PLAN.md Section 4.1: JavaScript is a convenience only;
 * every page works without it and the server checks everything). No inline scripts: the pages' Content
 * Security Policy allows only files from this system.
 */
'use strict';

(function () {
    // Controls that only work with JavaScript (tabs, the item form's category list) are hidden in the HTML
    // and shown here; without JavaScript the page shows everything stacked instead.
    document.documentElement.classList.add('js');
    document.querySelectorAll('.js-only[hidden]').forEach(function (el) { el.hidden = false; });
    // With tabs, each pane's own heading is only for screen readers.
    document.querySelectorAll('.history-tabs .pane-title').forEach(function (el) { el.classList.add('visually-hidden'); });
    // A link to a history pane (e.g. items/view.php?id=5#pane-prices after Change price) opens that tab.
    if (/^#pane-[a-z]+$/.test(window.location.hash)) {
        var tabBtn = document.querySelector('.history-tabs [data-bs-target="' + window.location.hash + '"]');
        if (tabBtn && window.bootstrap) { window.bootstrap.Tab.getOrCreateInstance(tabBtn).show(); }
    }

    // Print buttons (Price History, reports): the browser's own print dialog; the page's print styles do the rest.
    document.querySelectorAll('[data-print]').forEach(function (btn) {
        btn.addEventListener('click', function () { window.print(); });
    });

    // Item pictures given as an image address: when the address cannot be loaded (offline, moved, not a picture), the
    // placeholder is shown instead. An error that happened before this script ran is caught by the second check (a lazy
    // picture that has not started loading yet has no currentSrc, so it is not taken for a broken one).
    function useFallback(img) {
        var fallback = img.getAttribute('data-fallback');
        if (!fallback || img.getAttribute('src') === fallback) { return; }
        img.removeAttribute('data-fallback');
        img.classList.add('is-placeholder');
        img.alt = '';
        img.setAttribute('src', fallback);
    }
    document.querySelectorAll('img[data-fallback]').forEach(function (img) {
        if (img.complete && img.naturalWidth === 0 && img.naturalHeight === 0 && img.currentSrc) {
            useFallback(img);
        } else {
            img.addEventListener('error', function () { useFallback(img); });
        }
    });

    // Item list filters: choosing a main category narrows the subcategory list.
    var fCat = document.querySelector('[data-filter-category]');
    var fSub = document.querySelector('[data-filter-subcategory]');
    function narrowFilter() {
        var cat = fCat.value;
        fSub.querySelectorAll('optgroup').forEach(function (g) {
            var show = cat === '' || g.getAttribute('data-category') === cat;
            g.hidden = !show;
            g.disabled = !show;
        });
        var opt = fSub.selectedIndex > 0 ? fSub.options[fSub.selectedIndex] : null;
        if (opt && opt.parentNode.disabled) { fSub.value = ''; }
    }
    if (fCat && fSub) {
        fCat.addEventListener('change', narrowFilter);
        narrowFilter();
    }

    // Success messages close themselves after a few seconds; errors stay until closed.
    document.querySelectorAll('.alert[data-autohide]').forEach(function (el) {
        window.setTimeout(function () {
            if (window.bootstrap && document.body.contains(el)) {
                window.bootstrap.Alert.getOrCreateInstance(el).close();
            }
        }, 6000);
    });

    // Forms marked data-once: after the first submit the button is disabled and shows a spinner,
    // so a double click cannot send the form twice.
    document.querySelectorAll('form[data-once]').forEach(function (form) {
        form.addEventListener('submit', function () {
            var btn = form.querySelector('[type=submit]');
            if (btn && !btn.disabled) {
                btn.disabled = true;
                var spin = document.createElement('span');
                spin.className = 'spinner-border spinner-border-sm me-1';
                spin.setAttribute('aria-hidden', 'true');
                btn.prepend(spin);
            }
        });
    });
    // Coming back with the browser's Back button: buttons usable again.
    window.addEventListener('pageshow', function (ev) {
        if (ev.persisted) {
            document.querySelectorAll('form[data-once] [type=submit]').forEach(function (btn) {
                btn.disabled = false;
                var spin = btn.querySelector('.spinner-border');
                if (spin) { spin.remove(); }
            });
        }
    });

    // Settings tabs scroll sideways on phones: bring the current tab into view.
    document.querySelectorAll('.settings-tabs').forEach(function (nav) {
        var active = nav.querySelector('.nav-link.active');
        if (active && nav.scrollWidth > nav.clientWidth) {
            nav.scrollLeft = Math.max(0, active.offsetLeft - (nav.clientWidth - active.offsetWidth) / 2);
        }
    });

    // Show / hide a password while typing it.
    document.querySelectorAll('[data-show-password]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var input = document.getElementById(btn.getAttribute('data-show-password'));
            if (!input) { return; }
            var show = input.type === 'password';
            input.type = show ? 'text' : 'password';
            var label = show ? 'Hide password' : 'Show password';
            btn.setAttribute('aria-label', label);
            btn.title = label;
            var icon = btn.querySelector('.bi');
            if (icon) { icon.className = 'bi ' + (show ? 'bi-eye-slash' : 'bi-eye'); }
        });
    });

    // Dark / light switch without reloading the page. If anything goes wrong, the form is sent normally.
    function applyTheme(theme) {
        document.documentElement.setAttribute('data-bs-theme', theme);
        var next = theme === 'dark' ? 'light' : 'dark';
        var label = theme === 'dark' ? 'Switch to light mode' : 'Switch to dark mode';
        document.querySelectorAll('form[data-theme-form]').forEach(function (form) {
            var input = form.querySelector('input[name=theme]');
            if (input) { input.value = next; }
            var icon = form.querySelector('.bi');
            if (icon) { icon.className = 'bi ' + (theme === 'dark' ? 'bi-sun' : 'bi-moon-stars'); }
            var btn = form.querySelector('button');
            if (btn && btn.classList.contains('btn-icon')) {
                btn.title = label;
                var sr = btn.querySelector('.visually-hidden');
                if (sr) { sr.textContent = label; }
            } else if (btn) {
                btn.lastChild.textContent = theme === 'dark' ? ' Light mode' : ' Dark mode';
            }
        });
    }
    document.querySelectorAll('form[data-theme-form]').forEach(function (form) {
        form.addEventListener('submit', function (ev) {
            if (!window.fetch || !window.FormData) { return; }
            ev.preventDefault();
            fetch(form.action, {
                method: 'POST',
                body: new FormData(form),
                headers: { 'Accept': 'application/json' },
                credentials: 'same-origin'
            }).then(function (r) {
                return r.ok ? r.json() : Promise.reject(new Error('HTTP ' + r.status));
            }).then(function (res) {
                applyTheme(res.theme === 'light' ? 'light' : 'dark');
            }).catch(function () {
                form.submit();
            });
        });
    });
})();
