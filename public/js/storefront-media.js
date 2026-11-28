(() => {
    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');

    document.querySelectorAll('[data-store-media]').forEach((gallery) => {
        const frames = [...gallery.querySelectorAll('[data-media-frame]')];
        if (frames.length === 0) return;

        const thumbs = [...gallery.querySelectorAll('[data-media-index]')];
        const stage = gallery.querySelector('[data-media-stage]');
        const toggle = gallery.querySelector('[data-media-toggle]');
        const photos = frames.map((frame, index) => frame.dataset.mediaFrame === 'image' ? index : -1).filter((index) => index >= 0);
        let active = 0;
        let paused = false;
        let visible = !('IntersectionObserver' in window);
        let hovered = false;
        let timer = null;
        let touchStart;

        gallery.querySelectorAll('[data-media-controls]').forEach((controls) => controls.hidden = false);

        function refreshMotion() {
            window.clearTimeout(timer);
            if (!toggle) return;

            toggle.hidden = reducedMotion.matches;
            const running = !paused && !reducedMotion.matches && visible && !hovered && !document.hidden
                && !gallery.contains(document.activeElement) && frames[active].dataset.mediaFrame === 'image';
            gallery.classList.toggle('is-moving', running);
            toggle.textContent = paused ? 'Play preview' : 'Pause preview';

            if (running && photos.length > 1) {
                timer = window.setTimeout(() => {
                    show(photos[(photos.indexOf(active) + 1) % photos.length]);
                }, 4200);
            }
        }

        function show(index, interactive = false) {
            const next = (index + frames.length) % frames.length;
            if (interactive) paused = true;

            if (next !== active) {
                frames[active].querySelector('video')?.pause();
                frames[active].hidden = true;
                frames[next].hidden = false;
                thumbs[active]?.setAttribute('aria-pressed', 'false');
                thumbs[next]?.setAttribute('aria-pressed', 'true');
                active = next;
                if (interactive && thumbs[active] && thumbs[active] !== document.activeElement) {
                    thumbs[active].scrollIntoView({ block: 'nearest', inline: 'nearest' });
                }
            }

            refreshMotion();
        }

        thumbs.forEach((button, index) => button.addEventListener('click', () => show(index, true)));
        gallery.querySelector('[data-media-prev]')?.addEventListener('click', () => show(active - 1, true));
        gallery.querySelector('[data-media-next]')?.addEventListener('click', () => show(active + 1, true));
        gallery.addEventListener('keydown', (event) => {
            if (event.target.closest('video') || frames.length < 2 || !['ArrowLeft', 'ArrowRight'].includes(event.key)) return;

            event.preventDefault();
            show(active + (event.key === 'ArrowRight' ? 1 : -1), true);
            if (event.target.matches('[data-media-index]')) thumbs[active]?.focus();
        });
        stage.addEventListener('touchstart', (event) => {
            touchStart = event.target.closest('video') ? null : event.changedTouches[0];
        }, { passive: true });
        stage.addEventListener('touchend', (event) => {
            if (!touchStart || frames.length < 2) return;

            const touch = event.changedTouches[0];
            const distance = touch.clientX - touchStart.clientX;
            if (Math.abs(distance) > 48 && Math.abs(distance) > Math.abs(touch.clientY - touchStart.clientY) * 1.5) {
                show(active + (distance < 0 ? 1 : -1), true);
            }
            touchStart = null;
        }, { passive: true });
        gallery.addEventListener('storefront:variant', (event) => {
            const index = thumbs.findIndex((thumb) => thumb.dataset.mediaUrl === event.detail.image);
            if (index >= 0) show(index);
        });

        if (toggle) {
            toggle.addEventListener('click', () => {
                paused = !paused;
                if (!paused && frames[active].dataset.mediaFrame !== 'image') show(photos[0]);
                refreshMotion();
            });
            gallery.addEventListener('mouseenter', () => { hovered = true; refreshMotion(); });
            gallery.addEventListener('mouseleave', () => { hovered = false; refreshMotion(); });
            gallery.addEventListener('focusin', refreshMotion);
            gallery.addEventListener('focusout', () => window.setTimeout(refreshMotion, 0));
            reducedMotion.addEventListener('change', refreshMotion);
            document.addEventListener('visibilitychange', refreshMotion);
            if ('IntersectionObserver' in window) {
                new IntersectionObserver(([entry]) => {
                    visible = entry.isIntersecting;
                    refreshMotion();
                }, { threshold: 0.25 }).observe(gallery);
            }
        }
        refreshMotion();
    });
})();
