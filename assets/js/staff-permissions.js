/*
 * Permissions page and Add staff account (update 0004): "Select all" / "Deselect all" tick or clear every permission of
 * one category at once, and each category shows how many are ticked. Without JavaScript the same buttons send the form
 * back to the server, which shows the boxes ticked or cleared (nothing is saved until "Save permissions").
 */
(function () {
    'use strict';
    document.querySelectorAll('[data-perm-group]').forEach(function (group) {
        var boxes = group.querySelectorAll('input[type="checkbox"][name="perm[]"]');
        var count = group.querySelector('[data-perm-count]');
        function update() {
            var n = 0;
            boxes.forEach(function (b) { if (b.checked) { n++; } });
            if (count) { count.textContent = n + ' of ' + boxes.length; }
        }
        group.querySelectorAll('[data-perm-all], [data-perm-none]').forEach(function (btn) {
            btn.addEventListener('click', function (ev) {
                ev.preventDefault();
                var on = btn.hasAttribute('data-perm-all');
                boxes.forEach(function (b) { b.checked = on; });
                update();
            });
        });
        boxes.forEach(function (b) { b.addEventListener('change', update); });
        update();
    });
})();
