import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['preview', 'title', 'version', 'summary', 'content', 'titleText', 'versionText', 'summaryText', 'contentText'];

    connect() {
        this.refresh();
        this.previewTarget.hidden = false;
    }

    refresh() {
        this.titleTextTarget.textContent = this.titleTarget.value || 'Sans titre';
        this.versionTextTarget.textContent = this.versionTarget.value;
        this.summaryTextTarget.textContent = this.summaryTarget.value;
        this.contentTextTarget.textContent = this.contentTarget.value;
    }
}
