import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['content', 'status', 'count', 'preview'];
    static values = { url: String, membership: Number, now: String, panel: { type: Boolean, default: true } };

    connect() {
        this.active = true;
        this.offset = Date.parse(this.nowValue) - Date.now();
        this.lastHtml = null;
        this.watchOverview = Boolean(this.element.closest('.overview-page'));
        if (this.watchOverview) this.overviewSignature = this.deadlineSignature(this.contentTarget);
        this.signature = [...this.contentTarget.querySelectorAll('[data-incoming-attack]')].map(row => row.dataset.incomingAttack).join(',');
        this.refreshHandler = () => this.refresh();
        this.visibilityHandler = () => { if (!document.hidden) this.refresh(); };
        window.addEventListener('genesis:refresh', this.refreshHandler);
        document.addEventListener('visibilitychange', this.visibilityHandler);
        this.poll = setInterval(() => this.refresh(), 5000);
        this.timer = setInterval(() => this.tick(), 1000);
        this.tick();
    }

    disconnect() {
        this.active = false;
        this.abort?.abort();
        clearInterval(this.poll); clearInterval(this.timer);
        window.removeEventListener('genesis:refresh', this.refreshHandler);
        document.removeEventListener('visibilitychange', this.visibilityHandler);
    }

    async refresh() {
        if (!this.active || document.hidden || this.pending) return;
        this.pending = true; this.abort = new AbortController();
        const timeout = setTimeout(() => this.abort.abort(), 10000);
        try {
            const url = new URL(this.urlValue, location.origin);
            if (document.querySelector('[data-controller~="orbit-requests"]')) url.searchParams.set('orbits', '1');
            const colony = document.querySelector('.fleet-page-layout[data-fleet-colony]')?.dataset.fleetColony;
            if (colony && colony !== '0') url.searchParams.set('colony', colony);
            if (document.querySelector('[data-voraclys-visits]')) url.searchParams.set('voraclysVisits', '1');
            const alerts = document.querySelector('[data-watch-panel]');
            if (alerts) {
                url.searchParams.set('alerts', '1');
                if (alerts.dataset.watchGalaxy) url.searchParams.set('watchGalaxy', alerts.dataset.watchGalaxy);
                if (['guild', 'relay'].includes(alerts.dataset.watchPanel)) url.searchParams.set('guildAlerts', '1');
                if (alerts.dataset.watchPanel === 'relay') url.searchParams.set('relayPanel', '1');
            }
            const galaxy = document.querySelector('[data-surveillance-galaxy]')?.dataset.surveillanceGalaxy;
            if (Number(galaxy) > 0) url.searchParams.set('galaxy', galaxy);
            if (document.querySelector('[data-surveillance-overview]')) url.searchParams.set('overview', '1');
            if (this.panelValue) url.searchParams.set('campaign', '1');
            const response = await fetch(url, { signal: this.abort.signal, headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, cache: 'no-store' });
            if (!response.ok || !response.headers.get('content-type')?.includes('application/json')) {
                if (response.redirected || [401, 403, 404].includes(response.status)) this.clearPrivateTraffic();
                this.unavailable();
                return;
            }
            const data = await response.json();
            if (!this.active) return;
            if (data.membership !== this.membershipValue) {
                this.clearPrivateTraffic();
                this.removeUnavailableDetails();
                return;
            }
            if (this.failed) { this.statusTarget.textContent = ''; this.statusTarget.classList.add('visually-hidden'); this.failed = false; }
            this.offset = Date.parse(data.serverNow) - Date.now();
            this.updateVisits(data.visitsHtml);
            if (typeof data.hasUrgent === 'boolean') this.updateAlerts(data.hasUrgent, data.alertHtml, data.hasRelayInfo);
            if (data.html !== this.lastHtml) {
                const next = document.createElement('template');
                next.innerHTML = data.html;
                this.refreshOverview(next.content);
                this.removeUnavailableDetails(next.content);
                if (!this.contentTarget.contains(document.activeElement)
                    && !this.hasOpenDetails()) {
                    this.updatePanel(next.content, data.html);
                } else {
                    // Les convois n'ont aucun contrôle interactif : les synchroniser
                    // même lorsqu'un détail de flotte ordinaire porte le focus.
                    this.syncCampaignRows(next.content);
                    // Le cache complet ne correspond plus au DOM : A → convoi → A
                    // doit retirer le convoi même si le HTML initial revient à l'identique.
                    this.lastHtml = null;
                }
            }
            this.tick();
            if (data.orbitHtml !== undefined) window.dispatchEvent(new CustomEvent('genesis:orbit-requests', { detail: data }));
            if (data.flights) window.dispatchEvent(new CustomEvent('genesis:visible-fleets', { detail: data }));
        } catch { if (this.active) this.unavailable(); }
        finally { clearTimeout(timeout); this.pending = false; }
    }

    deadlineSignature(content) {
        return [...content.querySelectorAll('[data-incoming-attack]')].map(row => [
            row.dataset.incomingAttack,
            row.dataset.incomingKind,
            row.querySelector('time[data-incoming-impact]')?.dataset.incomingImpact ?? '',
        ].join(':')).join(',');
    }

    refreshOverview(content) {
        if (!this.watchOverview) return;
        // Le flux autorisé existe déjà. Un changement des échéances déclenche
        // un rafraîchissement de la Vue générale, pas une seconde surveillance.
        const signature = this.deadlineSignature(content);
        if (signature === this.overviewSignature) return;
        this.overviewSignature = signature;
        window.dispatchEvent(new Event('genesis:overview-incoming-changed'));
    }

    updateAlerts(active, html, hasRelayInfo = false) {
        for (const indicator of document.querySelectorAll('[data-relay-indicator]')) indicator.hidden = active || !hasRelayInfo;
        for (const indicator of document.querySelectorAll('[data-watch-indicator]')) indicator.hidden = !active;
        const panel = document.querySelector('[data-watch-panel]');
        if (!panel || typeof html !== 'string' || html === this.lastAlertHtml) return;
        const focusedLink = panel.contains(document.activeElement) ? document.activeElement.getAttribute('href') : null;
        panel.innerHTML = html;
        this.lastAlertHtml = html;
        if (focusedLink) Array.from(panel.querySelectorAll('a')).find(link => link.getAttribute('href') === focusedLink)?.focus();
    }

    updateVisits(html) {
        const panel = document.querySelector('[data-voraclys-visits]');
        if (!panel || typeof html !== 'string' || panel.innerHTML === html) return;
        const href = panel.contains(document.activeElement) ? document.activeElement.getAttribute('href') : null;
        panel.innerHTML = html;
        if (href) Array.from(panel.querySelectorAll('a')).find(link => link.getAttribute('href') === href)?.focus();
    }

    clearPrivateTraffic() {
        this.updateVisits('');
        this.updateAlerts(false, '');
        this.syncCampaignRows();
        this.lastHtml = null;
        if (document.querySelector('[data-surveillance-galaxy]')) {
            window.dispatchEvent(new Event('genesis:private-map-traffic-unavailable'));
        }
    }

    syncCampaignRows(next = null) {
        const panel = this.contentTarget.querySelector('.incoming-attack-panel');
        if (!panel) return;
        const incomingSelector = '[data-campaign-incoming]';
        const nextRows = new Map(Array.from(next?.querySelectorAll(incomingSelector) ?? [], row => [row.dataset.campaignIncoming, row]));
        for (const row of panel.querySelectorAll(incomingSelector)) {
            const latest = nextRows.get(row.dataset.campaignIncoming);
            if (!latest) row.remove();
            else if (latest.outerHTML !== row.outerHTML) row.replaceWith(latest.cloneNode(true));
            nextRows.delete(row.dataset.campaignIncoming);
        }
        for (const row of nextRows.values()) panel.append(row.cloneNode(true));
        const total = panel.querySelectorAll('[data-incoming-attack], [data-campaign-incoming]').length;
        let empty = panel.querySelector('.incoming-empty-message');
        if (total) empty?.remove();
        else if (!empty) {
            empty = document.createElement('p');
            empty.className = 'flight-idle incoming-empty-message';
            empty.textContent = 'Aucune flotte entrante visible vers vos colonies.';
            panel.append(empty);
        }
        panel.querySelector('[data-incoming-panel-count]').textContent = String(total);
        if (this.hasCountTarget) this.countTarget.textContent = `Entrants · ${total}`;
    }

    hasOpenDetails() {
        return typeof HTMLElement.prototype.showPopover === 'function'
            && this.contentTarget.querySelector('[data-incoming-detail] [popover]:popover-open') !== null;
    }

    removeUnavailableDetails(next = null) {
        const authorized = new Set(Array.from(next?.querySelectorAll('[data-incoming-detail]') ?? [], node => node.closest('[data-incoming-attack]').dataset.incomingAttack));
        for (const detail of this.contentTarget.querySelectorAll('[data-incoming-detail]')) {
            const row = detail.closest('[data-incoming-attack]');
            if (authorized.has(row.dataset.incomingAttack)) continue;
            // Le rafraîchissement général protège le focus. Si les droits
            // changent, retirer la fiche sans attendre que l’utilisateur en sorte.
            if (detail.contains(document.activeElement)) row.querySelector('.incoming-fleet-actions a')?.focus();
            row.removeAttribute('data-controller');
            row.removeAttribute('data-action');
            detail.remove();
            this.lastHtml = null;
        }
    }

    updatePanel(next, html) {
        // Hors des vues de vol, compter les alertes sans insérer de cadre.
        const content = this.panelValue ? this.contentTarget : next;
        if (this.panelValue) content.replaceChildren(next);
        this.lastHtml = html;
        const count = content.querySelectorAll('[data-incoming-attack]').length;
        if (this.hasCountTarget) {
            const threats = content.querySelectorAll('[data-incoming-kind="attack"][data-incoming-attack]').length;
            this.countTarget.textContent = `Entrants · ${count + content.querySelectorAll('[data-campaign-incoming]').length}`;
            this.previewTarget.textContent = threats ? `${threats} attaque(s) détectée(s) ⌄` : 'Détails des arrivées ⌄';
            this.countTarget.closest('details').classList.toggle('has-hostile', threats > 0);
        }
        const signature = [...content.querySelectorAll('[data-incoming-attack]')].map(row => row.dataset.incomingAttack).join(',');
        if (this.signature !== undefined && signature !== this.signature) {
            const threats = content.querySelectorAll('[data-incoming-attack][data-incoming-kind="attack"]').length;
            this.statusTarget.textContent = count ? count + ' flotte(s) entrante(s).' + (threats ? ' Dont ' + threats + ' attaque(s) détectée(s).' : '') : 'Aucune flotte entrante visible en trajet.';
        }
        this.signature = signature;
    }

    unavailable() {
        this.removeUnavailableDetails();
        this.failed = true;
        this.statusTarget.classList.remove('visually-hidden');
        this.statusTarget.textContent = 'Surveillance temporairement indisponible. Actualisez la page pour vérifier les flottes entrantes.';
    }

    duration(seconds) {
        return Math.floor(seconds / 3600) + ' h ' + Math.floor(seconds % 3600 / 60) + ' min ' + seconds % 60 + ' s';
    }

    tick() {
        const now = Date.now() + this.offset;
        for (const time of document.querySelectorAll('[data-watch-impact]')) {
            const seconds = Math.max(0, Math.ceil((Date.parse(time.dateTime) - now) / 1000));
            time.parentElement.firstChild.textContent = seconds ? 'Impact dans ' : '';
            time.textContent = seconds ? this.duration(seconds) : 'Impact imminent';
        }
        for (const remaining of document.querySelectorAll('[data-relay-remaining]')) {
            const seconds = Math.max(0, Math.ceil((Date.parse(remaining.dataset.relayRemaining) - now) / 1000));
            remaining.textContent = seconds ? ' · dans ' + this.duration(seconds) : ' · arrivée imminente';
        }
        if (!this.panelValue) return;
        // La progression partage l’horloge serveur des échéances, même si le poste est décalé.
        for (const progress of this.contentTarget.querySelectorAll('[data-incoming-progress]')) {
            const start = Date.parse(progress.dataset.incomingProgress);
            const end = Date.parse(progress.dataset.incomingArrival);
            const percent = Math.max(0, Math.min(100, (now - start) / Math.max(1, end - start) * 100));
            progress.querySelector('.progress-track').setAttribute('aria-valuenow', String(Math.round(percent)));
            progress.querySelector('.progress-track > span').style.width = percent + '%';
        }
        for (const time of this.contentTarget.querySelectorAll('[data-incoming-impact]')) {
            const seconds = Math.max(0, Math.ceil((Date.parse(time.dataset.incomingImpact) - now) / 1000));
            time.textContent = seconds ? this.duration(seconds) : (time.dataset.incomingKind === 'arrival' ? 'Arrivée en cours' : 'Impact imminent · arrivée en cours');
        }
    }
}
