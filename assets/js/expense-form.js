/*
 * RENCILLE Inventory - the receipt card of Add / Edit Expense. The form works without this file (the server checks
 * everything on save). Adds:
 *  - a preview of the chosen receipt picture (read in the browser, nothing is sent before saving), else the receipt kept
 *    from an earlier try or the expense's current receipt, else the placeholder ("Remove the current receipt" ticked: the
 *    placeholder);
 *  - a warning (and the file field emptied) for a file that is not JPG, PNG or WEBP or is too large, before it is sent.
 */
'use strict';

(function () {
    var box = document.querySelector('[data-receipt-field]');
    if (!box) { return; }
    var preview = box.querySelector('[data-receipt-preview]');
    var link = box.querySelector('[data-receipt-link]');
    var placeholder = box.getAttribute('data-placeholder');
    var current = box.getAttribute('data-current-src') || '';
    var maxBytes = parseInt(box.getAttribute('data-max-bytes'), 10) || 0;
    var fileInput = box.querySelector('[data-receipt-file]');
    var warn = box.querySelector('[data-receipt-warning]');
    var remove = box.querySelector('#receipt_remove');
    var chosen = '';   // the newly chosen file as a data: address

    function show() {
        var src = chosen || (remove && remove.checked ? '' : current);
        if (src) {
            preview.classList.remove('is-placeholder');
            preview.setAttribute('alt', chosen ? 'The chosen receipt picture (not saved yet)' : 'The receipt picture');
        } else {
            preview.classList.add('is-placeholder');
            preview.setAttribute('alt', '');
        }
        if (preview.getAttribute('src') !== (src || placeholder)) { preview.setAttribute('src', src || placeholder); }
        if (link) {   // the link opens the saved receipt only
            if (src && src === current) { link.setAttribute('href', current); } else { link.removeAttribute('href'); }
        }
        if (remove) {   // a new picture replaces the current one, so there is nothing to remove
            remove.disabled = chosen !== '';
            if (chosen) { remove.checked = false; }
        }
    }
    function refuse(text) {
        warn.textContent = text;
        warn.hidden = false;
        fileInput.value = '';
        chosen = '';
        show();
    }

    preview.addEventListener('error', function () {
        if (preview.getAttribute('src') !== placeholder) {
            preview.classList.add('is-placeholder');
            preview.setAttribute('alt', '');
            preview.setAttribute('src', placeholder);
        }
    });
    if (remove) { remove.addEventListener('change', show); }
    if (fileInput && warn) {
        fileInput.addEventListener('change', function () {
            var f = fileInput.files && fileInput.files[0];
            chosen = '';
            warn.hidden = true;
            if (!f) { show(); return; }
            if (!/^image\/(jpeg|png|webp)$/.test(f.type) || !/\.(jpe?g|png|webp)$/i.test(f.name)) {
                refuse('Only JPG, JPEG, PNG and WEBP pictures can be uploaded.');
                return;
            }
            if (maxBytes > 0 && f.size > maxBytes) {
                refuse('This picture is too large (' + (Math.round(f.size / 104857.6) / 10) + ' MB; at most '
                    + (Math.round(maxBytes / 104857.6) / 10) + ' MB). Choose a smaller one, or take a screenshot of it.');
                return;
            }
            if (!window.FileReader) { show(); return; }
            var reader = new FileReader();
            reader.onload = function () {
                var data = String(reader.result || '');
                chosen = /^data:image\/(jpeg|png|webp);/.test(data) ? data : '';
                show();
            };
            reader.readAsDataURL(f);
        });
    }

    show();
})();
