/*
 * Orders page of the admin panel: the card / the new-order form open in a modal (HTML fragments from /admin/orders/...),
 * goods are edited in the form, the form is sent with fetch and answers with JSON ({ok, redirect} or {ok:false, errors:{field:text}}).
 * Prices here are only a preview: the server recomputes every amount (rules, taxes) and has the last word.
 */
(function () {
    'use strict';

    var modal = document.getElementById('order-modal');
    if (!modal) { return; }
    var body = modal.querySelector('[data-order-body]');

    function text(el, name) { return el.getAttribute('data-' + name) || ''; }

    function close() { if (modal.open) { modal.close(); } }

    function open(url) {
        body.innerHTML = '';
        var p = document.createElement('p');
        p.className = 'py-10 text-center text-slate-500';
        p.textContent = '…';
        body.appendChild(p);
        if (!modal.open) { modal.showModal(); }
        fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'text/html' } })
            .then(function (r) { if (!r.ok) { throw new Error('http ' + r.status); } return r.text(); })
            .then(function (html) { body.innerHTML = html; init(body.querySelector('[data-order-form]')); })
            .catch(function () { p.textContent = text(modal, 'error'); });
    }

    // ---- opening: rows (mouse and keyboard), buttons
    document.addEventListener('click', function (e) {
        var t = e.target.closest ? e.target.closest('[data-order-open]') : null;
        if (t) { open(t.getAttribute('data-order-open')); }
    });
    document.addEventListener('keydown', function (e) {
        if ((e.key === 'Enter' || e.key === ' ') && e.target.matches && e.target.matches('tr[data-order-open]')) {
            e.preventDefault();
            open(e.target.getAttribute('data-order-open'));
        }
    });
    modal.addEventListener('click', function (e) {
        if (e.target === modal || (e.target.closest && e.target.closest('[data-order-close]'))) { close(); }
    });

    // ---- "Create an order" from the card of a user: /admin/orders?new=1&user=ID opens the form filled with that user's contacts
    if (/[?&]new=1(?:&|$)/.test(location.search)) {
        var who = /[?&]user=(\d{1,18})(?:&|$)/.exec(location.search);
        open('/admin/orders/new' + (who ? '?user=' + who[1] : ''));
    }

    // ---- the form
    function init(form) {
        if (!form) { return; }
        var fmt = {};
        try { fmt = JSON.parse(form.getAttribute('data-fmt') || '{}'); } catch (e) { /* default format */ }
        var editable = form.getAttribute('data-editable') === '1';
        var tbody = form.querySelector('[data-order-lines]');
        var empty = form.querySelector('[data-order-no-lines]');
        var subtotalEl = form.querySelector('[data-order-subtotal]');
        var formError = form.querySelector('[data-form-error]');
        var country = form.querySelector('[data-order-country]');
        var phone = form.querySelector('[data-order-phone]');

        function money(n) {
            var d = typeof fmt.decimals === 'number' ? fmt.decimals : 2, neg = n < 0;
            var parts = Math.abs(n).toFixed(d).split('.');
            var num = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, fmt.thousands || ',') + (d > 0 ? (fmt.decimal || '.') + parts[1] : '');
            var gap = fmt.space ? ' ' : '', sym = fmt.symbol || '';
            return (neg ? '-' : '') + (fmt.position === 'after' ? num + gap + sym : sym + gap + num);
        }
        function num(v) { v = String(v).replace(',', '.').trim(); return /^\d{1,10}(\.\d{1,2})?$/.test(v) ? parseFloat(v) : NaN; }
        function val(row, f) { return row.querySelector('[data-f="' + f + '"]'); }

        function recalc() {
            var sum = 0, rows = tbody.querySelectorAll('[data-line]');
            rows.forEach(function (row) {
                var p = num(val(row, 'price').value), q = parseInt(val(row, 'quantity').value, 10);
                var line = (isNaN(p) || isNaN(q)) ? NaN : Math.round(p * 100) * q / 100;
                row.querySelector('[data-line-total]').textContent = isNaN(line) ? '—' : money(line);
                if (!isNaN(line)) { sum += line; }
            });
            if (subtotalEl) { subtotalEl.textContent = money(sum); }
            if (empty) { empty.classList.toggle('hidden', rows.length > 0); }
        }

        function showErrors(errors) {
            form.querySelectorAll('[data-error-for]').forEach(function (p) { p.classList.add('hidden'); p.textContent = ''; });
            formError.classList.add('hidden');
            formError.textContent = '';
            Object.keys(errors || {}).forEach(function (k) {
                var p = form.querySelector('[data-error-for="' + k + '"]');
                if (p) { p.textContent = errors[k]; p.classList.remove('hidden'); } else { formError.textContent += (formError.textContent ? ' ' : '') + errors[k]; formError.classList.remove('hidden'); }
            });
            var first = form.querySelector('[data-error-for]:not(.hidden), [data-form-error]:not(.hidden)');
            if (first && first.scrollIntoView) { first.scrollIntoView({ block: 'center' }); }
        }

        function fail(message) { formError.textContent = message; formError.classList.remove('hidden'); }

        if (phone && window.PhoneMask && country) {
            var bound = window.PhoneMask.bind(phone, function () { return country.value; });
            bound.update();
            country.addEventListener('change', function () { bound.update(); });
        }

        tbody.addEventListener('input', recalc);
        tbody.addEventListener('click', function (e) {
            var b = e.target.closest ? e.target.closest('[data-line-remove]') : null;
            if (b) { b.closest('[data-line]').remove(); recalc(); }
        });

        var delivery = form.querySelector('[data-order-delivery]'), cost = form.querySelector('[data-order-delivery-cost]');
        if (delivery && cost && delivery.tagName === 'SELECT') {
            delivery.addEventListener('change', function () { var o = delivery.options[delivery.selectedIndex]; cost.value = o && o.getAttribute('data-price') ? o.getAttribute('data-price') : '0.00'; });
        }

        // add a product: search by name / SKU
        var search = form.querySelector('[data-order-search]'), results = form.querySelector('[data-order-results]'), timer = null, seq = 0;
        function hideResults() { if (results) { results.classList.add('hidden'); results.innerHTML = ''; } }
        function addLine(item) {
            var existing = tbody.querySelector('[data-line][data-variant="' + item.variant_id + '"]');
            if (existing) { var q = val(existing, 'quantity'); q.value = String((parseInt(q.value, 10) || 0) + 1); recalc(); return; }
            var tr = document.createElement('tr');
            tr.className = 'border-b border-slate-100 last:border-0';
            tr.setAttribute('data-line', '');
            tr.setAttribute('data-variant', item.variant_id);
            var cls = 'block w-full rounded-md border border-slate-300 px-3 py-2 text-sm text-slate-900 focus:outline-none focus:ring-2 focus:ring-blue-500';
            var td = document.createElement('td'); td.className = 'px-3 py-2';
            var h = document.createElement('input'); h.type = 'hidden'; h.setAttribute('data-f', 'variant_id'); h.value = item.variant_id; td.appendChild(h);
            var n = document.createElement('span'); n.className = 'font-medium text-slate-900 break-words'; n.textContent = item.name; td.appendChild(n);
            if (item.options && item.options.length) { var o = document.createElement('span'); o.className = 'block text-xs text-slate-500 break-words'; o.textContent = item.options.join(', '); td.appendChild(o); }
            var s = document.createElement('span'); s.className = 'block text-xs text-slate-400 break-all'; s.textContent = item.sku; td.appendChild(s);
            tr.appendChild(td);
            [['price', item.price, 'decimal', 13], ['quantity', '1', 'numeric', 4]].forEach(function (c) {
                var cell = document.createElement('td'); cell.className = 'px-3 py-2';
                var i = document.createElement('input'); i.type = 'text'; i.setAttribute('inputmode', c[2]); i.setAttribute('data-f', c[0]); i.value = c[1]; i.maxLength = c[3]; i.className = cls;
                cell.appendChild(i); tr.appendChild(cell);
            });
            var tot = document.createElement('td'); tot.className = 'px-3 py-2 text-right whitespace-nowrap text-slate-900'; tot.setAttribute('data-line-total', ''); tr.appendChild(tot);
            var rm = document.createElement('td'); rm.className = 'px-2 py-2 text-right';
            var b = document.createElement('button'); b.type = 'button'; b.setAttribute('data-line-remove', ''); b.innerHTML = '&times;';
            b.className = 'rounded-md p-1 text-xl leading-none text-slate-400 hover:text-red-600 focus:outline-none focus:ring-2 focus:ring-red-500'; rm.appendChild(b); tr.appendChild(rm);
            tbody.appendChild(tr);
            recalc();
        }
        if (search && results) {
            search.addEventListener('input', function () {
                clearTimeout(timer);
                var q = search.value.trim();
                if (q.length < 2) { hideResults(); return; }
                timer = setTimeout(function () {
                    var my = ++seq;
                    fetch('/admin/orders/products?q=' + encodeURIComponent(q), { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
                        .then(function (r) { if (!r.ok) { throw new Error('http'); } return r.json(); })
                        .then(function (d) {
                            if (my !== seq) { return; }
                            results.innerHTML = '';
                            (d.rows || []).forEach(function (item) {
                                var li = document.createElement('li'); li.setAttribute('role', 'option'); li.tabIndex = 0;
                                li.className = 'cursor-pointer px-3 py-2 hover:bg-slate-50 focus:bg-slate-50 focus:outline-none';
                                var a = document.createElement('span'); a.className = 'block font-medium text-slate-900 break-words'; a.textContent = item.name + (item.options && item.options.length ? ' (' + item.options.join(', ') + ')' : ''); li.appendChild(a);
                                var m = document.createElement('span'); m.className = 'block text-xs text-slate-500'; m.textContent = item.sku + ' · ' + item.price + ' · ' + item.available; li.appendChild(m);
                                function pick() { addLine(item); search.value = ''; hideResults(); search.focus(); }
                                li.addEventListener('click', pick);
                                li.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); pick(); } });
                                results.appendChild(li);
                            });
                            if (!results.children.length) { var none = document.createElement('li'); none.className = 'px-3 py-2 text-slate-500'; none.textContent = text(modal, 'none'); results.appendChild(none); }
                            results.classList.remove('hidden');
                        })
                        .catch(function () { hideResults(); });
                }, 250);
            });
            search.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); } });
        }

        // shipments and deleting
        form.addEventListener('click', function (e) {
            var r = e.target.closest ? e.target.closest('[data-shipment-retry]') : null;
            if (r) { post(r.getAttribute('data-shipment-retry'), r, function (d) { if (d.ok) { open(form.action); } else { fail(d.message || text(modal, 'error')); } }); return; }
            var f = e.target.closest ? e.target.closest('[data-payment-refund]') : null;
            if (f) {
                var box = f.closest('[data-payment-refund-box]');
                var field = box ? box.querySelector('[data-payment-refund-amount]') : null;
                var amount = field ? field.value.trim() : '';
                if (window.confirm((f.getAttribute('data-confirm') || '').replace(':amount', amount))) {
                    post(f.getAttribute('data-payment-refund'), f, function (res) { if (res.ok) { open(form.action); } else { fail(res.message || text(modal, 'error')); } }, { amount: amount });
                }
                return;
            }
            var d = e.target.closest ? e.target.closest('[data-order-delete]') : null;
            if (d && window.confirm(text(modal, 'confirm-delete'))) {
                post(d.getAttribute('data-order-delete'), d, function (res) { if (res.ok) { location.href = res.redirect || '/admin/orders'; } else { fail(res.message || text(modal, 'error')); } });
            }
        });

        function post(url, button, done, extra) {
            if (button) { button.disabled = true; }
            var data = new FormData();
            form.querySelectorAll('input[type=hidden]:not([data-f])').forEach(function (i) { data.append(i.name, i.value); });
            if (extra) { Object.keys(extra).forEach(function (k) { data.append(k, extra[k]); }); }
            return send(url, data).then(done).then(function () { if (button) { button.disabled = false; } }, function () { if (button) { button.disabled = false; } fail(text(modal, 'error')); });
        }
        function send(url, data) {
            return fetch(url, { method: 'POST', body: data, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
                .then(function (r) { return r.json().catch(function () { return { ok: false }; }); });
        }

        form.addEventListener('submit', function (e) {
            e.preventDefault();
            var data = new FormData(form);
            if (editable) {
                tbody.querySelectorAll('[data-line]').forEach(function (row, i) {
                    ['variant_id', 'price', 'quantity'].forEach(function (f) { data.append('lines[' + i + '][' + f + ']', val(row, f).value); });
                });
            }
            var submit = form.querySelector('button[type=submit]');
            submit.disabled = true;
            send(form.getAttribute('action'), data).then(function (d) {
                submit.disabled = false;
                if (d.ok) { location.href = d.redirect || '/admin/orders'; return; }
                showErrors(d.errors || {});
                if (!d.errors) { fail(text(modal, 'error')); }
            }).catch(function () { submit.disabled = false; fail(text(modal, 'error')); });
        });

        recalc();
    }
})();
