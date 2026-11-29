import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['row', 'handle', 'actions', 'fallback', 'notice'];

    connect() {
        for (const control of [...this.handleTargets, ...this.actionsTargets]) control.hidden = false;
        for (const label of this.fallbackTargets) label.hidden = true;
        this.updatePositions();
    }

    disconnect() {
        this.cancel();
        for (const control of [...this.handleTargets, ...this.actionsTargets]) control.hidden = true;
        for (const label of this.fallbackTargets) label.hidden = false;
    }

    step({ currentTarget: button }) {
        const row = button.closest('li');
        const down = button.dataset.step === '1';
        const neighbour = down ? row.nextElementSibling : row.previousElementSibling;
        if (!neighbour) return;
        this.move(row, neighbour, down);
        (button.disabled ? row.querySelector('button:not(:disabled)') : button).focus();
    }

    start(event) {
        const handle = event.target.closest('.colony-order-handle');
        if (!handle || !event.isPrimary || event.button !== 0) return;
        event.preventDefault();
        this.dragged = handle.closest('li');
        this.pointer = event.pointerId;
        handle.setPointerCapture(event.pointerId);
        this.dragged.classList.add('is-dragged');
    }

    over(event) {
        if (!this.dragged || event.pointerId !== this.pointer) return;
        this.clearDestination();
        const row = document.elementFromPoint(event.clientX, event.clientY)?.closest('li');
        if (!row || row === this.dragged || row.parentElement !== this.dragged.parentElement) return;
        this.destination = row;
        this.after = this.rowTargets.indexOf(row) > this.rowTargets.indexOf(this.dragged);
        row.classList.add(this.after ? 'insert-after' : 'insert-before');
    }

    drop(event) {
        if (!this.dragged || event.pointerId !== this.pointer) return;
        this.over(event);
        if (this.destination) this.move(this.dragged, this.destination, this.after);
        this.cancel();
    }

    clearDestination() {
        this.destination?.classList.remove('insert-before', 'insert-after');
        this.destination = null;
    }

    cancel(event) {
        if (event && event.pointerId !== this.pointer) return;
        this.clearDestination();
        this.dragged?.classList.remove('is-dragged');
        this.dragged = null;
        this.pointer = null;
    }

    move(row, neighbour, after) {
        if (after) neighbour.after(row);
        else neighbour.before(row);
        this.updatePositions();
        const name = row.querySelector('strong').textContent;
        this.noticeTarget.textContent = name + ', position ' + row.querySelector('input').value + ' sur ' + this.rowTargets.length + '.';
    }

    updatePositions() {
        const rows = this.rowTargets;
        rows.forEach((row, index) => {
            row.querySelector('input').value = index + 1;
            row.querySelector('[data-step="-1"]').disabled = index === 0;
            row.querySelector('[data-step="1"]').disabled = index === rows.length - 1;
        });
    }
}
