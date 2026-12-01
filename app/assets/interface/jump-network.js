const network = document.querySelector('[data-jump-network]');
const colony = network?.querySelector('#hall-jump-colony');
const connection = network?.querySelector('#jump-connection');

if (colony && connection) {
    const available = Array.from(network.querySelectorAll('[data-point][data-ready="1"]'), point => point.dataset.point);
    const prompt = connection.textContent;
    const updateConnection = () => {
        const target = colony.selectedOptions[0]?.dataset.name;
        if (!target) {
            connection.textContent = prompt;
            return;
        }
        connection.textContent = available.length
            ? available.join(', ') + ' ↔ ' + target + ' · Liaison indisponible jusqu’à la mise en service du nouveau point.'
            : target + ' · Aucun autre point actif pour établir une liaison.';
    };
    if (!colony.value && colony.options.length > 1) colony.selectedIndex = 1;
    colony.addEventListener('change', updateConnection);
    updateConnection();
}
