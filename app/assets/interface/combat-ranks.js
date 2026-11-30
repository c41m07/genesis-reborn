document.addEventListener('click', event => {
    const button = event.target.closest('.rr-rank');
    if (!button) return;
    const row = button.closest('.rr-unit');
    const active = button.getAttribute('aria-pressed') === 'true' ? 'all' : button.dataset.rank;
    row.querySelectorAll('.rr-rank').forEach(rank => rank.setAttribute('aria-pressed', String(rank.dataset.rank === active)));
    row.querySelectorAll('[data-stats]').forEach(stats => { stats.hidden = stats.dataset.stats !== active; });
});

// Le total reste lisible pendant le chargement du contrôle de rang.
document.querySelectorAll('button.rr-rank[disabled]').forEach(button => {
    button.disabled = false;
});
