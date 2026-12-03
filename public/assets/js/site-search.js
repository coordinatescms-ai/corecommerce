/*
 * Site search autocomplete (ARIA combobox). Markup: themes/default/views/_search_form.twig,
 * the list is HTML rendered by the server (/search/suggest), so everything in it is already escaped.
 *
 * Keyboard: Down/Up move through the list, Home/End jump, Enter opens the chosen item (or searches),
 * Escape closes the list (a second Escape clears the field). Without JavaScript the form is an ordinary GET /search.
 */
(function () {
    'use strict';

    var DELAY = 180;
    var cache = new Map();

    function init(form) {
        var input = form.querySelector('input[name="q"]');
        var panel = form.querySelector('[data-search-panel]');
        var clear = form.querySelector('[data-search-clear]');
        var status = form.querySelector('[data-search-status]');
        var url = form.getAttribute('data-suggest-url');
        var min = parseInt(form.getAttribute('data-min'), 10) || 2;
        var timer = null;
        var controller = null;
        var active = -1;
        var lastQuery = null;

        if (!input || !panel || !url) {
            return;
        }

        function options() {
            return Array.prototype.slice.call(panel.querySelectorAll('[data-search-option]'));
        }

        function open() {
            panel.hidden = false;
            input.setAttribute('aria-expanded', 'true');
        }

        function close() {
            panel.hidden = true;
            input.setAttribute('aria-expanded', 'false');
            input.removeAttribute('aria-activedescendant');
            setActive(-1);
        }

        function setActive(index) {
            var list = options();

            list.forEach(function (el, i) {
                el.setAttribute('data-active', i === index ? 'true' : 'false');
                el.setAttribute('aria-selected', i === index ? 'true' : 'false');
            });
            active = index;

            if (index >= 0 && list[index]) {
                input.setAttribute('aria-activedescendant', list[index].id);
                list[index].scrollIntoView({block: 'nearest'});
            } else {
                input.removeAttribute('aria-activedescendant');
            }
        }

        function show(html) {
            panel.innerHTML = html;
            panel.setAttribute('role', 'listbox');
            options().forEach(function (el, i) {
                el.id = input.id + '-opt-' + i;
            });

            var message = panel.querySelector('[data-status]');
            status.textContent = message ? message.getAttribute('data-status') : '';
            setActive(-1);

            if (html === '') {
                close();
                return;
            }

            open();
        }

        function toggleClear() {
            if (clear) {
                clear.hidden = input.value === '';
            }
        }

        function load() {
            var value = input.value.trim().replace(/\s+/g, ' ');

            if (value.replace(/ /g, '').length < min) {
                lastQuery = null;
                show('');
                return;
            }

            if (value === lastQuery && !panel.hidden) {
                return;
            }

            lastQuery = value;

            if (cache.has(value)) {
                show(cache.get(value));
                return;
            }

            if (controller) {
                controller.abort();
            }

            controller = typeof AbortController === 'function' ? new AbortController() : null;

            fetch(url + '?q=' + encodeURIComponent(value), {
                headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
                credentials: 'same-origin',
                signal: controller ? controller.signal : undefined
            }).then(function (response) {
                return response.ok ? response.json() : Promise.reject(response.status);
            }).then(function (data) {
                if (!data || data.ok !== true || value !== lastQuery) {
                    return;
                }

                if (cache.size > 50) {
                    cache.clear();
                }

                cache.set(value, data.html);
                show(data.html);
            }).catch(function () {
                // Aborted, offline or limited: the list simply stays closed, the form still works as a normal search.
            });
        }

        input.addEventListener('input', function () {
            toggleClear();
            window.clearTimeout(timer);
            timer = window.setTimeout(load, DELAY);
        });

        input.addEventListener('focus', function () {
            if (panel.innerHTML.trim() !== '' && input.value.trim() === lastQuery) {
                open();
            }
        });

        input.addEventListener('keydown', function (event) {
            var list = options();
            var visible = !panel.hidden && list.length > 0;

            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                if (!visible) {
                    if (event.key === 'ArrowDown') {
                        load();
                    }
                    return;
                }

                event.preventDefault();
                var next = event.key === 'ArrowDown' ? active + 1 : active - 1;
                setActive(next >= list.length ? 0 : (next < 0 ? list.length - 1 : next));
            } else if (event.key === 'Home' && visible && active >= 0) {
                event.preventDefault();
                setActive(0);
            } else if (event.key === 'End' && visible && active >= 0) {
                event.preventDefault();
                setActive(list.length - 1);
            } else if (event.key === 'Enter' && visible && active >= 0) {
                event.preventDefault();
                window.location.href = list[active].getAttribute('href');
            } else if (event.key === 'Escape') {
                if (!panel.hidden) {
                    event.preventDefault();
                    close();
                } else if (input.value !== '') {
                    input.value = '';
                    toggleClear();
                }
            }
        });

        // Keep the focus in the field while the list is clicked.
        panel.addEventListener('mousedown', function (event) {
            event.preventDefault();
        });

        panel.addEventListener('mousemove', function (event) {
            var option = event.target.closest ? event.target.closest('[data-search-option]') : null;
            var index = option ? options().indexOf(option) : -1;

            if (index !== -1 && index !== active) {
                setActive(index);
            }
        });

        if (clear) {
            clear.addEventListener('click', function () {
                input.value = '';
                lastQuery = null;
                toggleClear();
                show('');
                input.focus();
            });
        }

        document.addEventListener('click', function (event) {
            if (!form.contains(event.target)) {
                close();
            }
        });

        form.addEventListener('focusout', function () {
            window.setTimeout(function () {
                if (!form.contains(document.activeElement)) {
                    close();
                }
            }, 0);
        });

        form.addEventListener('submit', function (event) {
            if (input.value.trim() === '') {
                event.preventDefault();
                input.focus();
            }
        });

        toggleClear();
    }

    function boot() {
        Array.prototype.forEach.call(document.querySelectorAll('[data-site-search]'), init);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
}());
