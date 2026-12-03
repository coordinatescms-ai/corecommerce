/*
 * Phone input with the mask from the shop's settings (Settings → General: the general mask and the masks by country).
 *   PhoneMask.bind(input, getCountry)   getCountry() -> ISO code of the buyer's country; the returned .update() is called when it changes.
 * "#" is one digit, other characters are shown as they are: "+38 (###) ###-##-##". Digits written in the mask ("38") are put in by the field.
 * The mask of a country is asked from the server (GET /geo/phone/{ISO}, cached for the page's life); without a mask the field stays free.
 * Pasted numbers in any common form are recognised. The same rules run on the server (App\Support\PhoneMask), which has the last word.
 */
(function (global) {
    'use strict';

    var cache = {};

    function load(country) {
        country = String(country || '').toUpperCase();
        if (!/^[A-Z]{2}$/.test(country)) { return Promise.resolve(null); }
        if (!cache[country]) {
            cache[country] = fetch('/geo/phone/' + country, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
                .then(function (r) { if (!r.ok) { throw new Error('http ' + r.status); } return r.json(); })
                .then(function (d) { return d && typeof d.mask === 'string' && d.mask.indexOf('#') >= 0 ? d.mask : null; })
                .catch(function () { delete cache[country]; return null; });
        }
        return cache[country];
    }

    function places(mask) { return mask.split('#').length - 1; }

    /** the digits for the "#" places found in what was typed or pasted; digits fixed in the mask are skipped when they are there */
    function parse(mask, raw) {
        var all = String(raw).replace(/\D+/g, ''), pos = 0, digits = '', max = places(mask);
        for (var i = 0; i < mask.length; i++) {
            var c = mask.charAt(i);
            if (c === '#') {
                if (pos < all.length && digits.length < max) { digits += all.charAt(pos++); }
            } else if (/\d/.test(c) && pos < all.length && all.charAt(pos) === c && digits.length < max) {
                pos++;
            }
        }
        return digits;
    }

    /** "5012" -> "+38 (501) 2"; nothing typed -> the fixed beginning of the mask ("+38 (") */
    function format(mask, digits) {
        if (digits === '') { var at = mask.indexOf('#'); return at < 0 ? mask : mask.slice(0, at); }
        var out = '', n = 0;
        for (var i = 0; i < mask.length && n < digits.length; i++) {
            out += mask.charAt(i) === '#' ? digits.charAt(n++) : mask.charAt(i);
        }
        return out;
    }

    function bind(input, getCountry) {
        var mask = null, current = null;

        function apply(raw) {
            if (!mask) { return; }
            var caret = input.selectionStart, atEnd = caret === null || caret >= raw.length;
            var before = atEnd ? 0 : parse(mask, raw.slice(0, caret)).length;
            var digits = parse(mask, raw), text = format(mask, digits);
            if (input.value !== text) { input.value = text; }
            if (document.activeElement === input) {
                var pos = text.length;
                if (!atEnd) {
                    var seen = 0, start = format(mask, '').length;
                    pos = start;
                    for (var i = start; i < text.length && seen < before; i++) { if (/\d/.test(text.charAt(i)) && mask.charAt(i) === '#') { seen++; } pos = i + 1; }
                }
                try { input.setSelectionRange(pos, pos); } catch (e) { /* not supported for this input */ }
            }
        }

        function update() {
            var country = String(getCountry() || '').toUpperCase();
            if (country === current && current !== null) { return Promise.resolve(); }
            current = country;
            var old = mask, digits = mask && input.value !== '' ? parse(mask, input.value) : null;
            return load(country).then(function (m) {
                if (country !== current) { return; }
                mask = m;
                if (!mask) { input.removeAttribute('placeholder'); input.removeAttribute('maxlength'); return; }
                input.placeholder = mask.replace(/#/g, '0');
                input.maxLength = mask.length;
                if (input.value !== '') { apply(old && digits !== null ? format(mask, digits.slice(0, places(mask))) : input.value); }
            });
        }

        input.addEventListener('input', function () { apply(input.value); });
        input.addEventListener('focus', function () { if (mask && input.value === '') { input.value = format(mask, ''); try { input.setSelectionRange(input.value.length, input.value.length); } catch (e) { /* ignore */ } } });
        input.addEventListener('blur', function () { if (mask && input.value === format(mask, '')) { input.value = ''; } });

        return { update: update };
    }

    global.PhoneMask = { bind: bind, parse: parse, format: format };
})(window);
