import { Controller } from '@hotwired/stimulus';
import { exactNumber } from '../quantity.js';

const rankLabels = { basic: 'Basique', intermediate: 'Intermédiaire', superior: 'Supérieur' };

export default class extends Controller {
    static targets = ['step', 'indicator', 'counter', 'quantity', 'error', 'summary', 'recap', 'recapCount', 'recapRanks', 'recapMission', 'recapSpeed', 'recapShips', 'recapDestination', 'recapCargo', 'recapActions', 'recapNotice', 'stageActions', 'quotePanel', 'recapQuoteSlot', 'settlement', 'conquestWarning', 'selectionCount'];

    static values = { origin: String };

    connect() {
        this.currentStep = 1;
        this.element.classList.add('fleet-wizard-ready');
        if (this.hasRecapActionsTarget) {
            // Déplacer les vrais contrôles, jamais les dupliquer. Sans JS ils
            // restent dans les étapes et le bouton d’envoi natif est disponible.
            this.recapActionsTarget.append(...this.stageActionsTargets);
        }
        if (this.hasQuotePanelTarget && this.hasRecapQuoteSlotTarget) {
            this.recapQuoteSlotTarget.append(this.quotePanelTarget);
        }
        this.render();
        if (this.hasRecapTarget) this.recapTarget.hidden = false;
    }

    next(event) {
        event.preventDefault();
        if (this.currentStep === 1) {
            const invalid = this.quantityTargets.find(input => !input.validity.valid);
            if (invalid) {
                const group = invalid.closest('details.fleet-ship-group');
                if (group) group.open = true;
                invalid.reportValidity();
                return;
            }
        }
        if (this.currentStep === 1 && !this.hasComposition()) {
            this.showError('Choisissez au moins un vaisseau pour poursuivre.');
            const firstChoice = this.quantityTargets.find(input => !input.disabled);
            const group = firstChoice?.closest('details.fleet-ship-group');
            if (group) group.open = true;
            (firstChoice ?? this.stepTargets[0].querySelector('h3'))?.focus();
            return;
        }
        if (this.currentStep === 2 && !this.hasDestination()) {
            this.showError('Choisissez une destination pour cette mission.');
            this.destinationField()?.focus();
            return;
        }
        this.errorTarget.hidden = true;
        this.currentStep = Math.min(3, this.currentStep + 1);
        if (this.currentStep === 3) this.updateSummary();
        this.render(true);
    }

    requestQuote(event) {
        if (this.currentStep === 1) this.next(event);
    }

    previous(event) {
        event.preventDefault();
        this.errorTarget.hidden = true;
        this.currentStep = Math.max(1, this.currentStep - 1);
        this.render(true);
    }

    hasComposition() {
        return this.quantityTargets.some(input => Number(input.value) > 0);
    }

    destinationField() {
        const mode = this.element.querySelector('[name="destination_mode"]:checked')?.value || 'custom';
        return this.element.querySelector(mode === 'custom' ? '[name="coordinates"]' : '[name="' + mode + '_destination"]');
    }

    hasDestination() {
        const field = this.destinationField();
        return Boolean(field && !field.disabled && field.value);
    }

    missionLabel(field) {
        const label = field?.selectedOptions[0]?.textContent.trim() || 'Mission';
        const order = this.element.elements.conquest_order;
        return field?.value === 'conquer' && order ? label + ' · ' + order.selectedOptions[0].textContent : label;
    }

    updateSummary() {
        const missionField = this.element.querySelector('[name="mission"]');
        const mission = this.missionLabel(missionField);
        const targetField = this.destinationField();
        const option = targetField?.selectedOptions?.[0];
        const destination = (option ? (missionField.value === 'explore' ? option.dataset.systemCoordinates : option.textContent.trim()) : targetField?.value.trim()) || 'destination à confirmer';
        const list = document.createElement('dl');
        list.className = 'fleet-review-context';
        for (const [label, value] of [['Origine', this.originValue], ['Destination', destination], ['Mission', mission]]) {
            const entry = document.createElement('div'), term = document.createElement('dt'), description = document.createElement('dd');
            term.textContent = label; description.textContent = value; entry.append(term, description); list.append(entry);
        }

        const selected = this.quantityTargets.filter(input => !input.disabled && Number(input.value) > 0);
        const table = document.createElement('table');
        table.className = 'data-table fleet-review-units';
        table.createCaption().textContent = 'Composition';
        const heading = table.createTHead().insertRow();
        for (const label of ['Unité', 'Rang', 'Quantité']) {
            const cell = document.createElement('th');
            cell.scope = 'col';
            cell.textContent = label;
            heading.append(cell);
        }
        const rows = table.createTBody();
        for (const input of selected) {
            const row = rows.insertRow(), name = document.createElement('th');
            name.scope = 'row';
            name.textContent = input.dataset.shipLabel;
            row.append(name);
            row.insertCell().textContent = rankLabels[input.dataset.shipTier];
            row.insertCell().textContent = exactNumber(Number(input.value));
        }

        // Les champs désactivés ne font pas partie de la mission soumise.
        const cargo = [...this.element.querySelectorAll('[name^="cargo["]')].filter(input => !input.disabled);
        const cargoHeading = document.createElement('h5'), cargoDetails = document.createElement('dl');
        cargoHeading.textContent = 'Fret chargé';
        cargoDetails.className = 'fleet-review-cargo';
        for (const input of cargo) {
            const entry = document.createElement('div'), term = document.createElement('dt'), description = document.createElement('dd');
            term.textContent = input.labels?.[0]?.textContent.trim() || 'Ressource';
            description.textContent = exactNumber(Number(input.value) || 0);
            entry.append(term, description);
            cargoDetails.append(entry);
        }
        if (!cargo.length) {
            const empty = document.createElement('p');
            empty.textContent = 'Aucun fret pour cette mission.';
            this.summaryTarget.replaceChildren(list, table, cargoHeading, empty);
        } else {
            this.summaryTarget.replaceChildren(list, table, cargoHeading, cargoDetails);
        }
    }

    updateRecap() {
        if (!this.hasRecapTarget && !this.hasSelectionCountTarget) return;
        // Le résumé de la composition ne compte que les champs actifs du formulaire.
        const selected = this.quantityTargets.filter(input => !input.disabled && Number(input.value) > 0);
        const ranks = { basic: 0, intermediate: 0, superior: 0 };
        let ships = 0;
        for (const input of selected) {
            const amount = Number(input.value);
            ranks[input.dataset.shipTier] += amount;
            ships += amount;
        }
        for (const group of this.element.querySelectorAll('.fleet-ship-group')) {
            const count = selected.reduce((total, input) => total + (group.contains(input) ? Number(input.value) : 0), 0);
            const badge = group.querySelector('[data-group-selected]');
            badge.textContent = count ? exactNumber(count) + (count > 1 ? ' sélectionnés' : ' sélectionné') : '';
            badge.hidden = count === 0;
        }
        if (this.hasSelectionCountTarget) {
            this.selectionCountTarget.textContent = exactNumber(ships) + (ships > 1 ? ' vaisseaux sélectionnés' : ' vaisseau sélectionné');
        }
        if (this.hasRecapSpeedTarget) {
            const speed = this.element.querySelector('[name="ratio"], [name="speed"]');
            this.recapSpeedTarget.textContent = speed?.selectedOptions[0]?.textContent ?? '—';
        }
        if (this.hasRecapShipsTarget) this.renderSelectedShips(selected);
        if (!this.hasRecapTarget) return;
        this.recapCountTarget.textContent = exactNumber(ships);
        this.recapRanksTarget.textContent = Object.entries(rankLabels)
            .map(([rank, label]) => exactNumber(ranks[rank]) + ' ' + label).join(' · ');
        this.recapRanksTarget.hidden = ships === 0;


        const field = this.destinationField();
        const missionField = this.element.querySelector('[name="mission"]');
        if (this.hasRecapMissionTarget) this.recapMissionTarget.textContent = this.missionLabel(missionField);
        this.settlementTarget.hidden = missionField?.value !== 'colonize';
        if (this.hasConquestWarningTarget) this.conquestWarningTarget.hidden = missionField?.value !== 'conquer';
        const option = field?.selectedOptions?.[0];
        this.recapDestinationTarget.textContent = this.hasDestination()
            ? ((option ? (missionField?.value === 'explore' ? option.dataset.systemCoordinates : option.textContent.trim()) : field.value.trim()) || 'À choisir')
            : 'À choisir';
        if (this.hasRecapCargoTarget) {
            const cargo = [...this.element.querySelectorAll('[name^="cargo["]')].filter(input => !input.disabled);
            const total = cargo.reduce((sum, input) => sum + Math.max(0, Number(input.value) || 0), 0);
            this.recapCargoTarget.textContent = this.currentStep === 1 ? 'Selon la mission' : (total ? exactNumber(total) + ' ressources' : 'Aucun');
        }
    }

    renderSelectedShips(selected) {
        this.recapShipsTarget.hidden = selected.length === 0;
        this.recapShipsTarget.replaceChildren(...selected.map(input => {
            const item = document.createElement('li');
            const image = document.createElement('img');
            image.alt = '';
            image.src = '/images/catalog/ships/' + input.dataset.shipType + '__' + input.dataset.shipTier + '.webp';
            const name = document.createElement('span');
            const rank = document.createElement('small');
            rank.textContent = rankLabels[input.dataset.shipTier];
            name.append(input.dataset.shipLabel, rank);
            const total = document.createElement('strong');
            total.textContent = '× ' + exactNumber(Number(input.value));
            item.append(image, name, total);
            return item;
        }));
    }

    quote() {
        this.updateSummary();
        this.updateRecap();
    }

    showError(message) {
        this.errorTarget.textContent = message;
        this.errorTarget.hidden = false;
    }

    render(moveFocus = false) {
        this.element.dataset.fleetStep = String(this.currentStep);
        this.stepTargets.forEach(step => {
            const active = Number(step.dataset.step) === this.currentStep;
            step.hidden = !active;
            step.setAttribute('aria-hidden', String(!active));
        });
        this.indicatorTargets.forEach(indicator => {
            const number = Number(indicator.dataset.step);
            const active = number === this.currentStep;
            indicator.classList.toggle('active', active);
            indicator.classList.toggle('complete', number < this.currentStep);
            if (active) indicator.setAttribute('aria-current', 'step');
            else indicator.removeAttribute('aria-current');
        });
        if (this.hasRecapActionsTarget) {
            this.stageActionsTargets.forEach(actions => {
                actions.hidden = Number(actions.dataset.step) !== this.currentStep;
            });
        }
        if (this.hasQuotePanelTarget && this.hasRecapQuoteSlotTarget) this.quotePanelTarget.hidden = this.currentStep !== 3;
        if (this.hasRecapNoticeTarget) this.recapNoticeTarget.hidden = this.currentStep === 3;
        this.counterTarget.textContent = 'Étape ' + this.currentStep + ' / 3';
        this.updateRecap();
        if (moveFocus) {
            // Le bouton précédent est masqué : le titre situe le clavier dans la nouvelle étape.
            const activeStep = this.stepTargets.find(step => Number(step.dataset.step) === this.currentStep);
            activeStep?.querySelector('h3').focus();
        }
    }
}
