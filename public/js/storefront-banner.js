/*
 * Rotating banner.
 *
 * The client's brief: dynamic, but slow enough not to distract. So the interval
 * comes from the server rather than being hard coded here, it crossfades rather
 * than slides, and three things stop it outright:
 *
 *   - a reduced motion preference, in which case it never starts
 *   - the pointer resting on it, so reading is never interrupted
 *   - the tab being hidden, so it is not spinning in the background
 *
 * No dependencies. A banner that needs a framework to hold still is a banner that
 * breaks when the framework does not load.
 */
(function () {
    'use strict';

    var banners = document.querySelectorAll('.dv-banner[data-rotate]');

    if (!banners.length) {
        return;
    }

    // Asked for less motion? Leave the first slide up and do nothing further.
    var stillness = window.matchMedia('(prefers-reduced-motion: reduce)');

    banners.forEach(function (banner) {
        var slides = banner.querySelectorAll('.dv-banner-slide');
        var dots = banner.querySelectorAll('.dv-banner-dot');
        var interval = parseInt(banner.dataset.rotate, 10) || 8000;
        var current = 0;
        var timer = null;

        if (slides.length < 2) {
            return;
        }

        function show(index) {
            current = (index + slides.length) % slides.length;

            slides.forEach(function (slide, i) {
                var on = i === current;
                slide.classList.toggle('is-on', on);

                // Hidden slides are taken out of the reading order rather than left
                // stacked underneath for a screen reader to wade through.
                if (on) {
                    slide.removeAttribute('aria-hidden');
                } else {
                    slide.setAttribute('aria-hidden', 'true');
                }
            });

            dots.forEach(function (dot, i) {
                dot.classList.toggle('is-on', i === current);
                dot.setAttribute('aria-selected', i === current ? 'true' : 'false');
            });
        }

        function start() {
            if (stillness.matches || timer) {
                return;
            }

            timer = window.setInterval(function () {
                show(current + 1);
            }, interval);
        }

        function stop() {
            window.clearInterval(timer);
            timer = null;
        }

        dots.forEach(function (dot) {
            dot.addEventListener('click', function () {
                stop();
                show(parseInt(dot.dataset.slide, 10) || 0);
                start();
            });
        });

        // Reading should never be interrupted by the thing being read.
        banner.addEventListener('mouseenter', stop);
        banner.addEventListener('mouseleave', start);
        banner.addEventListener('focusin', stop);
        banner.addEventListener('focusout', start);

        document.addEventListener('visibilitychange', function () {
            document.hidden ? stop() : start();
        });

        // A preference can change while the page is open.
        if (typeof stillness.addEventListener === 'function') {
            stillness.addEventListener('change', function () {
                stillness.matches ? stop() : start();
            });
        }

        start();
    });
})();
