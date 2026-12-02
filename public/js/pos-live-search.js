(function () {
    'use strict';

    function initialize() {
        const productInput = document.getElementById('quick-search');
        const customerInput = document.getElementById('customer-search-input');
        const productSelect = document.getElementById('product-select');
        const customerSelect = document.getElementById('customer-select');
        if (!productInput || !customerInput || !productSelect || !customerSelect) return;

        const createMenu = (id) => {
            const menu = document.createElement('div');
            menu.id = id;
            menu.hidden = true;
            menu.setAttribute('role', 'listbox');
            document.body.appendChild(menu);
            return menu;
        };
        const productMenu = createMenu('pos-product-search-suggestions');
        const customerMenu = createMenu('pos-customer-search-suggestions');
        const normalize = (value) => window.PosProductSearch?.normalize(value)
            || String(value || '').toLowerCase().trim().replace(/\s+/g, ' ');

        function closeMenu(input, menu) {
            menu.hidden = true;
            input.setAttribute('aria-expanded', 'false');
        }

        function positionMenu(input, menu) {
            const rect = input.getBoundingClientRect();
            const width = Math.min(Math.max(rect.width, 280), window.innerWidth - 16);
            const left = Math.min(Math.max(8, rect.left), window.innerWidth - width - 8);
            menu.style.top = `${Math.min(rect.bottom + 4, window.innerHeight - 80)}px`;
            menu.style.left = `${left}px`;
            menu.style.width = `${width}px`;
        }

        function openMenu(input, menu) {
            positionMenu(input, menu);
            menu.hidden = false;
            input.setAttribute('aria-expanded', 'true');
        }

        function renderEmpty(menu, message) {
            const empty = document.createElement('div');
            empty.className = 'pos-live-search-empty';
            empty.textContent = message;
            menu.replaceChildren(empty);
        }

        function createOption(menu, name, meta, onSelect, disabled = false) {
            const option = document.createElement('button');
            option.type = 'button';
            option.className = 'pos-live-search-option';
            option.setAttribute('role', 'option');
            option.disabled = disabled;
            const title = document.createElement('span');
            title.className = 'pos-live-search-name';
            title.textContent = name;
            option.appendChild(title);
            if (meta) {
                const detail = document.createElement('span');
                detail.className = 'pos-live-search-meta';
                detail.textContent = meta;
                option.appendChild(detail);
            }
            option.addEventListener('pointerdown', (event) => event.preventDefault());
            option.addEventListener('click', (event) => {
                event.stopPropagation();
                onSelect();
            });
            menu.appendChild(option);
            return option;
        }

        function getProducts(query) {
            const products = Array.from(productSelect.options)
                .filter((option) => option.value)
                .map((option) => ({
                    id: String(option.value),
                    name: String(option.dataset.name || option.textContent || '').trim(),
                    sku: String(option.dataset.sku || '').trim(),
                    stock: String(option.dataset.stock || ''),
                }));
            const ranked = window.PosProductSearch?.rank(products, query)
                || products.filter((product) => normalize(product.name).includes(normalize(query)));
            const matched = new Set(ranked.map((product) => product.id));
            const skuMatches = products.filter((product) =>
                product.sku && normalize(product.sku).includes(normalize(query)) && !matched.has(product.id)
            );
            return [...ranked, ...skuMatches].slice(0, 10);
        }

        function showProducts() {
            const query = productInput.value.trim();
            if (!query) {
                closeMenu(productInput, productMenu);
                return;
            }
            const matches = getProducts(query);
            productMenu.replaceChildren();
            if (!matches.length) {
                renderEmpty(productMenu, 'No matching products. Check the name or SKU and try again.');
            } else {
                matches.forEach((product) => {
                    const card = Array.from(document.querySelectorAll('.product-card'))
                        .find((candidate) => String(candidate.dataset.id || candidate.dataset.productId) === product.id);
                    const unavailable = card?.getAttribute('aria-disabled') === 'true';
                    const meta = [
                        product.sku ? `SKU: ${product.sku}` : '',
                        product.stock !== '' ? `Stock: ${product.stock}` : '',
                        unavailable ? 'Out of stock' : '',
                    ].filter(Boolean).join(' · ');
                    createOption(productMenu, product.name, meta, () => {
                        closeMenu(productInput, productMenu);
                        if (card && !unavailable) card.click();
                    }, unavailable);
                });
            }
            openMenu(productInput, productMenu);
        }

        function getCustomers(query) {
            const needle = normalize(query);
            return Array.from(customerSelect.options)
                .map((option, index) => ({
                    id: String(option.value),
                    name: String(option.textContent || '').trim(),
                    phone: String(option.dataset.phone || '').trim(),
                    index,
                }))
                .filter((customer) => normalize(`${customer.name} ${customer.phone}`).includes(needle))
                .sort((a, b) => {
                    const aStarts = normalize(a.name).startsWith(needle) ? 0 : 1;
                    const bStarts = normalize(b.name).startsWith(needle) ? 0 : 1;
                    return aStarts - bStarts || a.index - b.index;
                })
                .slice(0, 10);
        }

        function selectCustomer(customer) {
            customerSelect.value = customer.id;
            customerInput.value = customer.name;
            customerSelect.dispatchEvent(new Event('change', { bubbles: true }));
            if (window.jQuery?.fn?.select2) {
                window.jQuery(customerSelect).trigger('change.select2');
            }
            closeMenu(customerInput, customerMenu);
        }

        function showCustomers() {
            const query = customerInput.value.trim();
            if (!query) {
                closeMenu(customerInput, customerMenu);
                return;
            }
            const matches = getCustomers(query);
            customerMenu.replaceChildren();
            if (!matches.length) {
                renderEmpty(customerMenu, 'No matching customer. Check the name or phone, or use Add customer.');
            } else {
                matches.forEach((customer) => {
                    createOption(customerMenu, customer.name, customer.phone, () => selectCustomer(customer));
                });
            }
            openMenu(customerInput, customerMenu);
        }

        function bindKeyboard(input, menu, render) {
            input.addEventListener('keydown', (event) => {
                if (event.key === 'Escape') {
                    closeMenu(input, menu);
                    return;
                }
                if (event.key === 'ArrowDown' && !menu.hidden) {
                    event.preventDefault();
                    menu.querySelector('.pos-live-search-option:not(:disabled)')?.focus();
                } else if (event.key === 'Enter' && !menu.hidden) {
                    const first = menu.querySelector('.pos-live-search-option:not(:disabled)');
                    if (first) {
                        event.preventDefault();
                        first.click();
                    }
                }
            });
            menu.addEventListener('keydown', (event) => {
                const options = Array.from(menu.querySelectorAll('.pos-live-search-option:not(:disabled)'));
                const current = options.indexOf(document.activeElement);
                if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                    event.preventDefault();
                    const step = event.key === 'ArrowDown' ? 1 : -1;
                    options[Math.min(Math.max(current + step, 0), options.length - 1)]?.focus();
                } else if (event.key === 'Escape') {
                    closeMenu(input, menu);
                    input.focus();
                }
            });
            input.addEventListener('focus', () => {
                if (input.value.trim()) render();
            });
        }

        productInput.setAttribute('aria-controls', productMenu.id);
        customerInput.setAttribute('aria-controls', customerMenu.id);
        productInput.addEventListener('input', showProducts);
        customerInput.addEventListener('input', showCustomers);
        bindKeyboard(productInput, productMenu, showProducts);
        bindKeyboard(customerInput, customerMenu, showCustomers);

        document.addEventListener('click', (event) => {
            if (!productMenu.contains(event.target) && event.target !== productInput) closeMenu(productInput, productMenu);
            if (!customerMenu.contains(event.target) && event.target !== customerInput) closeMenu(customerInput, customerMenu);
        });
        window.addEventListener('resize', () => {
            if (!productMenu.hidden) positionMenu(productInput, productMenu);
            if (!customerMenu.hidden) positionMenu(customerInput, customerMenu);
        });
        window.addEventListener('scroll', () => {
            if (!productMenu.hidden) positionMenu(productInput, productMenu);
            if (!customerMenu.hidden) positionMenu(customerInput, customerMenu);
        }, true);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initialize, { once: true });
    } else {
        initialize();
    }
})();
