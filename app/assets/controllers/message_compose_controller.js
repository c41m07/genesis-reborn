import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['text', 'file', 'preview', 'thumbnail', 'tools'];

    connect() {
        this.toolsTarget.hidden = false;
        this.fileTarget.classList.add('visually-hidden');
        this.updateImage();
        this.reset();
    }

    disconnect() {
        this.toolsTarget.hidden = true;
        this.fileTarget.classList.remove('visually-hidden');
        this.clearPreview();
    }

    format({ params: { format } }) {
        const field = this.textTarget;
        let start = field.selectionStart;
        let end = field.selectionEnd;
        let value = field.value.slice(start, end);
        let prefix = '';
        let suffix = '';
        if (format === 'list' || format === 'quote') {
            start = field.value.slice(0, start).lastIndexOf('\n') + 1;
            const nextBreak = field.value.indexOf('\n', Math.max(start, end - 1));
            end = nextBreak === -1 ? field.value.length : nextBreak;
            const marker = format === 'list' ? '- ' : '> ';
            value = (field.value.slice(start, end) || (format === 'list' ? 'Élément' : 'Citation')).split('\n').join('\n' + marker);
            prefix = marker;
        } else {
            const markers = { bold: '**', italic: '*', code: '`', link: '[' };
            prefix = markers[format];
            suffix = format === 'link' ? '](https://)' : prefix;
            value ||= format === 'link' ? 'Lien' : 'texte';
        }
        if (field.value.length - (end - start) + prefix.length + value.length + suffix.length > field.maxLength) {
            field.setCustomValidity('La mise en forme dépasserait la limite de 2 000 caractères.');
            field.reportValidity();
            field.setCustomValidity('');
            return;
        }
        field.setRangeText(prefix + value + suffix, start, end, 'end');
        const textStart = start + prefix.length;
        field.focus();
        if (format === 'link') {
            field.setSelectionRange(textStart + value.length + 2, field.selectionEnd - 1);
        } else {
            field.setSelectionRange(textStart, textStart + value.length);
        }
        field.dispatchEvent(new Event('input', { bubbles: true }));
    }

    paste(event) {
        const file = Array.from(event.clipboardData?.files ?? []).find(item => item.type.startsWith('image/'));
        if (!file) return;
        const transfer = new DataTransfer();
        transfer.items.add(file);
        this.fileTarget.files = transfer.files;
        event.preventDefault();
        this.updateImage();
    }

    updateImage() {
        this.clearPreview();
        const file = this.fileTarget.files[0];
        this.textTarget.required = !file;
        this.fileTarget.setCustomValidity('');
        if (!file) return;
        this.previewTarget.hidden = false;
        if (!this.fileTarget.accept.split(',').includes(file.type) || file.size > 2 * 1024 * 1024) {
            this.fileTarget.setCustomValidity('Choisissez une image PNG, JPEG ou WebP de 2 Mio maximum.');
            this.fileTarget.reportValidity();
            return;
        }
        this.previewUrl = URL.createObjectURL(file);
        this.thumbnailTarget.src = this.previewUrl;
        this.thumbnailTarget.hidden = false;
    }

    clearPreview() {
        this.previewTarget.hidden = true;
        this.thumbnailTarget.hidden = true;
        this.thumbnailTarget.removeAttribute('src');
        if (this.previewUrl) URL.revokeObjectURL(this.previewUrl);
        this.previewUrl = null;
    }

    removeImage() {
        this.fileTarget.value = '';
        this.updateImage();
        this.textTarget.focus();
    }

    reset() {
        this.sending = false;
        this.element.removeAttribute('aria-busy');
        this.element.querySelector('button[type="submit"]').disabled = false;
    }

    keydown(event) {
        if (event.target.tagName !== 'TEXTAREA' || event.key !== 'Enter' || !event.ctrlKey || event.altKey || event.metaKey || event.isComposing) return;
        event.preventDefault();
        if (event.repeat || this.sending) return;
        this.element.requestSubmit(this.element.querySelector('button[type="submit"]'));
    }

    submit(event) {
        if (this.sending) {
            event.preventDefault();
            return;
        }
        if (event.defaultPrevented) return;
        this.sending = true;
        this.element.setAttribute('aria-busy', 'true');
        this.element.querySelector('button[type="submit"]').disabled = true;
    }
}
