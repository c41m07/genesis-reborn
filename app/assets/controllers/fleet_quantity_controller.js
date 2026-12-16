import { Controller } from '@hotwired/stimulus';
import { exactNumber } from '../quantity.js';

export default class extends Controller {
    static targets = ['ship', 'cargo', 'cargoMax', 'status', 'progressiveMax', 'points'];
    static values = { limit: Number };

    connect() {
        this.updateShipBounds();
        // L’escorte autorise la saisie native ; ne montrer Max que lorsqu’il agit.
        for (const button of this.progressiveMaxTargets) button.hidden = false;
    }
    field(event) { return this.element.querySelector('#' + CSS.escape(event.currentTarget.dataset.inputId)); }
    shipMaximum(input) {
        const others = this.shipTargets.reduce((sum, field) => sum + (field === input ? 0 : Math.max(0, Number(field.value) || 0)), 0);
        return Math.max(0, Math.min(Number(input.dataset.available), this.limitValue - others));
    }
    cargoMaximum(input) {
        if (this.capacity === undefined) return 0;
        const others = this.cargoTargets.reduce((sum, field) => sum + (field === input ? 0 : Math.max(0, Number(field.value) || 0)), 0);
        return Math.max(0, Math.floor(Math.min(this.available[input.dataset.resource] || 0, this.capacity - others)));
    }
    updateShipBounds() {
        const inputs = this.shipTargets;
        const total = inputs.reduce((sum, field) => sum + (Number(field.value) || 0), 0);
        for (const input of inputs) {
            input.max = String(Math.max(0, Math.min(Number(input.dataset.available), this.limitValue - total + Number(input.value))));
        }
        if (this.hasPointsTarget) {
            const weights = JSON.parse(this.pointsTarget.dataset.weights);
            let value = 0;
            for (const input of this.element.querySelectorAll('[data-score-materials]:enabled')) {
                const quantity = input.valueAsNumber;
                if (!(quantity > 0)) continue;
                for (const [material, cost] of Object.entries(JSON.parse(input.dataset.scoreMaterials))) {
                    value += Math.ceil(cost * quantity) * weights[material];
                }
            }
            this.pointsTarget.textContent = exactNumber(Math.floor(value / Number(this.pointsTarget.dataset.divisor)));
        }
    }
    clampShip(event) {
        this.clamp(event.target, this.shipMaximum(event.target));
        this.updateShipBounds();
    }
    clampCargo(event) {
        if (this.capacity !== undefined) this.clamp(event.target, this.cargoMaximum(event.target));
    }
    clamp(input, maximum) {
        const value = Number(input.value);
        if (Number.isInteger(value) && value > maximum) {
            input.value = String(maximum);
            this.statusTarget.textContent = 'Quantité ajustée au maximum disponible : ' + exactNumber(maximum) + '.';
        }
    }
    selectAll() {
        let remaining = this.limitValue;
        const inputs = this.shipTargets.filter(input => !input.disabled);
        let limited = false;
        for (const input of inputs) {
            const available = Number(input.dataset.available);
            const quantity = Math.min(available, remaining);
            input.value = String(quantity);
            remaining -= quantity;
            limited ||= quantity < available;
        }
        // Un seul événement réactualise le récapitulatif et invalide le devis précédent.
        inputs[0]?.dispatchEvent(new Event('input', { bubbles: true }));
        this.statusTarget.textContent = limited ? 'Limite de flotte atteinte : ' + exactNumber(this.limitValue) + ' vaisseaux.' : '';
    }
    resetShip(event) {
        const input = this.field(event);
        if (!input || input.disabled) return;
        input.value = '0';
        if (this.hasStatusTarget) this.statusTarget.textContent = '';
        input.dispatchEvent(new Event('input', { bubbles: true }));
    }
    maximumShip(event) {
        const input = this.field(event);
        input.value = String(this.shipMaximum(input));
        input.dispatchEvent(new Event('input', { bubbles: true }));
    }
    maximumCargo(event) {
        if (this.capacity === undefined) return;
        const input = this.field(event);
        input.value = String(this.cargoMaximum(input));
        input.dispatchEvent(new Event('input', { bubbles: true }));
    }
    invalidate(event) {
        if (this.cargoTargets.includes(event.target) || event.target.matches('[data-fleet-destination-target~="search"]')) return;
        this.capacity = undefined;
        for (const button of this.cargoMaxTargets) button.disabled = true;
    }
    quote({ detail }) {
        if (this.element.querySelector('[name="require_exact_composition"][value="1"]') && detail.ship_adjusted) {
            this.statusTarget.textContent = 'Composition devenue indisponible : vérifiez les quantités avant envoi.';
            return;
        }
        this.capacity = detail.freight_capacity;
        this.available = detail.cargo_available;
        for (const input of this.shipTargets) {
            const { shipType, shipTier } = input.dataset;
            const available = detail.ship_available[shipType]?.[shipTier] || 0;
            // Le devis relit le hangar. L'affichage et les deux contrôles suivent ce même stock.
            input.value = String(detail.composition[shipType]?.[shipTier] || 0);
            input.dataset.available = String(available);
            input.disabled = available === 0;
            for (const button of input.parentElement.querySelectorAll('button[data-input-id]')) {
                button.disabled = input.disabled;
            }
            input.closest('td').querySelector('[data-fleet-stock-value]').textContent = '(' + exactNumber(available) + ')';
        }
        // Une famille peut acquérir un rang pendant la préparation. Recalculer les noms
        // ensemble évite de mêler l'alias scalaire du Basique à des rangs imbriqués.
        for (const input of this.shipTargets) {
            if (input.disabled) {
                input.removeAttribute('name');
                continue;
            }
            const { shipBasicAlias, shipRankedName } = input.dataset;
            const hasOtherRank = shipBasicAlias
                && input.closest('tr').querySelector('input[data-ship-tier]:not([data-ship-tier="basic"]):enabled');
            input.name = shipBasicAlias && !hasOtherRank ? shipBasicAlias : shipRankedName;
        }
        this.updateShipBounds();
        for (const input of this.cargoTargets) {
            input.value = String(detail.freight[input.dataset.resource] || 0);
        }
        for (const input of this.cargoTargets) input.max = String(this.cargoMaximum(input));
        for (const button of this.cargoMaxTargets) button.disabled = false;
        if (detail.adjusted) this.statusTarget.textContent = 'Quantités ajustées aux stocks et à la capacité disponibles.';
    }
}
