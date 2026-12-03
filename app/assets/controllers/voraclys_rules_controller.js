import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['open', 'settings', 'choice', 'field', 'hint'];

    connect() {
        this.update();
    }

    update() {
        const open = this.openTarget.checked;
        this.settingsTarget.hidden = !open;
        const choices = {};
        for (const select of this.choiceTargets) {
            select.disabled = !open;
            select.required = open;
            choices[select.dataset.choice] = select.value;
            const hintId = select.getAttribute('aria-describedby');
            const hint = this.element.querySelector(`#${hintId}`);
            const description = select.value ? this.element.querySelector(`#${hintId}-${select.value}`).textContent : '';
            if (hint.textContent !== description) hint.textContent = description;
        }
        for (const field of this.fieldTargets) {
            const conditions = JSON.parse(field.dataset.conditions);
            const relevant = open && conditions.every(group =>
                Object.entries(group).some(([choice, options]) => options.includes(choices[choice]))
            );
            field.hidden = !relevant;
            for (const input of field.querySelectorAll('input')) {
                input.disabled = !relevant;
                input.required = relevant && !input.hasAttribute('data-optional');
            }
        }
        for (const hint of this.hintTargets) hint.hidden = true;
    }
}
