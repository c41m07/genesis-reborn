import { Controller } from '@hotwired/stimulus';
export default class extends Controller {
    static targets = ['notice'];
    static values = { url: String, planet: Number, membership: Number };

    connect() {
        this.generation = (this.generation ?? 0) + 1;
        this.pendingRefresh = false;
        this.onRefresh = () => {
            clearTimeout(this.timer);
            this.timer = setTimeout(() => this.refresh(), 200);
        };
        this.onFocusOut = () => {
            if (this.pendingRefresh) {
                clearTimeout(this.timer);
                this.timer = setTimeout(() => this.refresh(), 200);
            }
        };
        window.addEventListener('genesis:refresh', this.onRefresh);
        if (this.element.matches('.overview-page')) {
            window.addEventListener('genesis:overview-incoming-changed', this.onRefresh);
        }
        document.addEventListener('focusout', this.onFocusOut);
    }

    disconnect() {
        ++this.generation;
        window.removeEventListener('genesis:refresh', this.onRefresh);
        window.removeEventListener('genesis:overview-incoming-changed', this.onRefresh);
        document.removeEventListener('focusout', this.onFocusOut);
        clearTimeout(this.timer);
        this.abort?.abort();
        this.orderRequest?.abort();
    }

    async order(event) {
        const form = event.currentTarget;
        const url = new URL(location.href);
        if (!this.hasNoticeTarget || url.searchParams.has('tutorial') || form.elements.guided_first_step) return;
        event.preventDefault();
        if (this.orderRequest || form.dataset.uncertain) return;

        this.abort?.abort();
        ++this.generation;
        const request = this.orderRequest = new AbortController();
        const body = new FormData(form);
        if (url.searchParams.has('showLockedItems')) body.set('showLockedItems', url.searchParams.get('showLockedItems'));
        form.setAttribute('aria-busy', 'true');
        event.submitter?.setAttribute('aria-disabled', 'true');
        this.announce('Commande en cours…');
        const current = () => !request.signal.aborted && this.element.isConnected
            && location.pathname === url.pathname && location.search === url.search;
        try {
            const response = await fetch(form.action, {
                method: 'POST', body, signal: request.signal, headers: { 'X-Genesis-Live': '1', Accept: 'application/json' },
            });
            if (!current()) return;
            if (response.redirected || !response.headers.get('content-type')?.includes('application/json')) throw new Error();
            const data = await response.json();
            if (!current()) return;
            if (response.status === 422 && typeof data.message === 'string') {
                this.announce(data.message, true);
                this.refreshAfterOrder = true;
                return;
            }
            if (!response.ok || data.membership !== this.membershipValue || data.planet !== this.planetValue
                || data.section !== body.get('section') || !data.regions?.catalog || !data.regions.queues || !data.regions.resources) throw new Error();
            const focused = document.activeElement;
            const restoreSubmit = form.contains(focused) || focused?.form === form;
            const panelId = form.closest('.building-rank')?.id;
            // Une saisie poursuivie pendant la requête appartient à la prochaine commande.
            if (form.elements.quantity?.value === body.get('quantity') || !form.elements.quantity) delete form.dataset.dirty;
            const html = Object.values(data.regions).join('\n');
            this.applyRegions(html, form, restoreSubmit);
            this.announce(data.message);
            if (restoreSubmit && !focused.isConnected) {
                // Stimulus rétablit le filtre et le rang affichés après la connexion du nouveau catalogue.
                requestAnimationFrame(() => {
                    if (!current() || document.activeElement !== document.body) return;
                    const panel = document.getElementById(panelId);
                    const control = (focused.id && document.getElementById(focused.id))
                        || panel?.querySelector('button.catalog-build-action:not(:disabled)');
                    (control?.getClientRects().length && !control.disabled ? control : this.noticeTarget).focus({ preventScroll: true });
                });
            }
        } catch {
            if (!current()) return;
            // Un POST interrompu peut déjà avoir été accepté. Recharger l’état par GET, jamais rejouer ici.
            form.dataset.uncertain = 'true';
            this.announce('Confirmation indisponible. Vérifiez la file avant de recommencer.', true);
            const link = document.createElement('a');
            link.href = location.href;
            link.textContent = 'Actualiser la page';
            this.noticeTarget.append(' ', link);
        } finally {
            form.removeAttribute('aria-busy');
            if (!form.dataset.uncertain) event.submitter?.removeAttribute('aria-disabled');
            if (this.orderRequest === request) this.orderRequest = null;
            if (this.refreshAfterOrder && current()) {
                this.refreshAfterOrder = false;
                this.onRefresh();
            }
        }
    }

    announce(message, error = false) {
        this.noticeTarget.className = 'flash ' + (error ? 'error' : 'success');
        this.noticeTarget.setAttribute('role', error ? 'alert' : 'status');
        this.noticeTarget.textContent = message;
    }

    async refresh() {
        if (this.orderRequest) {
            this.refreshAfterOrder = true;
            return;
        }
        this.abort?.abort();
        this.abort = new AbortController();
        const generation = ++this.generation;
        const contextUrl = location.href;
        try {
            const r = await fetch((location.pathname.startsWith('/planetes/') || location.pathname === '/flottes' || location.pathname.startsWith('/flottes/')) ? contextUrl : this.urlValue, {
                signal: this.abort.signal,
                headers: { 'X-Genesis-Live': '1', Accept: 'application/json' },
            });
            if (!r.ok || r.redirected) return;
            const html = r.headers.get('content-type')?.includes('application/json')
                ? Object.values((await r.json()).regions).join('\n') : await r.text();
            // AbortController ne suffit pas si une réponse a déjà été reçue ou décodée.
            if (generation !== this.generation || location.href !== contextUrl || !this.element.isConnected) return;
            this.applyRegions(html);
        } catch (e) {
            if (generation !== this.generation || location.href !== contextUrl || !this.element.isConnected) return;
            if (e.name !== 'AbortError')
                this.element.dispatchEvent(new CustomEvent('genesis:offline', { bubbles: true }));
        }
    }

    applyRegions(html, submitted = null, restoreSubmit = false) {
        const doc = new DOMParser().parseFromString(html, 'text/html');
        let deferred = false;
        // Préserver les formulaires modifiés et différer les zones portant le focus pour ne pas interrompre la saisie.
        for (const region of document.querySelectorAll('[data-live-region]')) {
            // Garder les événements affichés lisibles pendant cette visite, même après leur acquittement.
            if (region.dataset.liveRegion === 'journal' && region.dataset.journalConsultation) continue;
            const catalogOrder = submitted && region.dataset.liveRegion === 'catalog';
            if (!catalogOrder && region.querySelector('form[data-dirty="true"]')) continue;
            if (region.contains(document.activeElement) && !(catalogOrder && (restoreSubmit || document.activeElement.name === 'quantity'))) {
                if (catalogOrder) this.renewReceipt(doc, submitted);
                deferred = true;
                continue;
            }
            const next = doc.querySelector(`[data-live-region="${region.dataset.liveRegion}"]`);
            if (next) {
                // Conserver les détails de ressources ouverts lors du remplacement du fragment.
                if (region.dataset.liveRegion === 'resources' && region.classList.contains('resource-strip--expanded')
                    && next.querySelector('[aria-controls~="resource-details"]')) {
                    next.classList.add('resource-strip--expanded');
                }
                // Les panneaux du suivi restent ouverts après la mise à jour de leur contenu.
                const panelScrolls = [];
                for (const disclosure of region.querySelectorAll('details[data-catalog-disclosure][open]')) {
                    const key = disclosure.dataset.catalogDisclosure;
                    const replacement = [...next.querySelectorAll('details[data-catalog-disclosure]')]
                        .find(candidate => candidate.dataset.catalogDisclosure === key);
                    if (replacement) {
                        replacement.open = true;
                        const oldPanel = disclosure.querySelector('.catalog-follow-panel');
                        const newPanel = replacement.querySelector('.catalog-follow-panel');
                        if (oldPanel && newPanel) panelScrolls.push([newPanel, oldPanel.scrollTop]);
                    }
                }
                // Les autres quantités saisies restent éditables avec le nouveau stock et leurs nouveaux jetons.
                const drafts = [];
                if (catalogOrder) {
                    for (const draft of region.querySelectorAll('form[data-dirty="true"]')) {
                        const field = draft.elements.quantity;
                        const replacement = field?.id ? next.querySelector('#' + CSS.escape(field.id)) : null;
                        if (!replacement) continue;
                        replacement.value = field.value;
                        const hadFocus = field === document.activeElement;
                        drafts.push({ replacement, hadFocus });
                    }
                }
                const left = region.scrollLeft;
                region.replaceWith(next);
                next.scrollLeft = left;
                if (drafts.length) requestAnimationFrame(() => {
                    for (const { replacement, hadFocus } of drafts) {
                        if (!replacement.isConnected) continue;
                        replacement.dispatchEvent(new Event('input', { bubbles: true }));
                        if (hadFocus && document.activeElement === document.body) replacement.focus({ preventScroll: true });
                        if (replacement.validity.valid) replacement.dispatchEvent(new Event('change', { bubbles: true }));
                    }
                });
                // Le défilement ne peut être restauré qu’une fois le panneau remis dans la page.
                panelScrolls.forEach(([panel, top]) => { panel.scrollTop = top; });
            }
        }
        this.pendingRefresh = deferred;
    }

    renewReceipt(doc, form) {
        // Si un autre contrôle retient le focus, le catalogue attend, mais cette commande a déjà été reçue.
        const panel = doc.getElementById(form.closest('.building-rank')?.id);
        const key = panel?.querySelector('input[name="request_key"]')?.value;
        if (key) form.elements.request_key.value = key;
        else form.dataset.uncertain = 'true';
    }
}
