import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['review', 'operation', 'amount', 'ship', 'tier', 'quantity'];

    connect() {
        this.refresh();
        this.reviewTarget.hidden = false;
    }

    refresh() {
        if (this.hasShipTarget) {
            const quantity = this.quantityTarget;
            this.reviewTarget.textContent = quantity.validity.valid
                ? `Attribution de ${quantity.value} × ${this.shipTarget.selectedOptions[0].text} · ${this.tierTarget.selectedOptions[0].text}`
                : 'Vérifiez la quantité de vaisseaux.';
            return;
        }

        if (this.amountTargets.some(field => !field.validity.valid)) {
            this.reviewTarget.textContent = 'Vérifiez les quantités saisies.';
            return;
        }

        const amounts = this.amountTargets
            .filter(field => field.valueAsNumber > 0)
            .map(field => `${field.labels[0].textContent} ${field.valueAsNumber.toLocaleString('fr-FR')}`);
        this.reviewTarget.textContent = amounts.length
            ? `${this.operationTarget.selectedOptions[0].text} · ${amounts.join(' · ')}`
            : 'Aucune quantité à corriger.';
    }
}
