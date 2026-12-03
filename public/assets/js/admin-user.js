/*
 * "CRM of a user" page of the admin panel:
 *  - the cart is asked again every few seconds (only while the tab is visible) and redrawn with textContent, never as HTML;
 *  - the "reason" field of the edit form appears (and is required) only when the role is changed.
 */
(function () {
    'use strict';

    function text(tag, value, cls) {
        var el = document.createElement(tag);
        el.textContent = value;
        if (cls) { el.className = cls; }
        return el;
    }

    function initCart(box) {
        var url = box.getAttribute('data-url');
        var seconds = Math.max(5, parseInt(box.getAttribute('data-interval'), 10) || 15);
        var body = box.querySelector('[data-cart-body]');
        var note = box.querySelector('[data-cart-note]');
        var noteText = note ? note.textContent : '';
        var version = null;
        var busy = false;

        function draw(data) {
            var fresh;
            if (!data.lines.length) {
                fresh = text('p', box.getAttribute('data-empty'), 'text-sm text-slate-500');
            } else {
                fresh = document.createElement('ul');
                fresh.className = 'space-y-1 text-sm';
                data.lines.forEach(function (line) {
                    var li = text('li', line.name, 'break-words');
                    if (line.options && line.options.length) { li.appendChild(text('span', ' (' + line.options.join(', ') + ')', 'text-slate-500')); }
                    li.appendChild(document.createTextNode(' ×' + line.quantity + ' — ' + line.total));
                    fresh.appendChild(li);
                });
                fresh.appendChild(text('li', box.getAttribute('data-total-label') + ': ' + data.total, 'pt-1 font-semibold text-slate-900'));
            }
            fresh.setAttribute('data-cart-body', '');
            body.replaceWith(fresh);
            body = fresh;
        }

        function tick() {
            if (busy || document.hidden) { return; }
            busy = true;
            fetch(url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin', cache: 'no-store' })
                .then(function (r) { if (!r.ok) { throw new Error('http ' + r.status); } return r.json(); })
                .then(function (data) {
                    if (data.version !== version) { draw(data); version = data.version; }
                    if (note) { note.textContent = noteText; note.className = 'mt-2 text-xs text-slate-400'; }
                })
                .catch(function () {
                    if (note) { note.textContent = box.getAttribute('data-error'); note.className = 'mt-2 text-xs text-red-600'; }
                })
                .then(function () { busy = false; });
        }

        // The first answer is drawn once; after that the page changes only when the cart does.
        tick();
        setInterval(tick, seconds * 1000);
        document.addEventListener('visibilitychange', function () { if (!document.hidden) { tick(); } });
    }

    function initForm(form) {
        var original = form.getAttribute('data-original-role');
        var select = form.querySelector('[name="role"]:not([type="hidden"])');
        var wrap = form.querySelector('[data-reason-wrap]');
        var reason = form.querySelector('[name="reason"]');
        var error = reason ? document.getElementById(reason.id + '-error') : null;

        function sync() {
            if (!select || !wrap) { return; }
            wrap.classList.toggle('hidden', select.value === original);
        }

        if (select) { select.addEventListener('change', sync); }
        sync();

        form.addEventListener('submit', function (event) {
            if (select && reason && select.value !== original && reason.value.trim().length < 3) {
                event.preventDefault();
                if (error) { error.textContent = form.getAttribute('data-msg-reason'); error.classList.remove('hidden'); }
                reason.setAttribute('aria-invalid', 'true');
                reason.focus();
            }
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        var cart = document.querySelector('[data-user-cart]');
        var form = document.querySelector('[data-user-form]');
        if (cart) { initCart(cart); }
        if (form) { initForm(form); }
    });
}());
