/*
 * Searchable lists of a delivery service (cities, warehouses) on checkout.
 *   DestDirectory.init(form, texts)   texts: {type, first, loading, empty, error}
 * Markup (see checkout.twig): <div data-dir data-method data-field data-depends data-label>
 *     <input data-dir-input> (what the buyer sees, has no name) + <input type=hidden name="dest[field]"> (the id) + <input type=hidden name="dest[field_name]"> (the name).
 * The id is set only by choosing an item of the list; editing the text clears it. The server checks the id again.
 */
(function (global) {
    'use strict';

    function init(form, texts) {
        var box, seq = 0;

        form.querySelectorAll('[data-dir]').forEach(function (root) { setup(root); });

        function hidden(root, key) { return form.querySelector('[name="dest[' + key + ']"][data-for="' + root.getAttribute('data-method') + '"]'); }

        function setup(root) {
            var method = root.getAttribute('data-method'), field = root.getAttribute('data-field'), depends = root.getAttribute('data-depends'), label = root.getAttribute('data-label');
            var input = root.querySelector('[data-dir-input]'), list = root.querySelector('[data-dir-list]'), note = root.querySelector('[data-dir-note]');
            var id = hidden(root, field), name = label ? hidden(root, label) : null, parent = null, timer = null, items = [], active = -1, mine = 0;

            if (depends) {
                parent = hidden(root, depends);
                // the dependent list follows its parent: a new city empties the warehouse
                form.addEventListener('dir:changed', function (ev) {
                    if (ev.detail.method === method && ev.detail.field === depends) { clear(false); sync(); }
                });
            }

            function sync() {
                var blocked = parent !== null && parent.value === '';
                input.disabled = blocked;
                input.placeholder = blocked ? texts.first : texts.type;
            }

            function clear(notify) {
                var had = id.value !== '';
                id.value = ''; if (name) { name.value = ''; } input.value = '';
                close();
                if (had && notify) { announce(); }
            }

            function announce() {
                id.dispatchEvent(new Event('change', { bubbles: true }));
                form.dispatchEvent(new CustomEvent('dir:changed', { detail: { method: method, field: field } }));
            }

            function close() { list.classList.add('hidden'); input.setAttribute('aria-expanded', 'false'); input.removeAttribute('aria-activedescendant'); active = -1; }

            function show(message) {
                list.innerHTML = '';
                if (message) {
                    var li = document.createElement('li'); li.className = 'px-3 py-3 text-sm text-gray-500'; li.textContent = message; list.appendChild(li);
                } else {
                    items.forEach(function (item, i) {
                        var li = document.createElement('li');
                        li.id = root.id + '-o' + i; li.setAttribute('role', 'option'); li.setAttribute('aria-selected', 'false');
                        li.className = 'px-3 py-3 text-sm text-gray-800 cursor-pointer hover:bg-indigo-50';
                        li.textContent = item.name;
                        li.addEventListener('mousedown', function (ev) { ev.preventDefault(); choose(i); });
                        list.appendChild(li);
                    });
                }
                list.classList.remove('hidden'); input.setAttribute('aria-expanded', 'true');
            }

            function mark(i) {
                var nodes = list.querySelectorAll('[role=option]');
                nodes.forEach(function (n, k) { n.classList.toggle('bg-indigo-50', k === i); n.setAttribute('aria-selected', k === i ? 'true' : 'false'); });
                active = i;
                if (nodes[i]) { input.setAttribute('aria-activedescendant', nodes[i].id); if (nodes[i].scrollIntoView) { nodes[i].scrollIntoView({ block: 'nearest' }); } }
            }

            function choose(i) {
                var item = items[i];
                if (!item) { return; }
                id.value = item.id; if (name) { name.value = item.name; } input.value = item.name;
                close(); announce();
            }

            function search() {
                var run = ++mine;
                show(texts.loading);
                var url = '/delivery/directory?method=' + encodeURIComponent(method) + '&field=' + encodeURIComponent(field) + '&q=' + encodeURIComponent(id.value === '' ? input.value : '') +
                    (parent ? '&ctx=' + encodeURIComponent(parent.value) : '');
                fetch(url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
                    .then(function (r) { return r.json().then(function (d) { return { ok: r.ok, data: d }; }); })
                    .then(function (r) {
                        if (run !== mine) { return; }
                        if (!r.ok) { items = []; show(r.data && r.data.error ? r.data.error : texts.error); return; }
                        items = Array.isArray(r.data.items) ? r.data.items : [];
                        if (items.length === 0) { show(texts.empty); } else { show(null); mark(0); }
                    })
                    .catch(function () { if (run === mine) { items = []; show(texts.error); } });
            }

            input.addEventListener('input', function () {
                if (id.value !== '') { id.value = ''; if (name) { name.value = ''; } announce(); }   // typing again = choosing again
                clearTimeout(timer); timer = setTimeout(search, 200);
            });
            input.addEventListener('focus', function () { if (!input.disabled && id.value === '') { search(); } });
            input.addEventListener('blur', function () { setTimeout(function () { close(); if (id.value === '') { input.value = ''; } }, 120); });
            input.addEventListener('keydown', function (ev) {
                var open = !list.classList.contains('hidden') && items.length > 0;
                if (ev.key === 'ArrowDown') { ev.preventDefault(); if (!open) { search(); } else { mark(Math.min(items.length - 1, active + 1)); } }
                else if (ev.key === 'ArrowUp' && open) { ev.preventDefault(); mark(Math.max(0, active - 1)); }
                else if (ev.key === 'Enter' && open) { ev.preventDefault(); choose(Math.max(0, active)); }
                else if (ev.key === 'Escape') { close(); }
            });
            sync();
        }
    }

    global.DestDirectory = { init: init };
})(window);
