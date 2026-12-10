import { ObjectiveView } from '../objective_view.js';
import { Controller } from '@hotwired/stimulus';
import { technologyGuideGoal, technologyGuideRecommendationText } from '../technology_guide.js';

/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static values = { storageKey: String };
    static targets = ['node', 'tools', 'query', 'filter', 'count', 'empty', 'overview', 'panel', 'detail', 'goal', 'goalButton', 'domain', 'domainButton', 'clearButton', 'goalBar'];

    connect() {
        if (!this.hasOverviewTarget) return;
        this.nodes = [...this.nodeTargets];
        if (window.IntersectionObserver) {
            // Les filtres et un lien direct peuvent masquer les domaines avant le premier affichage.
            this.thumbnails = new IntersectionObserver(entries => {
                for (const { target, isIntersecting } of entries) {
                    if (isIntersecting && !target.hidden && !this.selected) {
                        this.showThumbnail(target);
                        this.thumbnails.unobserve(target);
                    }
                }
            }, { rootMargin: '320px 0px' });
            this.nodes.forEach(node => this.thumbnails.observe(node));
        }
        this.byKey = new Map(this.nodes.map(node => [node.dataset.nodeKey, node]));
        this.parents = new Map(this.nodes.map(node => [node.dataset.nodeKey, JSON.parse(node.dataset.parents)]));
        this.requirements = new Map(this.nodes.map(node => [node.dataset.nodeKey, JSON.parse(node.dataset.requirements)]));
        this.activeDomain = 'research';
        this.selected = null;
        this.goalKey = null;
        try { this.goalKey = localStorage.getItem(this.storageKeyValue); } catch { /* Le suivi reste utilisable sans stockage local. */ }
        if (!this.byKey.has(this.goalKey)) this.goalKey = null;
        this.element.classList.add('technology-enhanced');
        this.toolsTargets.forEach(tools => { tools.hidden = false; });
        this.countTarget.hidden = false;
        this.mobile = matchMedia('(max-width: 900px)');
        this.handleMedia = () => this.updatePanelMode();
        this.mobile.addEventListener('change', this.handleMedia);
        this.handleKeys = event => this.panelKeys(event);
        document.addEventListener('keydown', this.handleKeys);
        this.filter();
        this.updateGoal();
        const board = this.element.closest('.guide-objectifs');
        if (board) {
            this.objective = new ObjectiveView(this, board);
            this.objective.restore();
        }
    }

    disconnect() {
        this.thumbnails?.disconnect();
        this.objective?.disconnect();
        this.mobile?.removeEventListener('change', this.handleMedia);
        document.removeEventListener('keydown', this.handleKeys);
    }

    filter() {
        this.close(false);
        this.updateList();
    }

    updateList() {
        const normalize = value => value.toLocaleLowerCase('fr').normalize('NFD').replace(/[\u0300-\u036f]/g, '');
        const query = normalize(this.queryTarget.value.trim());
        const filtered = this.nodes.filter(node => this.filterTargets.every(select => !select.value || node.dataset[select.dataset.filterKey === 'tier' ? 'tier' : 'filterState'] === select.value));
        const searched = query ? filtered.filter(node => normalize(node.dataset.searchText).includes(query)) : filtered;
        const matches = new Set(searched.filter(node => node.dataset.domain === this.activeDomain));
        this.nodes.forEach(node => {
            node.hidden = !matches.has(node);
            if (!this.thumbnails && !node.hidden) this.showThumbnail(node);
            node.classList.toggle('is-selected', node.dataset.nodeKey === this.selected);
            node.querySelector('summary').setAttribute('aria-expanded', String(node.dataset.nodeKey === this.selected && !this.panelTarget.hidden));
        });
        this.domainTargets.forEach(domain => { domain.hidden = domain.dataset.domain !== this.activeDomain; });
        this.domainButtonTargets.forEach(button => {
            button.setAttribute('aria-pressed', String(button.dataset.domain === this.activeDomain));
            button.querySelector('[data-domain-count]').textContent = searched.filter(node => node.dataset.domain === button.dataset.domain).length;
        });
        this.clearButtonTarget.hidden = !query && this.filterTargets.every(select => select.value === (select.dataset.filterKey === 'tier' ? 'basic' : ''));
        this.countTarget.textContent = matches.size + (matches.size === 1 ? ' élément' : ' éléments');
        this.emptyTarget.hidden = matches.size !== 0;
    }

    showThumbnail(node) {
        const thumbnail = node.querySelector('summary > template');
        if (thumbnail) thumbnail.replaceWith(thumbnail.content);
    }

    clear() {
        this.queryTarget.value = '';
        this.filterTargets.forEach(select => { select.value = select.dataset.filterKey === 'tier' ? 'basic' : ''; });
        this.filter();
        this.queryTarget.focus();
    }

    chooseDomain(event) {
        this.activeDomain = event.currentTarget.dataset.domain;
        this.filter();
    }

    select(event) {
        event.preventDefault();
        this.returnFocus = event.currentTarget;
        this.selectNode(event.currentTarget.closest('.tech-node').dataset.nodeKey);
    }

    selectNode(key) {
        if (!this.byKey.has(key)) return;
        if (this.objective) this.objective.begin(key);
        this.selected = key;
        this.renderDetail();
        this.panelTarget.hidden = false;
        this.panelTarget.scrollTop = 0;
        this.element.classList.add('has-selection');
        this.updateList();
        this.updatePanelMode();
        this.detailTarget.querySelector('h2').focus({ preventScroll: true });
        if (this.objective) this.panelTarget.scrollIntoView({block:'start',behavior:'instant'});
    }

    close(restoreFocus = true) {
        if (this.selected) this.objective?.clear();
        this.selected = null;
        this.panelTarget.hidden = true;
        this.panelTarget.removeAttribute('aria-modal');
        this.overviewTarget.inert = false;
        this.element.classList.remove('has-selection');
        this.nodes.forEach(node => {
            node.classList.remove('is-selected');
            node.querySelector('summary').setAttribute('aria-expanded', 'false');
        });
        if (restoreFocus) {
            const origin = this.returnFocus;
            if (origin?.isConnected && origin.checkVisibility()) origin.focus();
            else this.queryTarget.focus();
        }
    }

    updatePanelMode() {
        const modal = !this.objective && Boolean(this.selected && !this.panelTarget.hidden && this.mobile.matches);
        this.panelTarget.setAttribute('role', modal ? 'dialog' : 'complementary');
        if (modal) this.panelTarget.setAttribute('aria-modal', 'true');
        else this.panelTarget.removeAttribute('aria-modal');
        this.overviewTarget.inert = modal;
    }

    panelKeys(event) {
        if (!this.selected || this.panelTarget.hidden || document.querySelector('dialog:modal')) return;
        if (event.key === 'Escape') { event.preventDefault(); this.close(); return; }
        if (this.objective || !this.mobile.matches || event.key !== 'Tab') return;
        const controls = [...this.panelTarget.querySelectorAll('button, a[href], summary')].filter(element => element.checkVisibility());
        const first = controls[0], last = controls.at(-1);
        if (event.shiftKey && (document.activeElement === first || document.activeElement === this.detailTarget.querySelector('h2'))) {
            event.preventDefault(); last?.focus();
        } else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first?.focus(); }
    }

    prerequisitePath(key) {
        const entries = new Map(), visited = new Set();
        const visit = (childKey, inheritedHistory = false) => {
            const historical = inheritedHistory || this.byKey.get(childKey)?.dataset.acquired === 'true';
            const visitKey = `${childKey}|${historical}`;
            if (visited.has(visitKey)) return;
            visited.add(visitKey);
            for (const requirement of this.requirements.get(childKey) || []) {
                const parentKey = this.requirementKey(requirement);
                visit(parentKey, historical);
                const previous = entries.get(parentKey);
                if (!previous || (previous.historical && !historical) || (previous.historical === historical && (requirement.level ?? 0) > (previous.level ?? 0))) entries.set(parentKey, { ...requirement, historical });
            }
        };
        visit(key);
        return entries;
    }

    appendRequirements(parent, entries) {
        const list = document.createElement('ul');
        list.className = 'technology-requirements';
        for (const requirement of entries) {
            const item = document.createElement('li');
            item.dataset.requirementKey = this.requirementKey(requirement);
            item.dataset.state = requirement.historical ? 'historical' : requirement.met ? 'met' : 'missing';
            const state = requirement.historical ? '⋯ Historique' : requirement.met ? '✓ Rempli' : '○ Manquant';
            this.jumpButton(item, this.requirementKey(requirement), requirement.label);
            this.appendText(item, 'span', `${state} · ${requirement.level !== null ? `Niveau ${requirement.current} / ${requirement.level} requis` : 'Accès de déblocage'}`);
            list.append(item);
        }
        parent.append(list);
    }

    renderDetail() {
        if (this.objective) { this.objective.render(); return; }
        const node = this.byKey.get(this.selected), detail = this.detailTarget;
        detail.replaceChildren();
        const title = this.appendText(detail, 'h2', node.dataset.label);
        title.tabIndex = -1;
        this.appendText(detail, 'p', node.querySelector('.tech-node-kind').textContent, 'technology-detail-meta');
        this.appendText(detail, 'p', node.dataset.acquired === 'true' ? 'Accès acquis définitivement.' : node.querySelector('summary small').textContent, 'technology-detail-meta');
        const nextBox = document.createElement('div');
        nextBox.className = 'technology-next';
        this.appendText(nextBox, 'h3', 'Prochaine étape conseillée');
        const recommendation = technologyGuideGoal(node).recommendation;
        const step = recommendation.state === 'step' ? recommendation.requirement : null;
        this.appendText(nextBox, 'p', technologyGuideRecommendationText(recommendation));
        const stepNode = step ? this.byKey.get(this.requirementKey(step)) : null;
        if (stepNode) {
            const link = stepNode.querySelector('.tech-node-open').cloneNode(true);
            link.textContent = 'Ouvrir la fiche de cette étape →';
            nextBox.append(link);
        }
        detail.append(nextBox);
        const follow = this.appendText(detail, 'button', this.goalKey === this.selected ? 'Objectif suivi ✓' : 'Suivre cet objectif', 'primary technology-follow');
        follow.type = 'button';
        follow.addEventListener('click', () => { this.goalKey = this.selected; this.saveGoal(); this.updateGoal(); this.renderDetail(); this.detailTarget.querySelector('.technology-follow').focus(); });
        detail.append(node.querySelector('.tech-node-open').cloneNode(true));
        this.appendText(detail, 'h3', 'Prérequis de déblocage');
        const direct = this.requirements.get(this.selected).map(requirement => ({ ...requirement, historical: node.dataset.acquired === 'true' }));
        if (direct.length) this.appendRequirements(detail, direct);
        else this.appendText(detail, 'p', 'Aucun prérequis.');
        const directKeys = new Set(direct.map(requirement => this.requirementKey(requirement)));
        const ancestors = [...this.prerequisitePath(this.selected)].filter(([key]) => !directKeys.has(key)).map(([, requirement]) => requirement);
        if (ancestors.length) {
            const previous = document.createElement('details');
            previous.className = 'technology-previous';
            this.appendText(previous, 'summary', `Étapes précédentes (${ancestors.length})`);
            this.appendRequirements(previous, ancestors);
            detail.append(previous);
        }
        this.appendText(detail, 'p', 'Conditions du déblocage initial. Les conditions historiques des accès acquis ne sont pas à refaire.', 'technology-detail-meta');
        const dependencies = document.createElement('details');
        dependencies.className = 'visite-dependances';
        this.appendText(dependencies, 'summary', 'Voir les dépendances');
        detail.append(dependencies);
        this.appendText(dependencies, 'h3', 'Prérequis directs');
        if (direct.length) this.appendRequirements(dependencies, direct);
        else this.appendText(dependencies, 'p', 'Aucun prérequis direct.');
        this.appendText(dependencies, 'h3', 'Déblocages directs');
        const children = this.nodes.filter(child => this.parents.get(child.dataset.nodeKey).includes(this.selected));
        for (const domain of this.domainTargets) {
            const members = children.filter(child => child.dataset.domain === domain.dataset.domain);
            if (!members.length) continue;
            const group = document.createElement('details');
            group.className = 'technology-unlocks';
            group.dataset.domain = domain.dataset.domain;
            this.appendText(group, 'summary', `${domain.querySelector('h2').textContent} (${members.length})`);
            const unlocks = document.createElement('ul');
            for (const child of members) {
                const item = document.createElement('li');
                const requirement = this.requirements.get(child.dataset.nodeKey).find(requirement => this.requirementKey(requirement) === this.selected);
                this.jumpButton(item, child.dataset.nodeKey, child.dataset.label + (requirement.level !== null ? ` · niveau ${requirement.level} requis` : ''));
                unlocks.append(item);
            }
            group.append(unlocks);
            dependencies.append(group);
        }
        this.appendText(dependencies, 'p', children.length ? 'Les autres prérequis de chaque élément restent nécessaires.' : 'Aucun déblocage direct.', 'technology-detail-meta');
    }

    requirementKey(requirement) {
        return `${requirement.group}:${requirement.slug}-${requirement.tier}`;
    }

    appendText(parent, tag, text, className = '') {
        const element = document.createElement(tag);
        element.textContent = text;
        element.className = className;
        parent.append(element);
        return element;
    }

    jumpButton(parent, key, text) {
        const button = this.appendText(parent, 'button', text, 'technology-jump');
        button.type = 'button';
        button.addEventListener('click', () => this.selectNode(key));
    }

    saveGoal() {
        try {
            if (this.goalKey) localStorage.setItem(this.storageKeyValue, this.goalKey);
            else localStorage.removeItem(this.storageKeyValue);
        } catch { /* Une restriction du navigateur ne bloque pas la consultation. */ }
        const node = this.byKey.get(this.goalKey);
        window.dispatchEvent(new CustomEvent('technology-goal:changed', {
            detail: {
                storageKey: this.storageKeyValue,
                goal: technologyGuideGoal(node),
            },
        }));
    }

    updateGoal() {
        const goal = technologyGuideGoal(this.byKey.get(this.goalKey));
        this.goalTarget.textContent = goal ? `${goal.label} · ${technologyGuideRecommendationText(goal.recommendation)}` : 'Aucun objectif sélectionné';
        this.goalBarTarget.hidden = !goal && !this.element.closest('.guide-objectifs');
        this.goalButtonTargets.forEach(button => { button.hidden = !goal; });
    }

    showGoal(event) {
        this.returnFocus = event.currentTarget;
        if (this.goalKey) this.selectNode(this.goalKey);
    }

    removeGoal() {
        this.goalKey = null;
        this.saveGoal();
        this.updateGoal();
        if (this.selected) this.renderDetail();
        this.queryTarget.focus();
    }
}
