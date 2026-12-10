import { technologyGuideGoal, technologyGuideRecommendationText } from './technology_guide.js';

function element(tag, className, text) {
    const item = document.createElement(tag);
    if (className) item.className = className;
    if (text) item.textContent = text;
    return item;
}

function button(text, action, style = 'secondary') {
    const item = element('button', style, text);
    item.type = 'button';
    item.addEventListener('click', action);
    return item;
}

function catalogueLink(node, text, style = 'primary') {
    const link = node.querySelector('.tech-node-open').cloneNode(false);
    link.textContent = text;
    link.className = style;
    return link;
}

function art(node, hero = false) {
    const summary = node.querySelector('summary');
    // Un prérequis peut appartenir à un domaine que le joueur n’a pas encore ouvert.
    const source = summary.querySelector('.guide-node-art') || summary.querySelector('template').content.querySelector('img');
    const image = source.cloneNode(false);
    if (hero && image.srcset) {
        image.sizes = '(max-width: 700px) 112px, (max-width: 1000px) 200px, 27vw';
        image.srcset += ', ' + summary.dataset.guideOriginal + ' 1448w';
    }
    image.loading = 'eager';
    return image;
}

export class ObjectiveView {
    constructor(graph, board) {
        this.graph = graph;
        this.colony = board.dataset.colony;
        this.onHash = () => this.restore();
        window.addEventListener('hashchange', this.onHash);
    }
    disconnect() { window.removeEventListener('hashchange', this.onHash); }

    restore() {
        const [id, mode, requirementId] = location.hash.slice(1).split('/');
        const node = document.getElementById(id);
        this.restoring = true;
        try {
            if (!node || !this.graph.nodes.includes(node)) {
                if (this.graph.selected) this.graph.close();
                return;
            }
            if (node.hidden) {
                this.graph.activeDomain = node.dataset.domain;
                this.graph.queryTarget.value = '';
                for (const filter of this.graph.filterTargets) filter.value = filter.dataset.filterKey === 'tier' ? node.dataset.tier : '';
                this.graph.updateList();
            }
            this.graph.returnFocus = node.querySelector('summary');
            const requirement = document.getElementById(requirementId);
            this.mode = mode === 'dependances' ? mode : 'etapes';
            this.requirement = null;
            if (mode === 'fiche' && requirement && this.graph.prerequisitePath(node.dataset.nodeKey).has(requirement.dataset.nodeKey)) {
                this.mode = 'fiche';
                this.requirement = requirement;
            }
            this.graph.selectNode(node.dataset.nodeKey);
        } finally { this.restoring = false; }
    }

    address(hash) {
        if (this.restoring || location.hash === hash) return;
        const url = new URL(location.href);
        url.hash = hash;
        history.pushState(history.state, '', url);
    }

    begin(key) {
        if (this.restoring) return;
        this.mode = 'etapes';
        this.requirement = null;
        this.address('#' + this.graph.byKey.get(key).id);
    }
    clear() { this.address(''); }

    show(mode, requirement = null) {
        this.mode = mode;
        this.requirement = requirement;
        const node = this.graph.byKey.get(this.graph.selected);
        const suffix = mode === 'fiche' ? '/fiche/' + requirement.id : mode === 'dependances' ? '/dependances' : '';
        this.address('#' + node.id + suffix);
        this.render();
        this.graph.panelTarget.scrollIntoView({block:'start',behavior:'instant'});
        this.graph.detailTarget.querySelector('h2').focus({preventScroll:true});
    }

    hero(node, caption) {
        const section = element('header', 'guide-hero');
        const content = element('div');
        const title = element('h2', '', node.dataset.label);
        title.tabIndex = -1;
        content.append(element('p', 'guide-kicker', node.querySelector('.tech-node-kind').textContent), title, element('p', 'guide-meta', caption));
        section.append(content, art(node, true));
        return section;
    }

    row(req, historical) {
        const parent = this.graph.byKey.get(this.graph.requirementKey(req));
        const item = element('li', 'guide-row');
        const content = element('div');
        const label = parent ? button(req.label, () => this.show('fiche', parent), 'guide-name') : element('strong', '', req.label);
        const state = historical ? 'Historique' : req.met ? '✓ Rempli' : '○ Manquant';
        item.dataset.state = historical ? 'historical' : req.met ? 'met' : 'missing';
        content.append(element('small', 'guide-kicker', req.group === 'technologies' ? 'Recherche / Univers' : 'Infrastructure / ' + this.colony), label,
            element('span', 'guide-meta', state + (req.level != null ? ' · Niveau ' + req.current + ' sur ' + req.level + ' requis' : ' · Condition de déblocage')));
        if (parent) item.append(art(parent));
        item.append(content);
        return item;
    }

    render() {
        const g = this.graph, node = g.byKey.get(g.selected), detail = g.detailTarget;
        const requirements = g.requirements.get(g.selected);
        const historical = node.dataset.acquired === 'true';
        const scope = node.dataset.nodeKey.startsWith('technologies:') ? 'dans cet univers' : 'sur ' + this.colony;
        detail.dataset.guideView = [g.selected,this.mode,this.requirement?.id || ''].join('/');
        detail.replaceChildren();
        if (this.mode === 'fiche' && this.requirement) {
            const target = this.requirement;
            const req = g.prerequisitePath(g.selected).get(target.dataset.nodeKey);
            detail.append(this.hero(target, target.querySelector('.tech-node-bottom').textContent.trim()));
            const facts = element('section', 'guide-scope');
            facts.append(element('h3', '', req.level == null ? 'Condition de déblocage' : 'Niveau visé'));
            if (req.level != null) facts.append(element('strong', '', 'Niveau actuel ' + req.current + ' · Niveau requis ' + req.level));
            facts.append(element('p', '', 'Pour ' + node.dataset.label + ' · ' + this.colony));
            const actions = element('div','guide-actions');
            actions.append(catalogueLink(target, 'Ouvrir dans le catalogue'), button('Revenir à l’objectif', () => this.show('etapes')));
            if (target.dataset.guideDescription) {
                detail.append(element('h3','guide-heading','Effet de cet élément'), element('p','guide-description',target.dataset.guideDescription));
            }
            detail.append(facts, actions);
            return;
        }
        const met = requirements.filter(r => r.met).length;
        detail.append(this.hero(node, historical ? 'Accès acquis définitivement ' + scope : requirements.length ? 'Déblocage initial · ' + met + ' / ' + requirements.length + ' conditions remplies' : 'Accessible sans prérequis'));
        const dependencies = this.mode === 'dependances';
        detail.append(element('h3','guide-heading',dependencies ? 'Dépendances' : 'Étapes de déblocage'));
        const layout = element('div', dependencies ? 'guide-flow guide-dependencies' : 'guide-flow');
        const list = element(dependencies ? 'ul' : 'ol','guide-rows');
        for (const req of requirements) list.append(this.row(req, historical));
        if (!requirements.length) list.append(element('li','guide-scope','Aucun prérequis direct.'));
        layout.append(list);
        const scopeBox = element('aside','guide-scope');
        scopeBox.append(element('p','guide-kicker','Objectif de ' + this.colony), element('strong','','Accès au rang ' + node.dataset.tierLabel.toLocaleLowerCase('fr')),
            element('p','',historical ? 'Les conditions indiquées sont historiques.' : 'Une fois acquis, cet accès est conservé ' + scope + '.'));
        layout.append(scopeBox);
        detail.append(layout);
        if (dependencies) {
            const earlier = [...g.prerequisitePath(g.selected)].filter(([key]) => !requirements.some(r => g.requirementKey(r) === key));
            if (earlier.length) {
                const more = element('details','guide-secondary');
                more.append(element('summary','', 'Étapes précédentes (' + earlier.length + ')'));
                g.appendRequirements(more, earlier.map(([,r])=>r));
                detail.append(more);
            }
            const children = g.nodes.filter(child => g.parents.get(child.dataset.nodeKey).includes(g.selected));
            const unlocks = element('details','guide-secondary');
            unlocks.append(element('summary','', 'Déblocages directs (' + children.length + ')'));
            if (!children.length) unlocks.append(element('p','','Aucun déblocage direct.'));
            for (const child of children) {
                const condition = g.requirements.get(child.dataset.nodeKey).find(r => g.requirementKey(r) === g.selected);
                g.jumpButton(unlocks, child.dataset.nodeKey, child.dataset.label + (condition?.level != null ? ' · Niveau ' + condition.level + ' requis' : ''));
            }
            detail.append(unlocks);
        }
        const recommendation = technologyGuideGoal(node).recommendation;
        const next = recommendation.state === 'step' && g.byKey.get(g.requirementKey(recommendation.requirement));
        const actions = element('div','guide-actions');
        if (next && g.prerequisitePath(g.selected).has(next.dataset.nodeKey))
            actions.append(button('Ouvrir ' + next.dataset.label, () => this.show('fiche',next),'primary'));
        else if (next) actions.append(catalogueLink(next,'Ouvrir ' + next.dataset.label));
        if (!next || recommendation.state !== 'step') actions.append(catalogueLink(node,'Ouvrir la fiche du catalogue'));
        else actions.append(catalogueLink(node,'Fiche de l’objectif','secondary'));
        const mode = button(dependencies ? 'Voir les étapes' : 'Voir les dépendances', () => this.show(dependencies ? 'etapes' : 'dependances'));
        const follow = button(g.goalKey === g.selected ? 'Retirer l’objectif suivi' : 'Suivre cet objectif', () => {
            g.goalKey = g.goalKey === g.selected ? null : g.selected;
            g.saveGoal(); g.updateGoal(); this.render(); detail.querySelector('.technology-follow').focus();
        });
        follow.classList.add('technology-follow');
        detail.append(element('p','guide-next',technologyGuideRecommendationText(recommendation)),actions);
        actions.append(mode,follow);
    }
}
