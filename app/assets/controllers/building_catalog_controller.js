import { Controller } from '@hotwired/stimulus';
import { syncCatalogEmptyState } from '../catalog_empty_state.js';

// Conserve les choix pendant le remplacement du catalogue par l’actualisation automatique.
const catalogStates = new Map();

export default class extends Controller {
    static targets = ['family', 'tab', 'panel', 'visibilitySwitch', 'visibilityInput', 'visibilityLabel', 'compactSwitch', 'maxedSwitch', 'preferences'];
    static values = { showLocked: Boolean };

    connect() {
        this.stateKey = `${location.pathname}:${this.element.id}`;
        const previous = catalogStates.get(this.stateKey);
        this.tiersKey = `catalog-tiers:${this.element.id}`;
        this.state = previous ?? { showLocked: this.showLockedValue, tiers: {}, category: 'all' };
        if (!previous) {
            try {
                this.state.hideMaxed = localStorage.getItem(`${this.tiersKey}:maxed`) === 'true';
                const savedVisibility = localStorage.getItem(`${this.tiersKey}:locked`);
                if (savedVisibility !== null && !new URLSearchParams(location.search).has('showLockedItems')) {
                    this.state.showLocked = savedVisibility === 'true';
                }
                const tiers = JSON.parse(localStorage.getItem(this.tiersKey));
                if (tiers && typeof tiers === 'object' && !Array.isArray(tiers)) this.state.tiers = tiers;
            } catch { /* Les rangs restent utilisables si le stockage est indisponible. */ }
        }
        if (!this.element.querySelector(`[data-category="${this.state.category}"][aria-pressed]`)) this.state.category = 'all';
        this.showLockedValue = this.state.showLocked;
        try { this.state.compact = localStorage.getItem(`catalog-compact:${this.element.id}`) === 'true'; } catch { this.state.compact ??= false; }
        this.smallScreen = window.matchMedia('(max-width: 600px)');
        this.layoutPreferences = () => {
            this.preferencesTarget.open = !this.smallScreen.matches || Boolean(this.state.preferencesOpen);
        };
        this.smallScreen.addEventListener('change', this.layoutPreferences);
        this.layoutPreferences();
        this.compactSwitchTarget.hidden = false;
        if (this.hasMaxedSwitchTarget) this.maxedSwitchTarget.hidden = false;
        this.element.classList.add('building-catalog-ready');
        this.element.querySelectorAll('.building-rank-tabs').forEach(list => list.setAttribute('role', 'tablist'));
        this.tabTargets.forEach(tab => {
            tab.setAttribute('role', 'tab');
            tab.setAttribute('aria-controls', tab.hash.slice(1));
        });
        this.panelTargets.forEach(panel => {
            panel.setAttribute('role', 'tabpanel');
            panel.setAttribute('aria-labelledby', `building-tab-${panel.closest('[data-slug]').dataset.slug}-${panel.dataset.tier}`);
        });
        this.element.querySelectorAll('[data-category][aria-pressed]').forEach(button => {
            button.setAttribute('aria-pressed', String(button.dataset.category === this.state.category));
        });
        this.update();
        if (!previous || previous.followedHash !== location.hash) this.followHash();
        this.restoreHighlight();
    }

    rememberPreferences() {
        if (this.smallScreen.matches) this.state.preferencesOpen = this.preferencesTarget.open;
    }

    toggleLocked(event) {
        event.preventDefault();
        this.showLockedValue = !this.showLockedValue;
        try { localStorage.setItem(`${this.tiersKey}:locked`, String(this.showLockedValue)); } catch { /* Stockage facultatif. */ }
        this.update();
    }

    toggleMaxed() {
        this.state.hideMaxed = !this.state.hideMaxed;
        try { localStorage.setItem(`${this.tiersKey}:maxed`, String(this.state.hideMaxed)); } catch { /* Stockage facultatif. */ }
        this.update();
    }

    toggleCompact() {
        this.state.compact = !this.state.compact;
        try { localStorage.setItem(`catalog-compact:${this.element.id}`, String(this.state.compact)); } catch { /* Le choix reste actif pour cette page. */ }
        this.update();
    }

    select(event) {
        event.preventDefault();
        this.activate(event.currentTarget, true);
    }

    activate(tab, remember = false) {
        if (remember) {
            if (location.hash !== tab.hash) history.pushState(null, '', tab.hash);
            this.state.followedHash = location.hash;
        }
        const family = tab.closest('[data-slug]');
        this.state.tiers[family.dataset.slug] = tab.dataset.tier;
        if (remember) {
            try { localStorage.setItem(this.tiersKey, JSON.stringify(this.state.tiers)); } catch { /* Stockage facultatif. */ }
        }
        this.update();
    }

    navigate(event) {
        const tabs = [...event.currentTarget.closest('.building-rank-tabs').querySelectorAll('a:not([hidden])')];
        const index = tabs.indexOf(event.currentTarget);
        let next;
        if (event.key === 'ArrowRight') next = tabs[(index + 1) % tabs.length];
        else if (event.key === 'ArrowLeft') next = tabs[(index - 1 + tabs.length) % tabs.length];
        else if (event.key === 'Home') next = tabs[0];
        else if (event.key === 'End') next = tabs.at(-1);
        else if (event.key === ' ') next = event.currentTarget;
        if (!next) return;
        event.preventDefault();
        this.activate(next, true);
        next.focus();
    }

    rememberFilter(event) {
        const button = event.target.closest('[data-category][aria-pressed]');
        if (!button) return;
        this.state.category = button.dataset.category;
        this.update();
    }

    rememberOrderAnchor(event) {
        // La carte est déjà à l’écran. Sa reconnexion garde le défilement et le focus du joueur.
        const hash = '#' + event.detail.panelId;
        history.replaceState(history.state, '', hash);
        this.state.followedHash = hash;
    }

    followHash() {
        const tab = this.tabTargets.find(candidate => candidate.hash === location.hash);
        if (!tab || (this.state.hideMaxed && tab.dataset.maxed === 'true')) return;
        this.showLockedValue = this.showLockedValue || tab.dataset.locked === 'true';
        if (this.state.category !== 'all' && tab.closest('[data-slug]').dataset.category !== this.state.category) this.state.category = 'all';
        this.element.querySelectorAll('[data-category][aria-pressed]').forEach(button => {
            button.setAttribute('aria-pressed', String(button.dataset.category === this.state.category));
        });
        this.activate(tab);
        this.state.followedHash = location.hash;
        const panel = document.getElementById(tab.hash.slice(1));
        if (panel) {
            this.state.highlight = { slug: tab.closest('[data-slug]').dataset.slug, until: Date.now() + 5000 };
            this.restoreHighlight();
            requestAnimationFrame(() => {
                if (!panel.isConnected) return;
                const bars = [...document.querySelectorAll('.topbar, .resource-event-stack, .catalog-operations-rail')].filter(bar => ['fixed','sticky'].includes(getComputedStyle(bar).position));
                const top = Math.max(0, ...bars.map(bar => bar.getBoundingClientRect().bottom));
                const family = panel.closest('[data-slug]');
                window.scrollTo({ top: window.scrollY + family.getBoundingClientRect().top - top - 16, behavior: 'instant' });
            });
        }
        if (new URLSearchParams(location.search).get('focusItem') === '1') {
            const scheduledHash = location.hash;
            const previousFocus = document.activeElement;
            const focusRank = () => requestAnimationFrame(() => {
                if (tab.isConnected && location.hash === scheduledHash && document.activeElement === previousFocus) {
                    tab.focus({ preventScroll: true });
                }
            });
            // Chromium positionne l’ancre native avant load et peut retirer le focus du rang.
            if (document.readyState === 'complete') focusRank();
            else {
                this.focusNavigation?.abort();
                this.focusNavigation = new AbortController();
                window.addEventListener('load', focusRank, { once: true, signal: this.focusNavigation.signal });
            }
        }
    }

    restoreHighlight() {
        clearTimeout(this.highlightTimer);
        const highlight = this.state.highlight;
        const remaining = (highlight?.until ?? 0) - Date.now();
        this.familyTargets.forEach(family => family.classList.toggle('catalog-card--targeted', remaining > 0 && family.dataset.slug === highlight.slug));
        if (remaining > 0) this.highlightTimer = setTimeout(() => {
            this.familyTargets.forEach(family => family.classList.remove('catalog-card--targeted'));
            this.state.highlight = null;
        }, remaining);
    }

    disconnect() {
        this.smallScreen.removeEventListener('change', this.layoutPreferences);
        clearTimeout(this.highlightTimer);
        this.focusNavigation?.abort();
    }

    update() {
        this.element.classList.toggle('catalog-condensed', !!this.state.compact);
        this.compactSwitchTarget.setAttribute('aria-checked', String(!!this.state.compact));
        if (this.hasMaxedSwitchTarget) this.maxedSwitchTarget.setAttribute('aria-checked', String(!!this.state.hideMaxed));
        this.visibilitySwitchTarget.setAttribute('aria-checked', String(this.showLockedValue));
        this.visibilityInputTarget.value = this.showLockedValue ? '0' : '1';
        this.visibilityLabelTarget.textContent = this.showLockedValue ? 'ON' : 'OFF';
        this.familyTargets.forEach(family => {
            const tabs = this.tabTargets.filter(tab => tab.closest('[data-slug]') === family);
            tabs.forEach(tab => {
                tab.hidden = (!this.showLockedValue && tab.dataset.locked === 'true')
                    || (this.state.hideMaxed && tab.dataset.maxed === 'true');
            });
            const visibleTabs = tabs.filter(tab => !tab.hidden);
            const selected = visibleTabs.find(tab => tab.dataset.tier === this.state.tiers[family.dataset.slug])
                ?? visibleTabs.find(tab => tab.dataset.locked !== 'true') ?? visibleTabs[0];
            if (selected) this.state.tiers[family.dataset.slug] = selected.dataset.tier;
            family.dataset.catalogVisible = String(visibleTabs.length > 0);
            family.hidden = !visibleTabs.length || (this.state.category !== 'all' && family.dataset.category !== this.state.category);
            tabs.forEach(tab => {
                const active = tab === selected;
                tab.setAttribute('aria-selected', String(active));
                tab.tabIndex = active ? 0 : -1;
                document.getElementById(tab.hash.slice(1)).hidden = !active;
            });
        });
        syncCatalogEmptyState(this.element, this.familyTargets, this.state.category);
        this.state.showLocked = this.showLockedValue;
        catalogStates.set(this.stateKey, this.state);
    }
}
