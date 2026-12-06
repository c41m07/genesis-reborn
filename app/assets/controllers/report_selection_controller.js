import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['item', 'all', 'allLabel', 'submit', 'remove', 'count'];

    connect() {
        this.allLabelTarget.hidden = false;
        this.update();
    }

    disconnect() {
        // Les actions non destructrices gardent leur fonctionnement sans JavaScript.
        this.allLabelTarget.hidden = true;
        this.submitTargets.forEach(button => { button.disabled = false; });
        this.removeTargets.forEach(button => { button.disabled = true; });
    }

    confirmRemoval(event) {
        const button = event.submitter;
        if (button?.name !== 'remove') {
            return;
        }

        // L’aperçu Turbo peut précéder le rendu de la liste à jour.
        const message = button.dataset.reportRemovalMessage;
        if (button.disabled || document.documentElement.hasAttribute('data-turbo-preview')
            || !message || !window.confirm(message)) {
            event.preventDefault();
        }
    }

    toggleAll() {
        this.itemTargets.forEach(item => { item.checked = this.allTarget.checked; });
        this.update();
    }

    update() {
        const selected = this.itemTargets.filter(item => item.checked).length;
        this.allTarget.checked = selected > 0 && selected === this.itemTargets.length;
        this.allTarget.indeterminate = selected > 0 && selected < this.itemTargets.length;
        this.submitTargets.forEach(button => { button.disabled = selected === 0; });
        this.removeTargets.forEach(button => { button.disabled = button.value === 'selection' && selected === 0; });
        this.countTarget.textContent = selected ? `${selected} rapport${selected > 1 ? 's' : ''} sélectionné${selected > 1 ? 's' : ''}` : '';
    }
}
