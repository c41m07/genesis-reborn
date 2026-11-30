(() => {
    // Les anciens favoris de chantier ouvrent maintenant la fiche de construction.
    function followConstructionBookmark() {
        const match = location.pathname.match(/\/installations\/(warehouse|atelier|command)$/);
        if (!match || document.getElementById('hall-constructions')) return;
        if (!['#hall-constructions', '#hall-structures-title', '#hall-structure-' + match[1]].includes(location.hash)) return;
        const url = new URL(location.href);
        url.searchParams.set('view', 'chantier');
        location.replace(url);
    }
    followConstructionBookmark();
    window.addEventListener('hashchange', followConstructionBookmark);
    const number = new Intl.NumberFormat('fr-FR');
    const yard = document.querySelector('.hall-yard');
    if (yard) {
        function showHull() {
            const choice = yard.querySelector('input[name="hull"]:checked');
            if (!choice) return;
            const card = choice.closest('.hall-yard-card');
            card.querySelector('img').src = choice.dataset.image;
            card.querySelector('h3').textContent = choice.dataset.hullName;
            yard.querySelector('[data-hull-selection]').textContent = choice.getAttribute('aria-label');
        }
        yard.addEventListener('change', showHull);
        window.addEventListener('pageshow', showHull);
        showHull();
    }
    const form = document.querySelector('.hall-mission');
    if (!form) return;
    const ships = [...form.querySelectorAll('[data-ship-type]')];
    const cargo = [...form.querySelectorAll('[data-cargo-label]')];
    const steps = [...form.querySelectorAll('[data-hall-step]')];
    const next = form.querySelector('[data-hall-next]');
    const back = form.querySelector('[data-hall-back]');
    const status = form.querySelector('[role="status"]');
    const qty = input => Math.max(0, input.valueAsNumber || 0);

    function updateRecap() {
        const selected = ships.filter(input => qty(input) > 0);
        form.querySelector('[data-hall-total]').textContent = number.format(selected.reduce((sum, input) => sum + qty(input), 0));
        form.querySelector('[data-hall-ships]').replaceChildren(...selected.map(input => {
            const row = document.createElement('li');
            row.textContent = number.format(qty(input)) + ' × ' + input.dataset.shipLabel + ' · ' + input.closest('table').tHead.rows[0].cells[input.closest('td').cellIndex].textContent.trim();
            return row;
        }));
        for (const group of form.querySelectorAll('.fleet-ship-group')) {
            const badge = group.querySelector('[data-group-selected]');
            const count = selected.filter(input => group.contains(input)).reduce((sum, input) => sum + qty(input), 0);
            badge.hidden = count === 0;
            badge.textContent = number.format(count) + (count > 1 ? ' sélectionnés' : ' sélectionné');
        }
        if (cargo.length) form.querySelector('[data-hall-cargo]').textContent = cargo.filter(input => qty(input) > 0).map(input => number.format(qty(input)) + ' ' + input.dataset.cargoLabel).join(' · ') || 'Aucun';
        form.querySelector('[data-hall-speed]').textContent = form.elements.speed.value + ' %';
    }
    function showStep(index, focus = true) {
        steps.forEach((section, i) => { section.hidden = i !== index; });
        form.querySelectorAll('.hall-mission-steps li').forEach((item, i) => {
            if (i === index) item.setAttribute('aria-current', 'step');
            else item.removeAttribute('aria-current');
        });
        if (focus) steps[index].querySelector('h3').focus();
    }
    function chooseRoute() {
        if (!ships.some(input => qty(input) > 0)) {
            status.textContent = 'Choisissez au moins un vaisseau pour préparer le trajet.';
            return;
        }
        const invalid = ships.find(input => !input.validity.valid);
        if (invalid) {
            invalid.closest('details').open = true;
            invalid.reportValidity();
            return;
        }
        status.textContent = '';
        showStep(1);
    }
    next.hidden = back.hidden = false;
    next.addEventListener('click', chooseRoute);
    back.addEventListener('click', () => showStep(0));
    form.addEventListener('submit', event => {
        if (!steps[0].hidden) { event.preventDefault(); chooseRoute(); }
    });
    form.addEventListener('input', updateRecap);
    form.addEventListener('change', updateRecap);
    window.addEventListener('pageshow', updateRecap);
    showStep(0, false);
    updateRecap();
})();
