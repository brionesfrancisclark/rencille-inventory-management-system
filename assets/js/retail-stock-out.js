/*
 * RENCILLE Inventory - Stock Out on the retail page (owner only). The form works without this file (the server checks
 * everything, and "Review stock out" shows the result before anything is saved). Adds:
 *  - the price field only for Sold and Used in Repair (Lost / Missing records no price);
 *  - the stock left after the stock out, while typing the quantity.
 * It shows no capital price or profit: the page has none.
 */
'use strict';

(function () {
    var form = document.querySelector('form[data-retail-out]');
    if (!form) { return; }
    var qty = parseInt(form.getAttribute('data-qty'), 10) || 0;
    var unit = form.getAttribute('data-unit') || '';
    var priced = (form.getAttribute('data-priced') || '').split(' ');
    var qtyInput = form.querySelector('[data-field="quantity"]');
    var priceBox = form.querySelector('[data-price-field]');
    var after = form.querySelector('[data-out="after"]');

    function reason() {
        var r = form.querySelector('[data-field="reason"]:checked');
        return r ? r.value : '';
    }
    function update() {
        var r = reason();
        if (priceBox) { priceBox.hidden = r !== '' && priced.indexOf(r) === -1; }
        if (after && qtyInput) {
            var t = qtyInput.value.trim();
            var n = /^\d{1,9}$/.test(t) ? parseInt(t, 10) : 0;
            if (n < 1) {
                after.textContent = '—';
            } else if (n > qty) {
                after.textContent = 'more than the ' + qty.toLocaleString('en-US') + ' ' + unit + ' available';
            } else {
                after.textContent = (qty - n).toLocaleString('en-US') + ' ' + unit;
            }
        }
    }

    Array.prototype.forEach.call(form.querySelectorAll('[data-field="reason"]'), function (r) {
        r.addEventListener('change', update);
    });
    if (qtyInput) { qtyInput.addEventListener('input', update); }
    update();
})();
