import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['select', 'confirmation'];

    connect() {
        // Une sélection faite avant le chargement du script peut encore être validée au bouton.
        this.confirmationTarget.hidden = this.selectTarget.selectedOptions[0]?.defaultSelected === true;
    }

    disconnect() {
        this.confirmationTarget.hidden = false;
    }

    change() {
        this.element.requestSubmit();
    }

    preserveSection() {
        const section = this.element.elements.namedItem('section');
        if (section) section.value = new URL(location.href).searchParams.get('section') || section.value;
    }
}
