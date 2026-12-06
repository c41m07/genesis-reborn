import { Controller } from '@hotwired/stimulus';
import { compactNumber, exactNumber } from '../quantity.js';

export default class extends Controller {
    static targets = ['result', 'duration', 'arrival', 'approval', 'freightCapacity'];
    static values = { url: String };

    get submitButton() {
        return this.element.querySelector('button:not([type="button"])');
    }

    initialize() {
        this.submitLocked = this.submitButton?.disabled ?? false;
    }

    connect() {
        this.schedule();
    }

    disconnect() {
        clearTimeout(this.timer);
        this.abort?.abort();
    }

    schedule(event) {
        // La saisie du pseudo ne change pas le trajet. Le sélecteur signale déjà un changement de coordonnées.
        if (event?.target.matches('[data-fleet-destination-target~="search"]')) return;
        clearTimeout(this.timer);
        // Un changement de vitesse ou de destination invalide les horaires dès la saisie.
        this.abort?.abort();
        if (this.hasApprovalTarget) this.approvalTarget.value = '';
        this.durationTarget.textContent = '—';
        this.arrivalTarget.textContent = '—';
        if (this.hasFreightCapacityTarget) {
            let capacity = 0;
            for (const ship of this.element.querySelectorAll('[data-ship-cargo-capacity]:enabled')) {
                capacity += Math.max(0, Number(ship.value) || 0) * Number(ship.dataset.shipCargoCapacity);
            }
            this.freightCapacityTarget.textContent = capacity > 0 ? exactNumber(Math.floor(capacity)) + ' avant devis' : '0';
        }
        if (event && this.hasResultTarget) {
            this.resultTarget.textContent = 'Estimation en cours…';
            this.resultTarget.classList.remove('error');
        }
        if (this.submitButton) {
            this.submitButton.disabled = true;
        }
        this.timer = setTimeout(() => {
            // Les listes arrivent de façon asynchrone et peuvent signaler un
            // champ encore vide. Le devis n'a de sens qu'après un choix réel.
            if (!this.hasDestination()) {
                if (this.hasResultTarget) this.resultTarget.textContent = 'Choisissez une destination pour estimer le trajet.';
                return;
            }
            this.estimate();
        }, 300);
    }

    hasDestination() {
        const mode = this.element.querySelector('[name="destination_mode"]:checked')?.value || 'custom';
        const destination = this.element.elements.namedItem(mode === 'custom' ? 'coordinates' : mode + '_destination');
        return Boolean(destination && !destination.disabled && destination.value.trim());
    }

    async estimate(event) {
        clearTimeout(this.timer);
        if (this.hasApprovalTarget) this.approvalTarget.value = '';
        if (event && this.hasResultTarget) {
            this.resultTarget.textContent = 'Estimation en cours…';
            this.resultTarget.classList.remove('error');
        }
        if (event && this.submitButton) {
            this.submitButton.disabled = true;
        }
        this.abort?.abort();
        const request = new AbortController();
        this.abort = request;

        try {
            const form = new FormData(this.element);
            const requestedHydrogen = Number(form.get('cargo[hydrogen]')) || 0;
            const submitted = new URLSearchParams(form).toString();
            const response = await fetch(this.urlValue, {
                method: 'POST',
                body: form,
                signal: request.signal,
                headers: { Accept: 'application/json' },
            });

            if (!response.headers.get('content-type')?.includes('application/json')) {
                throw new Error('Session expirée. Reconnectez-vous.');
            }

            const preview = await response.json();
            if (request.signal.aborted || submitted !== new URLSearchParams(new FormData(this.element)).toString()) return;
            if (!response.ok) {
                throw new Error(preview.error || 'Estimation indisponible.');
            }

            const format = value => compactNumber(Math.ceil(value));
            const formatHydrogen = new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 2 });
            const hydrogen = value => formatHydrogen.format(value) + ' H₂';
            const timezone = document.body.dataset.timezone || 'Europe/Paris';
            const arrival = preview.arrival_at ? new Intl.DateTimeFormat('fr-FR', { dateStyle: 'short', timeStyle: 'medium', timeZone: timezone }).format(new Date(preview.arrival_at)) + ' · ' + timezone : 'À confirmer';
            const formatDuration = seconds => `${Math.floor(seconds / 3600)} h ${Math.floor(seconds % 3600 / 60)} min ${seconds % 60} s`;
            const duration = formatDuration(preview.seconds);
            const list = document.createElement('dl');
            const lines = [
                ['Distance', exactNumber(Math.ceil(preview.distance)) + ' UA'],
                ['Durée', duration], ['Arrivée estimée', arrival],
                [preview.orbit_fuel > 0 ? 'Carburant aller-retour et orbite' : 'Carburant aller-retour', hydrogen(preview.planet_fuel)],
                ['Hydrogène disponible sur la colonie', hydrogen(preview.hydrogen_stock)],
                ['Capacité de fret disponible', exactNumber(Math.floor(preview.freight_capacity))],
            ];
            if (preview.attack_quota) {
                lines.push(['Attaques personnelles disponibles contre ce joueur', preview.attack_quota.personal]);
                if (preview.attack_quota.guild !== null) {
                    lines.push(['Attaques de guilde disponibles contre ce joueur', preview.attack_quota.guild]);
                }
            }
            const freightHydrogen = preview.freight?.hydrogen || 0;
            if (requestedHydrogen > 0 || freightHydrogen > 0) {
                lines.push(['Hydrogène chargé en fret, hors carburant', hydrogen(freightHydrogen)]);
                lines.push(['Hydrogène débité au total', hydrogen(preview.planet_fuel + freightHydrogen)]);
            }
            for (const [label, value] of lines) {
                const entry = document.createElement('div'), term = document.createElement('dt'), description = document.createElement('dd');
                term.textContent = label; description.textContent = value; entry.append(term, description); list.append(entry);
            }
            this.durationTarget.textContent = duration;
            this.arrivalTarget.textContent = arrival;
            this.resultTarget.replaceChildren(list);
            if (preview.threat_impact && preview.arrival_at) {
                const difference = Math.ceil((Date.parse(preview.arrival_at) - Date.parse(preview.threat_impact)) / 1000);
                const timing = document.createElement('p');
                timing.textContent = difference === 0 ? 'Arrivée prévue à l’impact.'
                    : 'Arrivée prévue ' + formatDuration(Math.abs(difference)) + (difference < 0 ? ' avant l’impact.' : ' après l’impact.');
                this.resultTarget.prepend(timing);
            }
            if (preview.jump_point) {
                const title = document.createElement('p');
                title.textContent = 'Itinéraire choisi : Jump Points.';
                this.resultTarget.prepend(title);
                const comparison = document.createElement('p');
                const ordinary = preview.ordinary_route;
                comparison.textContent = ordinary
                    ? `Trajet normal : ${formatDuration(ordinary.seconds)} · ${format(ordinary.total_fuel)} H aller-retour · fret disponible : ${format(ordinary.freight_capacity)}.`
                    : 'Le trajet normal ne peut pas être estimé avec ces paramètres.';
                this.resultTarget.append(comparison);
            }
            const missingFuel = preview.fuel_missing > 0.000001;
            if (missingFuel || requestedHydrogen > freightHydrogen) {
                const warning = document.createElement('p');
                warning.classList.add(missingFuel ? 'error' : 'muted');
                warning.textContent = missingFuel
                    ? 'Carburant insuffisant : il manque ' + hydrogen(Math.max(0.01, preview.fuel_missing)) + '.'
                    : 'Le devis limite le fret d’hydrogène à ' + hydrogen(freightHydrogen) + ', selon le stock restant après le carburant et l’espace en soute.';
                this.resultTarget.append(warning);
            }
            this.resultTarget.classList.toggle('error', missingFuel);
            if (this.hasFreightCapacityTarget) {
                this.freightCapacityTarget.textContent = exactNumber(Math.floor(preview.freight_capacity));
            }
            this.dispatch('quoted', { detail: preview });
            if (this.hasApprovalTarget) this.approvalTarget.value = preview.departure_quote ?? '';
            if (this.submitButton) {
                this.submitButton.disabled = this.submitLocked || missingFuel || !preview.departure_quote;
            }
        } catch (error) {
            if (!request.signal.aborted) {
                this.durationTarget.textContent = '—';
                this.arrivalTarget.textContent = '—';
                this.resultTarget.textContent = error.message;
                this.resultTarget.classList.add('error');
                if (this.submitButton) {
                    this.submitButton.disabled = true;
                }
            }
        }
    }
}
