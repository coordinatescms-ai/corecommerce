/*
 * Regions of a country, asked from the server every time the country changes (GET /geo/regions/{ISO code}, the language of the page).
 *   GeoRegions.load('US')                      -> Promise of [{code, name}] (cached for the page's life)
 *   GeoRegions.bind(countrySelect, regionSelect, options)
 *       options.prefix       true: option values are "US-CA" (rules), false: "CA" (tax rate)
 *       options.placeholder  text of the first option ("Whole country", "Not chosen yet"); null = no such option (multi-select)
 *       options.note         element for the status text; texts: options.texts {choose, none, loading, error}
 *       options.onChange     optional callback(list) after the list is replaced
 * The page renders the initial list itself (saved values); this script only replaces it when the country changes.
 * Nothing is trusted here: the server validates the submitted region again.
 */
(function (global) {
    'use strict';

    var cache = {};

    function load(country) {
        country = String(country || '').toUpperCase();
        if (!/^[A-Z]{2}$/.test(country)) { return Promise.resolve([]); }
        if (!cache[country]) {
            cache[country] = fetch('/geo/regions/' + country, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
                .then(function (r) { if (!r.ok) { throw new Error('http ' + r.status); } return r.json(); })
                .then(function (data) { return Array.isArray(data.regions) ? data.regions : []; })
                .catch(function (e) { delete cache[country]; throw e; });
        }
        return cache[country];
    }

    function fill(select, list, country, options) {
        var prefix = options.prefix ? country + '-' : '';
        select.innerHTML = '';
        if (options.placeholder !== null && options.placeholder !== undefined) {
            var first = document.createElement('option');
            first.value = ''; first.textContent = options.placeholder;
            select.appendChild(first);
        }
        list.forEach(function (r) {
            var o = document.createElement('option');
            o.value = prefix + r.code; o.textContent = r.name;
            select.appendChild(o);
        });
    }

    function bind(countrySelect, regionSelect, options) {
        options = options || {};
        var texts = options.texts || {};
        var token = 0;

        function note(text) {
            if (!options.note) { return; }
            options.note.textContent = text || '';
            options.note.classList.toggle('hidden', !text);
        }

        function sync() {
            var country = String(countrySelect.value || '').toUpperCase();
            var mine = ++token;
            if (!country) {
                fill(regionSelect, [], '', options);
                regionSelect.disabled = true;
                note(texts.choose);
                if (options.onChange) { options.onChange([]); }
                return;
            }
            regionSelect.disabled = true;
            note(texts.loading);
            load(country).then(function (list) {
                if (mine !== token) { return; }               // the country changed again: ignore the late answer
                fill(regionSelect, list, country, options);
                regionSelect.disabled = list.length === 0;
                note(list.length === 0 ? texts.none : '');
                if (options.onChange) { options.onChange(list); }
            }).catch(function () {
                if (mine !== token) { return; }
                fill(regionSelect, [], country, options);
                regionSelect.disabled = true;
                note(texts.error);
            });
        }

        countrySelect.addEventListener('change', sync);
        return { refresh: sync };
    }

    global.GeoRegions = { load: load, bind: bind };
})(window);
