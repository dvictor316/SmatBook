(() => {
    'use strict';

    const button = document.querySelector('.store-menu-toggle');
    const menu = document.getElementById('store-navigation');
    if (!button || !menu) {
        document.documentElement.classList.remove('store-nav-enhanced');
        return;
    }

    const cartLink = document.querySelector('[data-store-cart-storage]');
    const updateCartBadge = () => {
        if (!cartLink) return;

        const badge = cartLink.querySelector('.store-cart-badge');
        try {
            const items = JSON.parse(localStorage.getItem(cartLink.dataset.storeCartStorage) || '[]');
            const count = (Array.isArray(items) ? items : []).reduce((total, item) => {
                const quantity = Number(item?.quantity);
                return total + (Number.isFinite(quantity) && quantity > 0 ? quantity : 0);
            }, 0);
            badge.textContent = String(Number(count.toFixed(6)));
            badge.hidden = count <= 0;
        } catch {
            badge.hidden = true;
        }
    };
    updateCartBadge();
    window.addEventListener('pageshow', updateCartBadge);
    window.addEventListener('storage', updateCartBadge);

    const compact = window.matchMedia('(max-width: 767px)');
    const setOpen = (open) => {
        const expanded = compact.matches && open;
        menu.classList.toggle('is-open', expanded);
        button.setAttribute('aria-expanded', String(expanded));
        button.setAttribute('aria-label', expanded ? 'Close store navigation' : 'Open store navigation');
    };

    button.addEventListener('click', () => setOpen(button.getAttribute('aria-expanded') !== 'true'));
    menu.addEventListener('click', (event) => {
        if (event.target.closest('a[href]')) setOpen(false);
    });
    document.addEventListener('click', (event) => {
        if (!menu.contains(event.target) && !button.contains(event.target)) setOpen(false);
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && button.getAttribute('aria-expanded') === 'true') {
            setOpen(false);
            button.focus();
        }
    });
    compact.addEventListener('change', () => setOpen(false));
    window.addEventListener('pageshow', () => setOpen(false));
})();
