/* Home page carousels (Splide). A carousel is a .splide[data-carousel] element; labels come from data-i18n (translation files). */
(function () {
    if (typeof Splide === 'undefined') { return; }
    var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    document.querySelectorAll('.splide[data-carousel]').forEach(function (el) {
        var i18n = {};
        try { i18n = JSON.parse(el.getAttribute('data-i18n') || '{}'); } catch (e) { i18n = {}; }
        var count = el.querySelectorAll('.splide__slide').length;
        var banners = el.getAttribute('data-carousel') === 'banners';
        var options = { i18n: i18n, drag: true, rewind: false, lazyLoad: false };
        // product carousels: the options come from data-splide (Splide reads it itself); with fewer cards than fit, no arrows
        if (!banners) { options.arrows = true; }

        if (banners) {
            options.type = count > 1 ? 'loop' : 'slide';
            options.autoplay = count > 1 && !reduce;
            options.interval = 5000;
            options.pauseOnHover = true;
            options.pauseOnFocus = true;
            options.arrows = count > 1;
            options.pagination = count > 1;
            options.speed = reduce ? 0 : 500;
        }

        var splide = new Splide(el, options);
        // product and category carousels: the arrows are shown only when there are more cards than fit
        function syncArrows() {
            var arrows = el.querySelector('.splide__arrows');
            if (arrows && !banners) { arrows.hidden = !el.classList.contains('is-overflow'); }
        }
        splide.on('mounted overflow resized', syncArrows);
        splide.mount();
        syncArrows();
    });
})();
