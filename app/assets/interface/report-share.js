function showShareResult(form, url) {
    const result = form.querySelector('[data-share-result]');
    const field = result.querySelector('input');
    field.value = url;
    result.querySelector('[data-share-open]').href = url;
    result.hidden = false;
    form.querySelector('[role=status]').textContent = 'Lien prêt à partager.';
    field.focus();
    field.select();
}

document.addEventListener('submit', async event => {
    const form = event.target.closest('[data-share-report]');
    if (!form) return;
    event.preventDefault();
    const button = form.querySelector('button[type=submit]');
    if (button.disabled) return;
    button.disabled = true;
    try {
        const response = await fetch(form.action, {method:'POST', body:new FormData(form), headers:{Accept:'application/json'}});
        if (!response.ok) throw new Error();
        const {url} = await response.json();
        showShareResult(form, url);
    } catch {
        form.querySelector('[role=status]').textContent = 'Le lien n’a pas pu être créé. Recharge la fiche puis réessaie.';
    } finally {
        button.disabled = false;
    }
});

document.addEventListener('click', async event => {
    const button = event.target.closest('[data-share-copy]');
    if (!button) return;
    const form = button.closest('form');
    const field = form.querySelector('[data-share-result] input');
    field.select();
    try {
        await navigator.clipboard.writeText(field.value);
        form.querySelector('[role=status]').textContent = 'Lien copié.';
    } catch {
        field.focus();
        field.select();
        form.querySelector('[role=status]').textContent = 'Le lien est sélectionné. Utilise la commande Copier de ton appareil.';
    }
});
