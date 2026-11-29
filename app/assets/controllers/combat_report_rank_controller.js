import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['button', 'panel', 'fallback'];

    connect() {
        this.fallbackTarget.hidden = true;
        for (const button of this.buttonTargets) {
            button.hidden = false;
        }
        this.show('total');
    }

    disconnect() {
        this.show('total');
        this.fallbackTarget.hidden = false;
        for (const button of this.buttonTargets) {
            button.hidden = true;
        }
    }

    select({ currentTarget }) {
        const selected = currentTarget.getAttribute('aria-pressed') === 'true';
        this.show(selected ? 'total' : currentTarget.dataset.rank);
    }

    show(rank) {
        for (const button of this.buttonTargets) {
            button.setAttribute('aria-pressed', String(button.dataset.rank === rank));
        }
        for (const panel of this.panelTargets) {
            panel.hidden = panel.dataset.rank !== rank;
        }
    }
}
