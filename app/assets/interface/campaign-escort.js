(() => {
    for (const form of document.querySelectorAll('[data-escort-form]')) {
        const fields = [...form.querySelectorAll('[data-ship-type]:enabled')];
        const groups = [...form.querySelectorAll('.fleet-ship-group')];
        const total = form.querySelector('[data-escort-total]');
        const error = form.querySelector('[data-escort-error]');
        const limit = Number(form.dataset.fleetQuantityLimitValue);
        const sum = inputs => inputs.reduce((count, field) => count + Math.max(0, field.valueAsNumber || 0), 0);
        function refresh() {
            const count = sum(fields);
            total.textContent = count + (count > 1 ? ' vaisseaux sélectionnés' : ' vaisseau sélectionné');
            for (const group of groups) {
                const n = sum(fields.filter(field => group.contains(field)));
                const badge = group.querySelector('[data-group-selected]');
                badge.textContent = n + (n > 1 ? ' sélectionnés' : ' sélectionné');
                badge.hidden = !n;
            }
        }
        form.addEventListener('input', () => { error.hidden = true; refresh(); });
        form.addEventListener('invalid', event => {
            const group = event.target.closest('.fleet-ship-group');
            if (group) group.open = true;
        }, true);
        form.addEventListener('submit', event => {
            const n = sum(fields);
            if (n > 0 && n <= limit) return;
            event.preventDefault();
            error.textContent = n ? 'Votre escorte dépasse la limite de ' + limit + ' vaisseaux.' : 'Choisissez au moins un vaisseau pour établir le devis.';
            error.hidden = false;
            if (fields.length) {
                fields[0].closest('details').open = true;
                fields[0].focus();
            }
        });
        window.addEventListener('pageshow', refresh);
        refresh();
    }
})();
