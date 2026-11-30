const doorNavigation = document.querySelector('.console-doors');
if (doorNavigation) {
    const days = [...doorNavigation.querySelectorAll('[data-door]')];
    const pages = [...document.querySelectorAll('[data-advent-day]')];
    const continuous = document.querySelector('#console-continu');
    let selected = days[0]?.dataset.door;
    function display(all) {
        continuous.setAttribute('aria-pressed', String(all));
        days.forEach(button => button.setAttribute('aria-pressed', String(!all && button.dataset.door === selected)));
        pages.forEach(page => { page.hidden = !all && page.dataset.adventDay !== selected; });
    }
    doorNavigation.addEventListener('click', event => {
        const button = event.target.closest('button');
        if (!button) return;
        if (button === continuous) {
            display(continuous.getAttribute('aria-pressed') !== 'true');
        } else {
            selected = button.dataset.door;
            display(false);
            if (window.matchMedia('(max-width: 1100px)').matches) {
                const heading = pages.find(page => page.dataset.adventDay === selected)?.querySelector('h2');
                heading?.focus({preventScroll:true});
                heading?.scrollIntoView({block:'start'});
            }
        }
    });
    if (days.length) {
        display(false);
        doorNavigation.hidden = false;
    }
}
