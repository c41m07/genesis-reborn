import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['select', 'confirmation', 'mission'];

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

    preserveContext() {
        if (this.hasMissionTarget) {
            const mission = document.querySelector('.fleet-form select[name="mission"]');
            if (mission) this.missionTarget.value = mission.value;
        }
        const section = this.element.elements.namedItem('section');
        if (section) {
            section.value = new URL(location.href).searchParams.get('section') || section.value;
            const visibility = this.element.elements.namedItem('showLockedItems');
            const catalog = document.getElementById('panel-' + section.value);
            const toggle = catalog?.querySelector('[data-building-catalog-target~="visibilitySwitch"]');
            if (visibility && toggle) {
                visibility.disabled = false;
                visibility.value = toggle.getAttribute('aria-checked') === 'true' ? '1' : '0';
            }
        }
    }
}
