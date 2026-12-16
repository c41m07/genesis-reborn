import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['estimate'];
    static values = { mission: String };

    connect() {
        this.schedule();
    }

    disconnect() {
        clearTimeout(this.timer);
        this.request?.abort();
    }

    schedule() {
        this.disconnect();
        const selected = this.element.querySelectorAll('input[name^="ships["]:enabled');
        if (![...selected].some(input => input.valueAsNumber > 0)) {
            this.estimateTarget.textContent = 'Sélectionnez vos vaisseaux.';
            return;
        }
        this.estimateTarget.textContent = 'Calcul en cours…';
        this.timer = setTimeout(() => this.calculate(), 300);
    }

    async calculate() {
        this.request = new AbortController();
        const { signal } = this.request;
        const body = new FormData(this.element);
        body.set('estimate', this.missionValue);
        try {
            const response = await fetch(this.element.action, {
                method: 'POST', body, signal, headers: { Accept: 'application/json' },
            });
            const result = await response.json();
            if (!signal.aborted) this.estimateTarget.textContent = result.estimate ?? result.error ?? 'Calculez le devis.';
        } catch {
            if (!signal.aborted) this.estimateTarget.textContent = 'Estimation indisponible. Calculez le devis.';
        }
    }
}
