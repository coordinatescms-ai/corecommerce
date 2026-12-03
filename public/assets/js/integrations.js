// Settings → Integrations: every integration block (a <section> with a header and a body, put into the page by a plugin)
// becomes a collapsible row, so the page stays short however many integrations are installed.
// Plugins need no changes: the first child of a <section> is the header, the next one is the body.
// A section whose id starts with "<id of an earlier section>-" is moved inside that section (e.g. "hotline-bids" into "hotline").
// Opened on load: the section named in the address (#hash), sections with a form error, and those opened last time.
(function () {
    'use strict';

    var list = document.getElementById('integrations-list');
    if (!list) {
        return;
    }

    var KEY = 'cc.integrations.open';
    var sections = [];
    var toolbar = document.getElementById('integrations-toolbar');

    function load() {
        try {
            var data = JSON.parse(window.localStorage.getItem(KEY) || '[]');
            return Array.isArray(data) ? data : [];
        } catch (e) {
            return [];
        }
    }

    function save() {
        try {
            window.localStorage.setItem(KEY, JSON.stringify(sections.filter(function (s) { return s.isOpen(); }).map(function (s) { return s.id; })));
        } catch (e) { /* storage may be blocked: the state is just not remembered */ }
    }

    function chevron() {
        var ns = 'http://www.w3.org/2000/svg';
        var svg = document.createElementNS(ns, 'svg');
        var path = document.createElementNS(ns, 'path');
        svg.setAttribute('viewBox', '0 0 20 20');
        svg.setAttribute('width', '20');
        svg.setAttribute('height', '20');
        svg.setAttribute('fill', 'currentColor');
        svg.setAttribute('aria-hidden', 'true');
        path.setAttribute('fill-rule', 'evenodd');
        path.setAttribute('clip-rule', 'evenodd');
        path.setAttribute('d', 'M5.23 7.21a.75.75 0 011.06.02L10 11.17l3.71-3.94a.75.75 0 111.08 1.04l-4.25 4.5a.75.75 0 01-1.08 0l-4.25-4.5a.75.75 0 01.02-1.06z');
        svg.appendChild(path);
        svg.style.transition = 'transform 150ms';
        svg.style.flex = 'none';

        return svg;
    }

    function enhance(section) {
        var header = section.firstElementChild;
        var body = header ? header.nextElementSibling : null;
        if (!header || !body) {
            return null;
        }

        var id = section.id || '';
        var icon = chevron();
        var spacer = document.createElement('span');
        spacer.style.marginLeft = 'auto';
        spacer.style.color = '#64748b';
        spacer.style.display = 'inline-flex';
        spacer.appendChild(icon);
        header.appendChild(spacer);

        if (!body.id) {
            body.id = (id || 'integration') + '-body';
        }
        header.setAttribute('role', 'button');
        header.setAttribute('tabindex', '0');
        header.setAttribute('aria-controls', body.id);
        header.style.cursor = 'pointer';

        var api = {
            id: id,
            section: section,
            isOpen: function () { return !body.hidden; },
            set: function (open) {
                body.hidden = !open;
                header.setAttribute('aria-expanded', open ? 'true' : 'false');
                icon.style.transform = open ? 'rotate(180deg)' : 'none';
                header.style.borderBottomWidth = open ? '' : '0';
            }
        };

        function toggle(e) {
            if (e.target.closest && e.target.closest('a, button, input, select, textarea, label') && e.target !== header) {
                return;
            }
            api.set(!api.isOpen());
            save();
        }

        header.addEventListener('click', toggle);
        header.addEventListener('keydown', function (e) {
            if ((e.key === 'Enter' || e.key === ' ') && e.target === header) {
                e.preventDefault();
                toggle(e);
            }
        });

        return api;
    }

    var top = [];
    Array.prototype.slice.call(list.children).forEach(function (el) {
        if (el.tagName !== 'SECTION') {
            return;
        }

        var parent = null;
        top.forEach(function (p) {
            if (el.id && p.id && el.id.indexOf(p.id + '-') === 0) {
                parent = p;
            }
        });

        if (parent) {
            var inner = parent.firstElementChild ? parent.firstElementChild.nextElementSibling : null;
            if (inner) {
                inner.appendChild(el);
            }
        } else {
            top.push(el);
        }
    });

    Array.prototype.slice.call(list.querySelectorAll('section')).forEach(function (section) {
        var api = enhance(section);
        if (api) {
            sections.push(api);
        }
    });

    var remembered = load();

    function reveal(target) {
        var node = target;
        while (node && node !== list) {
            if (node.tagName === 'SECTION') {
                sections.forEach(function (s) {
                    if (s.section === node) {
                        s.set(true);
                    }
                });
            }
            node = node.parentElement;
        }
    }

    sections.forEach(function (s) {
        var hasError = Array.prototype.some.call(s.section.querySelectorAll('.text-red-600, [role="alert"]'), function (el) {
            return !el.classList.contains('hidden') && el.textContent.trim() !== '';
        });
        s.set(hasError || remembered.indexOf(s.id) !== -1 || sections.length === 1);
    });

    function fromHash() {
        var id = decodeURIComponent((window.location.hash || '').replace(/^#/, ''));
        var target = id ? document.getElementById(id) : null;
        if (target && list.contains(target)) {
            reveal(target);
            save();
            if (target.scrollIntoView) {
                target.scrollIntoView();
            }
        }
    }

    fromHash();
    window.addEventListener('hashchange', fromHash);

    if (toolbar) {
        toolbar.hidden = sections.length < 2;
        toolbar.addEventListener('click', function (e) {
            var button = e.target.closest ? e.target.closest('button[data-integrations]') : null;
            if (!button) {
                return;
            }
            var open = button.dataset.integrations === 'open';
            sections.forEach(function (s) { s.set(open); });
            save();
        });
    }
}());
