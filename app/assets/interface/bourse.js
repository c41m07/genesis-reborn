(() => {
    const format = new Intl.NumberFormat('fr-FR', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    const book = document.querySelector('#market-offers');
    book?.addEventListener('input', event => {
        const quantity = event.target;
        if (!quantity.matches('.desk-offer-table input[name="quantity"]')) return;
        const form = quantity.form;
        const output = quantity.closest('tr').querySelector('output');
        const cents = quantity.valueAsNumber * Number(form.dataset.unitCents);
        if (!quantity.value || !quantity.validity.valid || !Number.isSafeInteger(cents)) {
            output.textContent = '—';
            return;
        }
        const short = cents > Number(form.dataset.balanceCents);
        output.textContent = format.format(cents / 100) + (short ? ' · Solde insuffisant' : '');
    });

    const buyFilter = book?.querySelector('[data-offer-filter]');
    const saleFilter = document.querySelector('[data-sale-filter]');
    if (buyFilter && saleFilter) {
        let pending;
        let displayedSearch = location.search;
        const select = buyFilter.elements.resource;
        const status = document.createElement('span');
        status.className = 'visually-hidden';
        status.setAttribute('role', 'status');
        buyFilter.append(status);
        buyFilter.querySelector('button').hidden = true;
        saleFilter.querySelector('button').hidden = true;
        saleFilter.elements.sale.addEventListener('change', () => saleFilter.requestSubmit());

        // Ne remplacer que les offres pour conserver le prix et la quantité de vente en cours de saisie.
        const loadOffers = async url => {
            pending?.abort();
            const request = new AbortController();
            pending = request;
            const results = book.querySelector('[data-offer-results]');
            results.inert = true;
            results.setAttribute('aria-busy', 'true');
            try {
                const response = await fetch(url, {signal: request.signal});
                if (!response.ok) throw new Error();
                const next = new DOMParser().parseFromString(await response.text(), 'text/html');
                const list = next.querySelector('[data-offer-results]');
                if (!list) throw new Error();
                if (request.signal.aborted) return;
                results.replaceWith(list);
                select.value = next.querySelector('#market-buy-resource').value;
                saleFilter.elements.resource.value = select.value;
                status.textContent = list.querySelector('.desk-offer-table') ? list.getAttribute('aria-label') : list.textContent.trim();
                if (location.href !== url.href) history.pushState(null, '', url);
                displayedSearch = url.search;
            } catch {
                if (!request.signal.aborted) location.assign(url);
            }
        };
        const changeOffers = () => {
            const url = new URL(buyFilter.action);
            url.search = new URLSearchParams(new FormData(buyFilter));
            loadOffers(url);
        };
        select.addEventListener('change', changeOffers);
        buyFilter.addEventListener('submit', event => {
            event.preventDefault();
            changeOffers();
        });
        window.addEventListener('popstate', () => {
            pending?.abort();
            if (displayedSearch !== location.search || book.querySelector('[aria-busy="true"]')) loadOffers(new URL(location.href));
        });
    }

    const expiry = document.querySelector('.market-review [data-quote-expires]');
    if (expiry) {
        const expire = () => {
            expiry.textContent = 'Devis périmé · Modifiez l’échange pour actualiser les cours.';
            expiry.closest('section').querySelector('button[value="send"]').disabled = true;
        };
        const delay = Number(expiry.dataset.quoteExpires) * 1000 - Date.now();
        if (delay <= 0) expire();
        else window.setTimeout(expire, delay);
    }
    const review = document.querySelector('.market-review [data-review-draft]') || expiry?.closest('section');
    if (review && !location.hash) window.addEventListener('load', () => review.scrollIntoView({block: 'start'}), {once: true});
})();
