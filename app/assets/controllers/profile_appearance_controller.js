import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['choice', 'preview', 'selection', 'art'];
    static values = { limit: Number };

    connect() {
        this.refresh();
        this.previewTarget.hidden = false;
    }

    refresh() {
        const selected = this.choiceTargets.filter(input => input.checked);
        const titles = selected.filter(input => input.dataset.slot === 'title');
        const banners = selected.filter(input => input.dataset.slot === 'banner');
        for (const input of this.choiceTargets) input.setCustomValidity('');

        const titleLabels = titles.map(input => input.dataset.label).join(' · ');
        const bannerLabels = banners.map(input => input.dataset.label).join(' · ');
        const description = [titleLabels || 'Aucun titre', bannerLabels || 'Aucune bannière'];
        if (titles.length > this.limitValue || banners.length > 1) {
            const message = 'Choisissez au maximum ' + this.limitValue + ' titres et une bannière.';
            const excess = titles.length > this.limitValue ? titles[this.limitValue] : banners[1];
            excess.setCustomValidity(message);
            description.push(message);
        }
        this.selectionTarget.textContent = description.join(' — ');
        for (const art of this.artTargets) art.hidden = !banners.some(input => input.value === art.dataset.code);
    }
}
