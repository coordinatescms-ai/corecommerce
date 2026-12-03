// Replaces inline on*="" handlers (blocked by the Content-Security-Policy) with data attributes:
//   data-confirm-submit="text" on a <form> or a submit <button>: asks before sending
//   data-select-on-focus       on an <input>: selects the text when focused
//   data-autosubmit            on a <select>/<input>: sends its form when the value changes
//   data-copy-from="#id"       on a <button type="button">: copies the value of that field to the clipboard
(function () {
    'use strict';

    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (form.dataset && form.dataset.confirmSubmit && !window.confirm(form.dataset.confirmSubmit)) {
            e.preventDefault();
        }
    }, true);

    document.addEventListener('click', function (e) {
        var button = e.target.closest ? e.target.closest('button[data-confirm-submit], input[type="submit"][data-confirm-submit]') : null;
        if (button && !window.confirm(button.dataset.confirmSubmit)) {
            e.preventDefault();
        }
    }, true);

    document.addEventListener('focusin', function (e) {
        if (e.target.matches && e.target.matches('[data-select-on-focus]')) {
            e.target.select();
        }
    });

    document.addEventListener('click', function (e) {
        var button = e.target.closest ? e.target.closest('button[data-copy-from]') : null;
        var source = button ? document.querySelector(button.dataset.copyFrom) : null;
        if (!source) {
            return;
        }
        source.select();
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(source.value).catch(function () { document.execCommand('copy'); });
        } else {
            document.execCommand('copy');
        }
    });

    document.addEventListener('change', function (e) {
        if (e.target.matches && e.target.matches('[data-autosubmit]') && e.target.form) {
            e.target.form.submit();
        }
    });
}());
