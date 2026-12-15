/*
 * RENCILLE Inventory - the Image card of Add / Edit Item. The form works without this file (all image fields are shown
 * and the server checks everything on save). Adds:
 *  - only the field of the chosen option (image address or upload) is shown;
 *  - a preview: the typed image address, the chosen file (read in the browser, nothing is sent before saving), the
 *    picture kept from an earlier try or the item's current picture, else the placeholder;
 *  - a warning (and the file field emptied) for a file that is not JPG, PNG or WEBP or is too large, before it is sent.
 */
'use strict';

(function () {
    var box = document.querySelector('[data-image-field]');
    if (!box) { return; }
    var preview = box.querySelector('[data-image-preview]');
    var placeholder = box.getAttribute('data-placeholder');
    var uploadSrc = box.getAttribute('data-upload-src') || '';
    var maxBytes = parseInt(box.getAttribute('data-max-bytes'), 10) || 0;
    var urlInput = box.querySelector('[data-image-url]');
    var fileInput = box.querySelector('[data-image-file]');
    var warn = box.querySelector('[data-image-file-warning]');
    var chosen = '';   // the newly chosen file as a data: address
    var timer = null;

    function mode() {
        var r = box.querySelector('[data-image-mode]:checked');
        return r ? r.value : 'none';
    }
    function show(src) {
        if (src) {
            preview.classList.remove('is-placeholder');
            if (preview.getAttribute('src') !== src) { preview.setAttribute('src', src); }
        } else {
            preview.classList.add('is-placeholder');
            preview.setAttribute('src', placeholder);
        }
    }
    function typedUrl() {
        var v = urlInput ? urlInput.value.trim() : '';
        return /^https?:\/\/[^\s"'<>\\`]+$/i.test(v) ? v : '';
    }
    function update() {
        var m = mode();
        Array.prototype.forEach.call(box.querySelectorAll('[data-image-section]'), function (s) {
            s.hidden = s.getAttribute('data-image-section') !== m;
        });
        show(m === 'url' ? typedUrl() : (m === 'upload' ? (chosen || uploadSrc) : ''));
    }
    function refuse(text) {
        warn.textContent = text;
        warn.hidden = false;
        fileInput.value = '';
        chosen = '';
        update();
    }

    // An address that cannot be loaded (wrong address, not a picture, offline): the placeholder instead.
    preview.addEventListener('error', function () {
        if (preview.getAttribute('src') !== placeholder) { show(''); }
    });

    Array.prototype.forEach.call(box.querySelectorAll('[data-image-mode]'), function (r) {
        r.addEventListener('change', update);
    });
    if (urlInput) {
        urlInput.addEventListener('input', function () {
            window.clearTimeout(timer);
            timer = window.setTimeout(update, 400);
        });
    }
    if (fileInput && warn) {
        fileInput.addEventListener('change', function () {
            var f = fileInput.files && fileInput.files[0];
            chosen = '';
            warn.hidden = true;
            if (!f) { update(); return; }
            if (!/^image\/(jpeg|png|webp)$/.test(f.type) || !/\.(jpe?g|png|webp)$/i.test(f.name)) {
                refuse('Only JPG, JPEG, PNG and WEBP pictures can be uploaded.');
                return;
            }
            if (maxBytes > 0 && f.size > maxBytes) {
                refuse('This picture is too large (' + (Math.round(f.size / 104857.6) / 10) + ' MB; at most '
                    + (Math.round(maxBytes / 104857.6) / 10) + ' MB). Choose a smaller one.');
                return;
            }
            if (!window.FileReader) { update(); return; }
            var reader = new FileReader();
            reader.onload = function () {
                var data = String(reader.result || '');
                chosen = /^data:image\/(jpeg|png|webp);/.test(data) ? data : '';
                update();
            };
            reader.readAsDataURL(f);
        });
    }

    update();
})();
