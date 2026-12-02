(function () {
    const labels = {
        retail: 'Retail / Default',
        wholesale: 'Wholesale',
        special: 'Special Discount',
    };

    function priceListPrice(list, productId, quantity, retail) {
        if (!list) return null;

        const entries = list.items || {};
        const productEntries = entries[String(productId)];
        if (Object.keys(entries).length && !productEntries?.length) return null;

        const entry = (productEntries || []).filter(row => quantity >= Number(row.min_quantity ?? 1)).at(-1);
        if (Number(entry?.price) > 0) return Number(entry.price);

        const discount = Number(list.discount_value);
        if (!(discount > 0) || retail <= 0) return null;
        if (list.discount_type === 'fixed') return Math.max(0, retail - discount);
        if (list.discount_type === 'percentage') return Math.max(0, retail - (retail * discount / 100));
        return null;
    }

    function resolve({ data, productId, quantity, level, list, unit, multiplier }) {
        const retail = Number(data.price ?? data.retail) || 0;
        const factor = Math.max(1, Number(multiplier) || 1);
        let basePrice = retail;
        let unitPrice = 0;
        let label = labels[level];

        if (level === 'list') {
            basePrice = priceListPrice(list, productId, quantity, retail);
            label = list?.name || 'Selected Price List';
        } else if (level === 'wholesale') {
            basePrice = Number(data.wholesale) || 0;
            unitPrice = Number(unit?.wholesale_price) || 0;
        } else if (level === 'special') {
            basePrice = Number(data.special) || 0;
        } else if (level === 'retail') {
            if (factor > 1 || retail <= 0) unitPrice = Number(unit?.selling_price) || 0;
        } else {
            return null;
        }

        const price = Math.round(((unitPrice > 0 ? unitPrice : basePrice * factor) + Number.EPSILON) * 100) / 100;
        return price > 0 ? { level, price, basePrice, label } : null;
    }

    function repriceCartList(item, resolvePriceLevel) {
        if (item.priceLevel !== 'list' || item.manualPrice !== false) return;

        const resolved = resolvePriceLevel(item, 'list', item.priceListId)
            || resolvePriceLevel(item, 'retail');
        if (!resolved) return;

        item.price = resolved.price;
        item.baseUnitPrice = resolved.basePrice;
        item.priceLevel = resolved.level;
        item.unitPriceLevel = resolved.level;
        item.priceLevelLabel = resolved.label;
        if (resolved.level !== 'list') item.priceListId = '';
    }

    function findUnit(options, unitType, baseUnit) {
        const requested = String(unitType || 'unit').trim().toLowerCase();
        const name = ['unit', 'units'].includes(requested) && baseUnit
            ? String(baseUnit).trim().toLowerCase()
            : requested;
        return options.find(option => [option.name, option.symbol]
            .some(value => String(value || '').trim().toLowerCase() === name));
    }

    window.PosPriceLevels = { resolve, repriceCartList, findUnit };
})();
