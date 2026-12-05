import { Controller } from '@hotwired/stimulus';

// Seule la liste est remplacée. La sélection des coques et le devis restent en place.
export default class extends Controller {
    static targets = ['lots'];
    static values = { url: String };

    connect() {
        this.schedule();
    }

    disconnect() {
        window.clearTimeout(this.timer);
        this.request?.abort();
    }

    schedule() {
        window.clearTimeout(this.timer);
        const delay = this.lotsTarget.dataset.refreshIn;
        if (delay === undefined) return;
        // Une remise déjà échue peut attendre le worker ou une récupération manuelle.
        const seconds = Number(delay) > 0 ? Number(delay) + 1 : 30;
        this.timer = window.setTimeout(() => this.refresh(), Math.min(seconds, 86400) * 1000);
    }

    resume() {
        if (!document.hidden && this.lotsTarget.dataset.refreshIn !== undefined) this.refresh();
    }

    async refresh() {
        if (document.hidden || this.request) return;
        window.clearTimeout(this.timer);
        this.request = new AbortController();
        const current = this.lotsTarget;
        try {
            const response = await fetch(this.urlValue, { signal: this.request.signal, headers: { Accept: 'text/html' } });
            if (response.status === 403 || response.status === 404 || response.redirected) {
                current.replaceChildren();
                delete current.dataset.refreshIn;
                return;
            }
            if (!response.ok) throw new Error('Actualisation indisponible');
            const html = new DOMParser().parseFromString(await response.text(), 'text/html');
            const next = html.querySelector('[data-dock-queue-target="lots"]');
            if (this.request.signal.aborted || !next || next.dataset.hall !== current.dataset.hall || next.dataset.membership !== current.dataset.membership) return;
            current.replaceWith(next);
            this.schedule();
        } catch (error) {
            if (error.name !== 'AbortError') this.timer = window.setTimeout(() => this.refresh(), 30000);
        } finally {
            this.request = null;
        }
    }
}
