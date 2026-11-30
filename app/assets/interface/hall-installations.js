// Préserver les favoris qui pointaient vers les anciens formulaires du Hall.
function openHallSection() {
    const sections = {
        'hall-dock':'dock', 'hall-jump-points':'jump-points', 'hall-relay':'relay',
        'hall-atelier-delivery':'atelier', 'hall-atelier-manufacturing':'atelier',
        'hall-command-room':'command', 'hall-convoy-title':'depot',
        'hall-received-donations-title':'atelier'
    };
    const fragment = location.hash.slice(1);
    const service = sections[fragment];
    if (!service || document.getElementById(fragment)) return;
    const link = document.querySelector('.guild-hall-directory a[href$="/installations/' + service + '"]');
    if (link) location.replace(link.href + location.hash);
}
openHallSection();
window.addEventListener('hashchange',openHallSection);
