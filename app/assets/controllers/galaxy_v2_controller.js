import { Controller } from '@hotwired/stimulus';

const clamp = (value, min, max) => Math.max(min, Math.min(max, value));
const galaxyHelp = 'Glisser pour naviguer · Molette pour zoomer · Cliquer sur un système pour afficher sa fiche';
const solarHelp = 'Cliquez sur une planète pour sa vue rapprochée ; utilisez la liste pour sa fiche.';
const missionColors = {
    explore: '#00d4ff', spy: '#a78bfa', colonize: '#2dd4a0', transport: '#34d399',
    guild_hall_convoy: '#69dcc0', market: '#ffd378', attack: '#f43f5e', conquer: '#ffb040', defend: '#60a5fa', orbit: '#f472b6', station: '#2dd4a0',
};
const mapMarkers = {
    unknown: { symbol: '?', color: '#ffda66', label: 'Inexploré' },
    own: { symbol: '⌂', color: '#66deff', label: 'Vos planètes' },
    guild: { symbol: '⬟', label: 'Même guilde' },
    'allied-guild': { symbol: '⬟', label: 'Guilde alliée' },
    commander: { symbol: '⬟', label: 'Allié commandant' },
    'non-aggression': { symbol: '⬟', label: 'Pacte de non-agression' },
    defense: { symbol: '⬟', label: 'Pacte de défense' },
    enemy: { symbol: '⚔', label: 'Joueur ennemi' },
    neutral: { symbol: '⬟', color: '#b4c2d2', label: 'Joueur neutre' },
    npc: { symbol: '◆', color: '#ff8a00', label: 'PNJ' },
    uninhabited: { symbol: '○', color: '#b4c2d2', label: 'Inhabitée' },
};
const npcLevels = [
    { symbol: '◆', color: '#55b6ff', label: 'PNJ · niveaux 1–3' },
    { symbol: '◆', color: '#bd8bff', label: 'PNJ · niveaux 4–6' },
    { symbol: '◆', color: '#ff70e7', label: 'PNJ · niveau 7 et plus' },
];
const starColors = ['#7190ff', '#9db9ff', '#d1dcff', '#fff1c5', '#ffe28c', '#ffbd70', '#ff775f'];
const planetPalettes = [
    { land: [61, 126, 150], sea: [22, 54, 104], cloud: [229, 238, 246], glow: '#67c9ff' },
    { land: [164, 116, 61], sea: [83, 56, 34], cloud: [239, 210, 161], glow: '#ffbe72' },
    { land: [81, 128, 74], sea: [26, 67, 103], cloud: [229, 238, 239], glow: '#72d6c5' },
    { land: [152, 105, 178], sea: [61, 46, 116], cloud: [221, 215, 247], glow: '#b8a4ff' },
    { land: [166, 183, 193], sea: [61, 112, 148], cloud: [241, 247, 252], glow: '#b7eaff' },
    { land: [177, 74, 54], sea: [70, 38, 42], cloud: [206, 143, 117], glow: '#ff9068' },
];

/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static targets = [
        'scene', 'galaxyCanvas', 'systemCanvas', 'planetCanvas', 'location', 'coordinates',
        'searchInput', 'searchResults', 'searchClear', 'searchStatus', 'tooltip', 'systemBack', 'planetBack',
        'systemPanel', 'systemContent', 'planetPanel', 'planetContent', 'minimapWrap',
        'minimapCanvas', 'fleetLog', 'emptyFlightLog', 'guildFlightFilter', 'motionToggle', 'galaxySelect', 'mapHelp',
        'mapMode', 'mapModeLabel', 'legend', 'filterToggle', 'mapSettings', 'layoutButton',
        'stations', 'hallStation', 'pirateStation', 'marketStation', 'northpol', 'voraclys',
    ];

    static values = { map: Object, reducedMotion: Boolean };

    connect() {
        this.gameMap = this.mapValue;
        this.solarLayoutCache = null;
        this.solarEventTime = 0;
        for (const marker of this.northpolTargets) {
            const globe = marker.querySelector('canvas');
            this.drawPlanetGlobe(globe.getContext('2d'), 36, 36, 32, planetPalettes[4]);
        }
        this.localFirstSteps = this.element.closest('main')?.querySelector('[data-gv2-local-first-steps]');
        this.hoveredStation = this.focusedStation = this.displayedStation = null;
        this.systems = this.gameMap.systems.map((system) => ({ ...system, planets: system.planets || [] }));
        this.overviewGalaxies = [];
        if (this.gameMap.overviewSystems?.length) {
            for (const option of this.galaxySelectTarget.options) {
                if (Number(option.value)) this.overviewGalaxies.push({ id: Number(option.value), name: option.text, y: 0 });
            }
            this.systems.push(...this.gameMap.overviewSystems.map(system => ({ ...system, remote: true, planets: [] })));
        }
        this.systemById = new Map(this.systems.map((system) => [Number(system.id), system]));
        this.scopeCoordinates = this.overviewGalaxies.length ? '—' : this.gameMap.galaxy || '—';
        this.canZoomToOverview = !this.overviewGalaxies.length && this.galaxySelectTarget.options.length > 2;
        this.flights = (this.gameMap.flights || []).map((flight) => ({
            ...flight,
            originSystem: this.systemById.get(Number(flight.originSystemId)),
            destinationSystem: this.systemById.get(Number(flight.destinationSystemId)),
            trail: [],
        }));
        this.setMarketTraffic(this.gameMap.marketTraffic);
        this.setCampaignTraffic(this.gameMap.campaignTraffic);
        this.relayTraffic = this.gameMap.relayTraffic ?? null;
        this.showGuildFlights = true;
        this.updateGuildFlightFilter(this.gameMap.guildFilterAvailable);
        this.serverClockOffset = Date.parse(this.gameMap.serverNow || new Date().toISOString()) - Date.now();
        this.selectedSystem = null;
        this.selectedPlanet = null;
        this.mode = 'galaxy';
        this.mapMode = 'exploration';
        this.layout = 'spiral';
        this.layoutStorageKey = 'genesis-galaxy-layout:' + this.element.dataset.layoutKey;
        try {
            const savedLayout = localStorage.getItem(this.layoutStorageKey);
            if (['spiral', 'grid'].includes(savedLayout)) this.layout = savedLayout;
        } catch {
            // Le refus du stockage local ne doit pas empêcher l’accès à la carte.
        }
        this.systemScale = 1;
        this.systemCamera = { x: 0, y: 0 };
        this.planetScale = 1;
        this.pointers = new Map();
        this.hiddenMarkers = new Set();
        const styles = getComputedStyle(this.element);
        this.markerColors = Object.fromEntries(Object.entries(mapMarkers).map(([type, marker]) =>
            [type, marker.color || styles.getPropertyValue('--relation-' + type).trim()]));
        this.updateLegend();
        this.element.querySelector('.gv2-legend').open = false;
        this.drag = null;
        this.hoveredSystem = null;
        this.frameId = null;
        this.lastFrame = 0;
        this.elapsed = 0;
        this.lastClockPaint = 0;
        this.baseCamera = { x: 0, y: 0 };
        this.camera = { x: 0, y: 0 };
        this.targetZoom = 1;
        this.zoom = 1;
        this.baseZoom = 1;
        this.motionReduced = this.reducedMotionValue || window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        this.random = this.seededRandom((this.gameMap.localGalaxyId || 1) * 7919);
        this.projectSystems();
        this.updateLayoutButtons();
        this.makeDecorativeStars();
        if (this.overviewGalaxies?.length) this.overviewTexture = this.makeOverviewTexture();
        this.bindEvents();
        this.resizeObserver = new ResizeObserver(() => this.resize());
        this.resizeObserver.observe(this.sceneTarget);
        this.visibilityHandler = () => {
            if (document.hidden) {
                this.stopLoop();
                if (this.timerInterval) window.clearInterval(this.timerInterval);
                this.timerInterval = null;
                return;
            }
            if ((this.flights.length || this.marketFlights.length) && !this.timerInterval) this.timerInterval = window.setInterval(() => this.updateFlightTimers(), 1000);
            this.updateFlightTimers();
            this.startLoop();
        };
        document.addEventListener('visibilitychange', this.visibilityHandler);
        this.resize();
        this.indexSearch();
        this.updateMotionButton();
        this.timerInterval = (this.flights.length || this.marketFlights.length) ? window.setInterval(() => this.updateFlightTimers(), 1000) : null;
        this.updateFlightTimers();
        this.fleetRefreshHandler = event => this.refreshVisibleFleets(event.detail);
        window.addEventListener('genesis:visible-fleets', this.fleetRefreshHandler);
        this.privateTrafficUnavailableHandler = () => this.clearPrivateTraffic();
        window.addEventListener('genesis:private-map-traffic-unavailable', this.privateTrafficUnavailableHandler);
        const initialSystem = this.systemById.get(Number(this.gameMap.selectedSystemId));
        if (window.location.hash === '#ma-colonie' && this.systemById.has(Number(this.gameMap.origin?.systemId))) this.centerHome();
        else if (initialSystem) {
            this.previewSystem(initialSystem, false);
            if (initialSystem.northpol || initialSystem.voraclys) {
                this.camera = { x: initialSystem.wx, y: initialSystem.wy };
                this.hasUserCamera = true;
            }
            if (location.hash === '#alerte') {
                const id = Number(new URL(location.href).searchParams.get('vol'));
                const flight = this.flights.find(row => row.watchApproach && row.id === id && row.destinationSystem === initialSystem);
                const origin = flight?.originSystem ?? initialSystem;
                const part = flight ? this.flightProgress(flight, Date.now() + this.serverClockOffset) : 1;
                this.camera = { x: origin.wx + (initialSystem.wx - origin.wx) * part, y: origin.wy + (initialSystem.wy - origin.wy) * part };
                this.hasUserCamera = true;
            }
        }
        this.startLoop();
    }

    disconnect() {
        this.stopLoop();
        if (this.timerInterval) window.clearInterval(this.timerInterval);
        this.resizeObserver?.disconnect();
        document.removeEventListener('visibilitychange', this.visibilityHandler);
        window.removeEventListener('genesis:visible-fleets', this.fleetRefreshHandler);
        window.removeEventListener('genesis:private-map-traffic-unavailable', this.privateTrafficUnavailableHandler);
        this.unbindEvents();
    }

    refreshVisibleFleets(data) {
        if (Number(data.galaxy) !== Number(this.element.dataset.surveillanceGalaxy)
            || Boolean(data.overview) !== Boolean(this.overviewGalaxies?.length)) return;
        this.serverClockOffset = Date.parse(data.serverNow) - Date.now();
        if (data.voraclys) this.syncVoraclys(data.voraclys);
        this.flights = data.flights.map(flight => ({
            ...flight,
            originSystem: this.systemById.get(Number(flight.originSystemId)),
            destinationSystem: this.systemById.get(Number(flight.destinationSystemId)),
            trail: [],
        }));
        this.setMarketTraffic(data.marketTraffic);
        this.setCampaignTraffic(data.campaignTraffic);
        this.relayTraffic = data.relayTraffic ?? null;
        this.fleetLogTarget.innerHTML = data.fleetLog;
        this.updateGuildFlightFilter(data.guildFilterAvailable);
        this.applyFleetFilter();
        if ((this.flights.length || this.marketFlights.length) && !this.timerInterval && !document.hidden)
            this.timerInterval = window.setInterval(() => this.updateFlightTimers(), 1000);
        this.updateFlightTimers();
        this.drawFrame(0);
    }

    syncVoraclys(signals) {
        const signature = JSON.stringify(signals);
        if (this.voraclysSignature === signature) return;
        this.voraclysSignature = signature;
        const layer = this.element.querySelector('[data-gv2-voraclys-layer]');
        const markerFocus = layer.contains(document.activeElement) ? document.activeElement.dataset.eventId : null;
        const sightingFocus = document.activeElement.closest('.gv2-voraclys-sighting');
        const actionHadFocus = document.activeElement.matches('a');
        // Ne remplacer que les signaux publics. Les formulaires de la fiche gardent leur saisie.
        layer.innerHTML = signals.map(signal => signal.marker).join('');
        for (const system of this.systems) {
            const here = signals.filter(signal => Number(signal.system) === system.id);
            if (!here.length && !system.voraclys) continue;
            system.voraclys = here.length > 0;
            system.cocoon = here.some(signal => signal.phase === 'cocoon');
            const template = this.element.querySelector('template[data-gv2-system="' + system.id + '"]');
            const roots = [template.content];
            if (system === this.selectedSystem) roots.push(this.systemContentTarget);
            for (const root of roots) {
                for (const previous of root.querySelectorAll('.gv2-voraclys-sighting')) previous.remove();
                const enter = root.querySelector('.gv2-enter-system');
                enter.hidden = !(system.known || system.northpol || system.voraclys);
                enter.insertAdjacentHTML('afterend', here.map(signal => signal.sighting).join(''));
                if (this.gameMap.origin?.planetId) {
                    for (const link of root.querySelectorAll('.gv2-voraclys-sighting a')) {
                        const url = new URL(link.getAttribute('href'), window.location.origin);
                        url.searchParams.set('colony', this.gameMap.origin.planetId);
                        link.href = url.href;
                    }
                }
            }
        }
        this.indexSearch();
        this.drawFrame(0);
        if (markerFocus) {
            const marker = this.voraclysTargets.find(node => node.dataset.eventId === markerFocus && !node.hidden);
            (marker || this.searchInputTarget).focus({preventScroll:true});
        } else if (sightingFocus) {
            const section = this.systemContentTarget.querySelector('.gv2-voraclys-sighting[data-event-id="' + sightingFocus.dataset.eventId + '"]');
            const control = actionHadFocus ? section?.querySelector('a') : null;
            (control || section?.querySelector('h3') || this.searchInputTarget).focus({preventScroll:true});
        }
    }

    setMarketTraffic(convoys = []) {
        // Chaque station suit le centre projeté de sa galaxie.
        // Elle ne rejoint jamais le catalogue des systèmes ou des cibles.
        this.marketFlights = convoys.map(convoy => {
            const colony = this.systemById.get(Number(convoy.colonySystemId));
            const station = this.overviewGalaxies?.find(group => group.id === convoy.stationGalaxyId) || (convoy.stationHere ? { wx: 0, wy: 0 } : null);
            return {
                ...convoy, mission: 'market', ownedByCurrentPlayer: true, trail: [],
                status: convoy.destinationOnly ? 'station_waiting' : (convoy.status === 'outbound' ? 'traveling' : 'returning'),
                originSystem: colony, originGalaxy: colony ? this.gameMap.galaxy : null,
                destinationSystem: convoy.destinationOnly ? colony : station,
                destinationGalaxy: (convoy.destinationOnly ? colony : station) ? this.gameMap.galaxy : null,
            };
        });
    }

    setCampaignTraffic(traffic = []) {
        this.campaignTraffic = traffic;
        // Les trajets privés ne sont pas des Fleet. Réutiliser le dessin des trajets
        // seulement pour les ancres effectivement publiées par la projection propriétaire.
        this.campaignFlights = traffic.filter(row => row.eta && row.departure).map(row => {
            const systems = row.systems.map(id => this.systemById.get(Number(id))).filter(system => system?.known);
            return {
                id: row.mission,
                mission: 'pirate_campaign',
                status: 'traveling',
                departureAt: row.departure,
                arrivalAt: row.eta,
                originSystem: systems[0],
                destinationSystem: systems[1],
                originGalaxy: this.gameMap.galaxy,
                destinationGalaxy: this.gameMap.galaxy,
                trail: [],
            };
        });
        this.pirateSystems = new Set(traffic.filter(row => row.kind === 'pirates')
            .flatMap(row => row.systems.map(Number)));
    }

    updateGuildFlightFilter(available) {
        // Le contrôle reste en dehors du fragment renouvelé : le choix et le focus ne sautent pas au polling.
        if (!available && this.guildFlightFilterTarget.contains(document.activeElement)) {
            const fallback = this.filterToggleTarget.getClientRects().length
                ? this.filterToggleTarget
                : this.mapModeTargets.find(button => button.getAttribute('aria-pressed') === 'true');
            fallback?.focus();
        }
        this.guildFlightFilterTarget.hidden = !available;
    }

    toggleGuildFlights(event) {
        this.showGuildFlights = event.currentTarget.checked;
        for (const flight of this.flights) if (flight.guildFlight) flight.trail = [];
        this.applyFleetFilter();
        this.drawFrame(0);
    }

    applyFleetFilter() {
        for (const row of this.fleetLogTarget.querySelectorAll('[data-guild-flight]')) {
            row.hidden = !this.showGuildFlights;
        }
        const hasTraffic = this.flights.some(flight => !flight.guildFlight || this.showGuildFlights)
            || this.marketFlights.length > 0 || this.campaignTraffic.length > 0;
        this.emptyFlightLogTarget.hidden = hasTraffic;
        this.element.querySelector('[data-galaxy-v2-empty-label]').hidden = hasTraffic;
        const log = this.element.querySelector('.gv2-flight-log');
        if (hasTraffic && (this.marketFlights.length || this.campaignTraffic.length || this.showGuildFlights && this.flights.some(flight => flight.guildFlight))
            && log.classList.contains('is-empty')) log.open = true;
        log.classList.toggle('is-empty', !hasTraffic);
    }

    clearPrivateTraffic() {
        this.syncVoraclys([]);
        this.setMarketTraffic();
        this.setCampaignTraffic();
        this.relayTraffic = null;
        this.flights = this.flights.filter(flight => !flight.guildFlight && !flight.watchApproach && !flight.watchBattle);
        for (const row of this.fleetLogTarget.querySelectorAll('[data-campaign-kind], [data-guild-flight], [data-market-trade], [data-watch-flight]')) row.remove();
        this.updateGuildFlightFilter(false);
        this.applyFleetFilter();
        this.drawFrame(0);
    }

    seededRandom(seed) {
        let value = (seed | 0) || 1;
        return () => {
            value = (value * 16807) % 2147483647;
            return (value - 1) / 2147483646;
        };
    }

    makeDecorativeStars() {
        const random = this.seededRandom((this.gameMap.localGalaxyId || 1) * 104729);
        this.backgroundStars = Array.from({ length: 1050 }, () => ({
            x: random(), y: random(), size: random() * 1.65 + .4, phase: random() * Math.PI * 2,
            alpha: .27 + random() * .65,
        }));
        const minimapRandom = this.seededRandom((this.gameMap.localGalaxyId || 1) * 7919 + 3511);
        this.minimapStars = Array.from({ length: 86 }, () => {
            const angle = minimapRandom() * Math.PI * 2;
            const radius = Math.sqrt(minimapRandom());
            return {
                x: Math.cos(angle) * radius,
                y: Math.sin(angle) * radius,
                size: .45 + minimapRandom() * .75,
                alpha: .22 + minimapRandom() * .5,
                color: minimapRandom() < .5 ? '#a7d9ff' : '#ffe1ae',
            };
        });
        this.dust = Array.from({ length: 5200 }, () => {
            const arm = Math.floor(random() * 8);
            const radial = Math.sqrt(random());
            const distance = 80 + radial * this.galaxyExtentX * .96;
            const angle = arm * Math.PI / 4 + radial * 1.8 + (random() - .5) * (.13 + radial * .32);
            return {
                x: Math.cos(angle) * distance,
                y: Math.sin(angle) * distance,
                size: .45 + random() * 2.5,
                color: random() < .28 ? [119, 174, 236] : random() < .52 ? [246, 194, 132] : random() < .78 ? [184, 160, 239] : [129, 218, 224],
                alpha: .12 + random() * .42, phase: random() * Math.PI * 2,
            };
        });
        this.nebulae = Array.from({ length: 58 }, () => {
            const arm = Math.floor(random() * 8);
            const radial = .12 + random() * .82;
            const distance = 140 + radial * this.galaxyExtentX * .9;
            const angle = arm * Math.PI / 4 + radial * 1.8 + (random() - .5) * .42;
            return {
                x: Math.cos(angle) * distance, y: Math.sin(angle) * distance,
                radius: 180 + random() * 420, hue: random() < .52 ? [55, 130, 222] : [163, 93, 209],
                alpha: .055 + random() * .09, phase: random() * Math.PI * 2,
            };
        });
    }

    galaxyArmPoint(arm, progress) {
        const t = clamp(progress, 0, 1);
        const radius = .09 + t * .86;
        const angle = arm * Math.PI / 4 + t * 1.8;
        return {
            wx: Math.cos(angle) * radius * this.galaxyExtentX,
            wy: Math.sin(angle) * radius * this.galaxyExtentY,
        };
    }

    projectSystems() {
        // La géographie physique vient du serveur ; le décor ne crée aucun faux système.
        this.galaxyExtentX = Number(this.gameMap.geometry.extent) * 100;
        this.galaxyExtentY = this.galaxyExtentX;
        this.decorativeSystems = [];
        if (!this.systems.length) return;
        this.systems.forEach((system) => {
            const random = this.seededRandom(Number(system.id) * 7919 + 47);
            system.starColor = starColors[Math.floor(random() * starColors.length)];
            system.starRadius = .65 + random() * 1.6;
            system.pulse = random() * Math.PI * 2;
            system.planets.forEach((planet) => {
                const visualRandom = this.seededRandom(Number(planet.id) * 92821 + 13);
                planet.visual = {
                    palette: planetPalettes[Math.floor(visualRandom() * planetPalettes.length)],
                    kind: visualRandom() < .28 ? 'gas' : (visualRandom() < .46 ? 'ice' : 'terrestrial'),
                    radius: 4.3 + visualRandom() * 3.8,
                    orbitRadius: 84 + (Number(planet.position) || 1) * 42,
                    angle: visualRandom() * Math.PI * 2,
                    speed: .055 / Math.sqrt(Number(planet.position) || 1),
                    ring: visualRandom() > .78,
                    moonAngle: visualRandom() * Math.PI * 2,
                    moonDistance: 11 + visualRandom() * 8,
                    moonSize: 1.2 + visualRandom() * 1.5,
                    seed: Number(planet.id) * 113 + 19,
                    rotation: 0,
                    texture: null,
                    sphereCanvas: null,
                    sphereContext: null,
                    spherePixels: null,
                    sphereSize: 256,
                };
            });
        });
        this.projectLayout();
        this.flights.forEach((flight) => {
            flight.originSystem = this.systemById.get(Number(flight.originSystemId));
            flight.destinationSystem = this.systemById.get(Number(flight.destinationSystemId));
            flight.trail = [];
        });
    }

    projectLayout() {
        if (!this.systems.length) return;
        const extent = this.galaxyExtentX;
        const groups = this.overviewGalaxies?.length ? this.overviewGalaxies : [{ id: this.systems[0].galaxyId }];
        let left = 0;
        for (const group of groups) {
            const systems = this.systems.filter(system => system.galaxyId === group.id);
            const grid = systemGridBounds(systems);
            const centerX = (grid.minX + grid.maxX) / 2, centerY = (grid.minY + grid.maxY) / 2;
            for (const system of systems) {
                system.wx = (this.layout === 'spiral' ? system.physical.x : system.x - centerX) * 100;
                system.wy = (this.layout === 'spiral' ? system.physical.y : system.y - centerY) * 100;
            }
            group.radius = Math.max(extent, ...systems.map(system => Math.max(Math.abs(system.wx), Math.abs(system.wy))));
            group.x = left + group.radius;
            left = group.x + group.radius + extent * .6;
        }
        if (!this.overviewGalaxies?.length) {
            this.systemBounds = { minX: -extent, maxX: extent, minY: -extent, maxY: extent };
            return;
        }
        // Garder le noyau local en (0,0) conserve les repères de station et de trafic.
        const originX = groups.find(group => group.id === this.gameMap.localGalaxyId).x;
        for (const group of groups) {
            group.x -= originX;
            group.wx = group.x;
            group.wy = 0;
            for (const system of this.systems) {
                if (system.galaxyId === group.id) system.wx += group.x;
            }
        }
        const radius = Math.max(...groups.map(group => group.radius));
        this.systemBounds = {
            minX: groups[0].x - groups[0].radius, maxX: groups.at(-1).x + groups.at(-1).radius,
            minY: -radius, maxY: radius,
        };
    }

    changeLayout(event) {
        const layout = event.currentTarget.dataset.layout;
        if (!['spiral', 'grid'].includes(layout) || this.mode !== 'galaxy') return;
        this.layout = layout;
        this.projectLayout();
        this.hasUserCamera = false;
        this.fitGalaxy();
        if (this.selectedSystem?.northpol || this.selectedSystem?.voraclys) {
            this.camera = { x: this.selectedSystem.wx, y: this.selectedSystem.wy };
            this.hasUserCamera = true;
        }
        this.hoveredSystem = null;
        this.tooltipTarget.hidden = true;
        this.flights.forEach(flight => { flight.trail = []; });
        this.updateLayoutButtons();
        this.drawFrame(0);
        try {
            localStorage.setItem(this.layoutStorageKey, layout);
        } catch {
            // La préférence reste valable dans la page même sans stockage persistant.
        }
    }

    updateLayoutButtons() {
        this.layoutButtonTargets.forEach(button => button.setAttribute('aria-pressed', String(button.dataset.layout === this.layout)));
        this.element.dataset.layout = this.layout;
        const layoutNote = this.element.querySelector('.gv2-layout-note');
        layoutNote.textContent = this.layout === 'grid'
            ? 'Grille de repérage : écarts visuels indicatifs, distances calculées dans la spirale.'
            : 'Spirale réelle : les écarts entre systèmes représentent leurs distances hyperspatiales.';
        if (this.overviewGalaxies?.length) layoutNote.textContent += ' L’espacement entre galaxies est schématique.';
    }

    bindEvents() {
        this.pointerDownHandler = (event) => this.pointerDown(event);
        this.pointerMoveHandler = (event) => this.pointerMove(event);
        this.pointerUpHandler = (event) => this.pointerUp(event);
        this.wheelHandler = (event) => {
            if (event.target.closest('button, input, select, textarea, a, .gv2-hud, .gv2-map-settings, .gv2-map-controls, .gv2-minimap, .gv2-flight-log, .gv2-system-panel, .gv2-planet-panel')) return;
            this.wheel(event);
        };
        this.systemClickHandler = (event) => this.systemCanvasClick(event);
        this.systemDoubleClickHandler = (event) => this.systemCanvasDoubleClick(event);
        this.minimapPointerHandler = (event) => this.minimapPointer(event);
        this.searchOutsideHandler = (event) => {
            if (!event.target.closest('.gv2-search')) this.hideSearchResults();
        };

        this.sceneTarget.addEventListener('pointerdown', this.pointerDownHandler);
        this.sceneTarget.addEventListener('pointermove', this.pointerMoveHandler);
        this.pointerLeaveHandler = () => this.pointerLeave();
        this.sceneTarget.addEventListener('pointerleave', this.pointerLeaveHandler);
        this.sceneTarget.addEventListener('pointerup', this.pointerUpHandler);
        this.sceneTarget.addEventListener('pointercancel', this.pointerUpHandler);
        this.sceneTarget.addEventListener('wheel', this.wheelHandler, { passive: false });
        this.systemCanvasTarget.addEventListener('click', this.systemClickHandler);
        this.systemCanvasTarget.addEventListener('dblclick', this.systemDoubleClickHandler);

        this.minimapCanvasTarget.addEventListener('pointerdown', this.minimapPointerHandler);
        this.searchOutsideHandler = this.searchOutsideHandler.bind(this);
        document.addEventListener('pointerdown', this.searchOutsideHandler);
        this.motionPreferenceChange = (event) => {
            this.motionReduced = event.matches || this.reducedMotionValue;
            this.updateMotionButton();
            this.refreshMotion();
        };
        this.motionMedia = window.matchMedia('(prefers-reduced-motion: reduce)');
        this.motionMedia.addEventListener?.('change', this.motionPreferenceChange);
    }

    unbindEvents() {
        this.pointers.clear();
        this.pinch = null;
        this.sceneTarget.removeEventListener('pointerdown', this.pointerDownHandler);
        this.sceneTarget.removeEventListener('pointermove', this.pointerMoveHandler);
        this.sceneTarget.removeEventListener('pointerleave', this.pointerLeaveHandler);
        this.sceneTarget.removeEventListener('pointerup', this.pointerUpHandler);
        this.sceneTarget.removeEventListener('pointercancel', this.pointerUpHandler);
        this.sceneTarget.removeEventListener('wheel', this.wheelHandler);
        this.systemCanvasTarget.removeEventListener('click', this.systemClickHandler);
        this.systemCanvasTarget.removeEventListener('dblclick', this.systemDoubleClickHandler);

        this.minimapCanvasTarget.removeEventListener('pointerdown', this.minimapPointerHandler);
        document.removeEventListener('pointerdown', this.searchOutsideHandler);
        this.motionMedia?.removeEventListener?.('change', this.motionPreferenceChange);
    }

    resize() {
        const rect = this.sceneTarget.getBoundingClientRect();
        if (!rect.width || !rect.height) return;
        this.width = rect.width;
        this.height = rect.height;
        this.dpr = Math.min(window.devicePixelRatio || 1, 1.75);
        for (const canvas of [this.galaxyCanvasTarget, this.systemCanvasTarget, this.planetCanvasTarget]) {
            canvas.width = Math.round(this.width * this.dpr);
            canvas.height = Math.round(this.height * this.dpr);
            canvas.style.width = this.width + 'px';
            canvas.style.height = this.height + 'px';
            canvas.getContext('2d').setTransform(this.dpr, 0, 0, this.dpr, 0, 0);
        }
        const miniRect = this.minimapCanvasTarget.getBoundingClientRect();
        this.minimapCanvasTarget.width = Math.max(1, Math.round(miniRect.width * this.dpr));
        this.minimapCanvasTarget.height = Math.max(1, Math.round(miniRect.height * this.dpr));
        this.minimapContext = this.minimapCanvasTarget.getContext('2d');
        this.minimapContext.setTransform(this.dpr, 0, 0, this.dpr, 0, 0);
        this.fitGalaxy();
        this.drawFrame(0);
    }

    fitGalaxy() {
        const extent = this.galaxyExtentX || 2100;
        const points = this.systems || [];
        const bounds = this.overviewGalaxies?.length ? { ...this.systemBounds } : points.length ? {
            minX: Math.min(...points.map((system) => system.wx)),
            maxX: Math.max(...points.map((system) => system.wx)),
            minY: Math.min(...points.map((system) => system.wy)),
            maxY: Math.max(...points.map((system) => system.wy)),
        } : (this.systemBounds || { minX: -extent, maxX: extent, minY: -extent, maxY: extent });
        // Une carte peu dense peut regrouper tous ses systèmes sur un bras.
        // « Vue entière » doit cadrer aussi le noyau si le commerce est ouvert.
        if (this.hasMarketStationTarget) {
            bounds.minX = Math.min(0, bounds.minX);
            bounds.maxX = Math.max(0, bounds.maxX);
            bounds.minY = Math.min(0, bounds.minY);
            bounds.maxY = Math.max(0, bounds.maxY);
        }
        const viewport = {
            left: 28,
            right: this.width - 28,
            top: 32,
            bottom: this.height - 44,
        };
        const availableWidth = Math.max(160, viewport.right - viewport.left);
        const availableHeight = Math.max(160, viewport.bottom - viewport.top);
        const spanX = Math.max(extent * .9, bounds.maxX - bounds.minX + extent * .22);
        const spanY = Math.max(extent * .9, bounds.maxY - bounds.minY + extent * .22);
        this.baseZoom = clamp(Math.min(availableWidth / spanX, availableHeight / spanY), this.overviewGalaxies?.length ? .002 : .025, .8);
        let centerX = (bounds.minX + bounds.maxX) / 2;
        let centerY = (bounds.minY + bounds.maxY) / 2;
        if ((bounds.maxX - bounds.minX) * this.baseZoom > availableWidth * 1.15 || (bounds.maxY - bounds.minY) * this.baseZoom > availableHeight * 1.15) {
            const home = this.systemById.get(Number(this.gameMap.origin?.systemId));
            if (home) { centerX = home.wx; centerY = home.wy; }
        }
        this.baseCamera = {
            x: centerX - ((viewport.left + viewport.right) / 2 - this.width / 2) / this.baseZoom,
            y: centerY - ((viewport.top + viewport.bottom) / 2 - this.height / 2) / this.baseZoom,
        };
        if (!this.hasUserCamera) {
            this.camera = { ...this.baseCamera };
            this.zoom = this.targetZoom = this.baseZoom;
        }
    }

    startLoop() {
        if (this.motionReduced || document.hidden || this.frameId !== null) {
            this.drawFrame(0);
            return;
        }
        this.lastFrame = performance.now();
        this.frameId = requestAnimationFrame((time) => this.frame(time));
    }

    stopLoop() {
        if (this.frameId !== null) cancelAnimationFrame(this.frameId);
        this.frameId = null;
    }

    frame(time) {
        this.frameId = null;
        if (document.hidden || !this.element.isConnected) return;
        const dt = Math.min(.05, Math.max(0, (time - this.lastFrame) / 1000));
        this.lastFrame = time;
        this.elapsed += dt;
        this.zoom += (this.targetZoom - this.zoom) * Math.min(1, dt * 8);
        if (this.cameraAnimation) this.stepCameraAnimation(time);
        this.drawFrame(dt);
        if (!this.motionReduced) this.frameId = requestAnimationFrame((next) => this.frame(next));
    }

    drawFrame(dt) {
        if (!this.width || !this.height) return;
        if (this.mode === 'galaxy' || this.mode === 'transition-to-system' || this.mode === 'transition-to-galaxy') this.drawGalaxy(dt);
        if (this.mode === 'system' || this.mode === 'transition-to-planet' || this.mode === 'transition-to-system-from-planet') this.drawSystem(dt);
        if (this.mode === 'planet') this.drawPlanet(dt);
        if (this.mode === 'galaxy') this.drawMinimap();
        this.placeMarketStation();
        if (this.mode !== 'system' && this.hasNorthpolTarget) {
            for (const marker of this.northpolTargets) {
                const system = this.systemById.get(Number(marker.dataset.systemId));
                const point = this.galaxyPoint(system);
                this.placeSignal(marker, point, -25, 22 + Number(marker.dataset.stack) * 44);
            }
        }
        if (this.mode !== 'system' && this.hasVoraclysTarget) this.placeVoraclys();
    }

    placeVoraclys() {
        for (const marker of this.voraclysTargets) {
            const system = this.systemById.get(Number(marker.dataset.systemId));
            if (!system) continue;
            const target = this.galaxyPoint(system);
            let position = target;
            const source = this.systemById.get(Number(marker.dataset.source));
            if (source && marker.dataset.pursuit === '1' && this.mode === 'galaxy') {
                const start = Number(marker.dataset.start);
                const end = Number(marker.dataset.end);
                const now = (Date.now() + this.serverClockOffset) / 1000;
                const progress = end > start ? Math.max(0, Math.min(1, (now - start) / (end - start))) : 1;
                const from = this.galaxyPoint(source);
                const ctx = this.galaxyCanvasTarget.getContext('2d');
                ctx.save();
                ctx.strokeStyle = '#d1a2ff';
                ctx.lineWidth = 2;
                ctx.setLineDash([6, 5]);
                ctx.beginPath();
                ctx.moveTo(from.x, from.y);
                ctx.lineTo(target.x, target.y);
                ctx.stroke();
                ctx.restore();
                position = {x: from.x + (target.x - from.x) * progress, y: from.y + (target.y - from.y) * progress};
            }
            this.placeSignal(marker, position, 25 + Number(marker.dataset.stack) * 40, -22);
        }
    }

    inspectVoraclys(event) {
        const marker = event.currentTarget;
        this.previewSystem(this.systemById.get(Number(marker.dataset.systemId)), false);
        const heading = this.systemContentTarget.querySelector('.gv2-voraclys-sighting[data-event-id="' + marker.dataset.eventId + '"] h3');
        if (heading) {
            heading.focus({ preventScroll: true });
            const panel = this.systemPanelTarget;
            panel.scrollTop += heading.getBoundingClientRect().top - panel.getBoundingClientRect().top - 8;
            heading.scrollIntoView({ block: 'nearest' });
        }
    }

    placeMarketStation() {
        for (const marker of this.marketStationTargets) {
            const position = this.gatePosition(Number(marker.dataset.galaxyId));
            if (!position) continue;
            const point = this.galaxyPoint(position);
            this.placeMapMarker(marker, point.x, point.y);
        }
    }

    placeSignal(marker, point, dx, dy) {
        if (point.x < 0 || point.x > this.width || point.y < 0 || point.y > this.height) {
            this.placeMapMarker(marker, -50, -50);
            return;
        }
        this.placeMapMarker(marker, clamp(point.x + dx, 22, this.width - 22), clamp(point.y + dy, 22, this.height - 22));
    }

    placeMapMarker(link, x, y, mode = 'galaxy') {
        const visible = this.mode === mode && x >= 22 && y >= 22 && x <= this.width - 22 && y <= this.height - 22;
        if (visible) {
            const style = '--station-x:' + x.toFixed(1) + 'px;--station-y:' + y.toFixed(1) + 'px';
            if (link.getAttribute('style') !== style) link.setAttribute('style', style);
        } else if (document.activeElement === link) {
            (this.mode === 'system' ? this.systemBackTarget : this.searchInputTarget).focus({ preventScroll: true });
        }
        if (link.hidden === visible) {
            link.hidden = !visible;
            if (!visible) {
                if (this.hoveredStation === link) this.hoveredStation = null;
                if (this.focusedStation === link) this.focusedStation = null;
                this.updateStationLabel();
            }
        }
    }

    galaxyPoint(system) {
        const worldX = Number.isFinite(system.wx) ? system.wx : system.x;
        const worldY = Number.isFinite(system.wy) ? system.wy : system.y;
        return {
            x: this.width / 2 + (worldX - this.camera.x) * this.zoom,
            y: this.height / 2 + (worldY - this.camera.y) * this.zoom,
        };
    }

    drawGalaxy(dt) {
        const ctx = this.galaxyCanvasTarget.getContext('2d');
        ctx.clearRect(0, 0, this.width, this.height);
        this.drawBackdrop(ctx);
        for (const star of this.backgroundStars) {
            const alpha = star.alpha * (.58 + .42 * Math.sin(this.elapsed * .75 + star.phase));
            ctx.globalAlpha = alpha;
            ctx.fillStyle = '#c9d8ef';
            ctx.fillRect(star.x * this.width, star.y * this.height, star.size, star.size);
        }
        ctx.globalAlpha = 1;

        if (this.overviewGalaxies?.length) {
            this.drawOverviewGalaxies(ctx);
        } else {
            this.drawLocalGalaxyCloud(ctx);
        }
        for (const placeholder of this.decorativeSystems || []) {
            const point = this.galaxyPoint(placeholder);
            if (point.x < -34 || point.x > this.width + 34 || point.y < -34 || point.y > this.height + 34) continue;
            ctx.save();
            ctx.globalAlpha = .18;
            const halo = ctx.createRadialGradient(point.x, point.y, 0, point.x, point.y, 18);
            halo.addColorStop(0, 'rgba(155,184,213,.62)');
            halo.addColorStop(1, 'rgba(155,184,213,0)');
            ctx.fillStyle = halo;
            ctx.fillRect(point.x - 18, point.y - 18, 36, 36);
            ctx.beginPath();
            ctx.arc(point.x, point.y, 4, 0, Math.PI * 2);
            ctx.fillStyle = '#9fb5cc';
            ctx.shadowColor = '#9fb5cc';
            ctx.shadowBlur = 7;
            ctx.fill();
            ctx.shadowBlur = 0;
            ctx.beginPath();
            ctx.arc(point.x, point.y, 7, 0, Math.PI * 2);
            ctx.strokeStyle = 'rgba(190,211,230,.78)';
            ctx.lineWidth = 1.2;
            ctx.stroke();
            ctx.restore();
        }
        for (const system of this.systems) {
            const point = this.galaxyPoint(system);
            if (point.x < -32 || point.x > this.width + 32 || point.y < -32 || point.y > this.height + 32) continue;
            if (this.overviewGalaxies?.length && this.zoom <= this.baseZoom * 1.25
                && system !== this.focusedSystem && system !== this.hoveredSystem) {
                if (!system.known && this.hiddenMarkers.has('unknown')) continue;
                if (system.known) {
                    this.drawSystemDisk(ctx, system, point, 4.8, false);
                    continue;
                }
                ctx.fillStyle = mapMarkers.unknown.color;
                ctx.beginPath();
                ctx.arc(point.x, point.y, 1.8, 0, Math.PI * 2);
                ctx.fill();
                continue;
            }
            const hasOwnedPlanet = system.ownsColony || system.planets.some((planet) => planet.ownedByCurrentPlayer);
            const isHovered = system === this.hoveredSystem;
            const radius = (isHovered ? 4.2 : (hasOwnedPlanet ? 3.8 : (system.known ? 3.4 : 3.1))) + system.starRadius * .42;
            {
                const haloRadius = isHovered ? 38 : (hasOwnedPlanet ? 31 : (system.known ? 25 : 21));
                const halo = ctx.createRadialGradient(point.x, point.y, 0, point.x, point.y, haloRadius);
                const haloColor = '120,157,196';
                const haloAlpha = isHovered ? '.48' : (hasOwnedPlanet ? '.42' : (system.known ? '.32' : '.25'));
                halo.addColorStop(0, 'rgba(' + haloColor + ',' + haloAlpha + ')');
                halo.addColorStop(1, 'rgba(' + haloColor + ',0)');
                ctx.fillStyle = halo;
                ctx.fillRect(point.x - haloRadius, point.y - haloRadius, haloRadius * 2, haloRadius * 2);
            }
            const diskRadius = radius + (isHovered ? 8 : 5);
            if (system.known) this.drawSystemDisk(ctx, system, point, diskRadius, isHovered);
            if (isHovered || system === this.focusedSystem) {
                const label = this.systemHoverCoordinates(system);
                ctx.font = isHovered || this.systems.length <= 48 ? '600 13px "JetBrains Mono", monospace' : '12px "JetBrains Mono", monospace';
                ctx.textAlign = 'center';
                ctx.lineWidth = 3.5;
                ctx.lineJoin = 'round';
                ctx.strokeStyle = 'rgba(3,8,15,.96)';
                ctx.strokeText(label, point.x, point.y + 22);
                ctx.fillStyle = isHovered || hasOwnedPlanet ? '#e4fff4' : '#d5e8fa';
                ctx.fillText(label, point.x, point.y + 22);
            }
            if (!system.known && !this.hiddenMarkers.has('unknown')) {
                this.drawMarkers(ctx, [mapMarkers.unknown], point.x, point.y, true);
            }
            system.sx = point.x;
            system.sy = point.y;
        }

        this.drawGalacticGates(ctx);
        this.drawFlights(ctx);
        const relaySystem = this.systemById.get(Number(this.relayTraffic?.systemId));
        if (relaySystem?.known && this.activeRelayContacts(relaySystem).length > 0) {
            const point = this.galaxyPoint(relaySystem);
            ctx.save();
            ctx.strokeStyle = '#f5cd82';
            ctx.setLineDash([3, 4]);
            ctx.beginPath();
            ctx.arc(point.x, point.y, 13, 0, Math.PI * 2);
            ctx.stroke();
            ctx.restore();
        }
        if (this.hoveredSystem) this.drawSelection(ctx, this.hoveredSystem, '#00d4ff');
        if (this.selectedSystem) this.drawSelection(ctx, this.selectedSystem, '#77d5e9');
    }

    drawLocalGalaxyCloud(ctx) {
        const center = this.galaxyPoint({ wx: 0, wy: 0 });
        const major = (Math.max(this.galaxyExtentX, this.galaxyExtentY) + 100) * this.zoom;
        const minor = major;
        const ellipseGradient = ctx.createRadialGradient(center.x, center.y, major * .04, center.x, center.y, major);
        ellipseGradient.addColorStop(0, 'rgba(255,220,168,.35)');
        ellipseGradient.addColorStop(.2, 'rgba(113,128,199,.27)');
        ellipseGradient.addColorStop(.52, 'rgba(57,111,182,.145)');
        ellipseGradient.addColorStop(1, 'rgba(27,46,95,0)');
        ctx.save();
        ctx.translate(center.x, center.y);
        ctx.scale(1, minor / major);
        ctx.fillStyle = ellipseGradient;
        ctx.beginPath();
        ctx.arc(0, 0, major, 0, Math.PI * 2);
        ctx.fill();
        ctx.restore();
        this.drawGalaxyCore(ctx, center, major);

        // Repères orbitaux légers autour du noyau de la galaxie.
        ctx.save();
        ctx.translate(center.x, center.y);
        ctx.scale(1, minor / major);
        ctx.setLineDash([7, 15]);
        for (const ratio of [.28, .48, .68, .88]) {
            ctx.beginPath();
            ctx.arc(0, 0, major * ratio, 0, Math.PI * 2);
            ctx.strokeStyle = 'rgba(113,184,236,' + (ratio > .7 ? '.105' : '.065') + ')';
            ctx.lineWidth = Math.max(.7, 1 / this.zoom);
            ctx.stroke();
        }
        ctx.setLineDash([]);
        ctx.restore();
        if (this.layout === 'spiral') this.drawSpiralArms(ctx);

        for (const nebula of this.nebulae) {
            const point = this.galaxyPoint(nebula);
            const radius = nebula.radius * this.zoom;
            if (point.x + radius < 0 || point.x - radius > this.width || point.y + radius < 0 || point.y - radius > this.height) continue;
            const pulse = .84 + .16 * Math.sin(this.elapsed * .22 + nebula.phase);
            const glow = ctx.createRadialGradient(point.x, point.y, radius * .04, point.x, point.y, radius);
            glow.addColorStop(0, 'rgba(' + nebula.hue.join(',') + ',' + (nebula.alpha * pulse) + ')');
            glow.addColorStop(1, 'rgba(' + nebula.hue.join(',') + ',0)');
            ctx.fillStyle = glow;
            ctx.fillRect(point.x - radius, point.y - radius, radius * 2, radius * 2);
        }

        for (const dust of this.dust) {
            const point = this.galaxyPoint(dust);
            const size = Math.max(.35, dust.size * this.zoom);
            if (point.x < -2 || point.x > this.width + 2 || point.y < -2 || point.y > this.height + 2) continue;
            ctx.globalAlpha = dust.alpha * (.76 + .24 * Math.sin(this.elapsed * .7 + dust.phase));
            ctx.fillStyle = 'rgb(' + dust.color.join(',') + ')';
            ctx.fillRect(point.x, point.y, size, size);
        }
        ctx.globalAlpha = 1;
    }

    makeOverviewTexture() {
        // Un seul fond en mémoire pour toutes les galaxies. Les systèmes et les noms restent nets au zoom.
        const canvas = document.createElement('canvas');
        const size = 768;
        canvas.width = canvas.height = size;
        const ctx = canvas.getContext('2d');
        const radius = size / 2;
        const glow = ctx.createRadialGradient(radius, radius, 0, radius, radius, radius);
        glow.addColorStop(0, '#fff3ce');
        glow.addColorStop(.045, 'rgba(255,215,156,.85)');
        glow.addColorStop(.16, 'rgba(157,157,225,.48)');
        glow.addColorStop(.62, 'rgba(58,110,183,.22)');
        glow.addColorStop(1, 'rgba(26,52,103,0)');
        ctx.fillStyle = glow;
        ctx.fillRect(0, 0, size, size);
        const scale = radius / (this.galaxyExtentX + 100);
        for (const star of this.dust) {
            ctx.fillStyle = 'rgba(' + star.color.join(',') + ',' + (star.alpha + .12) + ')';
            const r = Math.max(.8, star.size * .72);
            ctx.fillRect(radius + star.x * scale, radius + star.y * scale, r, r);
        }
        return canvas;
    }

    drawOverviewGalaxies(ctx) {
        ctx.save();
        ctx.font = '600 13px "Chakra Petch", sans-serif';
        ctx.textAlign = 'center';
        ctx.textBaseline = 'bottom';
        for (const galaxy of this.overviewGalaxies) {
            const center = this.galaxyPoint({ wx: galaxy.x, wy: 0 });
            const radius = this.galaxyExtentX * this.zoom;
            ctx.drawImage(this.overviewTexture, center.x - radius, center.y - radius, radius * 2, radius * 2);
            const labelY = center.y - galaxy.radius * this.zoom - 3;
            const labelWidth = (2 * galaxy.radius + .45 * this.galaxyExtentX) * this.zoom;
            ctx.lineWidth = 3;
            ctx.strokeStyle = '#071321';
            ctx.strokeText(galaxy.name, center.x, labelY, labelWidth);
            ctx.fillStyle = '#c9e8ff';
            ctx.fillText(galaxy.name, center.x, labelY, labelWidth);
        }
        ctx.restore();
    }

    toggleMapFilters() {
        const collapsed = this.mapSettingsTarget.classList.toggle('is-collapsed');
        this.filterToggleTarget.setAttribute('aria-expanded', String(!collapsed));
        this.mapSettingsTarget.querySelector('.gv2-legend').open = !collapsed;
        this.hoveredSystem = null;
        this.tooltipTarget.hidden = true;
        this.coordinatesTarget.textContent = this.scopeCoordinates;
        this.drawFrame(0);
    }

    changeMapMode(event) {
        const mode = event.currentTarget.dataset.mapMode;
        if (!['exploration', 'npc', 'players'].includes(mode)) return;
        this.mapMode = mode;
        this.updateLegend();
        this.drawFrame(0);
    }

    updateLegend() {
        const labels = { exploration: 'Exploration', npc: 'PNJ', players: 'Joueurs' };
        this.mapModeTargets.forEach((button) => button.setAttribute('aria-pressed', String(button.dataset.mapMode === this.mapMode)));
        this.mapModeLabelTargets.forEach((label) => { label.textContent = labels[this.mapMode]; });
        const players = ['own', 'guild', 'allied-guild', 'commander', 'non-aggression', 'defense', 'enemy', 'neutral'];
        const types = this.mapMode === 'npc' ? ['unknown', 'npc-low', 'npc-medium', 'npc-high', 'own']
            : this.mapMode === 'players' ? ['unknown', ...players]
                : ['unknown', 'npc', ...players];
        this.legendTarget.replaceChildren(...types.map((type) => {
            const marker = type.startsWith('npc-') ? npcLevels[['npc-low', 'npc-medium', 'npc-high'].indexOf(type)] : mapMarkers[type];
            const item = document.createElement('li');
            const label = document.createElement('label');
            const checkbox = document.createElement('input');
            checkbox.type = 'checkbox';
            checkbox.checked = !this.hiddenMarkers.has(type);
            checkbox.dataset.markerType = type;
            checkbox.dataset.action = 'change->galaxy-v2#toggleMarker';
            const symbol = document.createElement('span');
            symbol.textContent = marker.symbol;
            symbol.style.color = this.markerColors[type] || marker.color;
            symbol.setAttribute('aria-hidden', 'true');
            label.append(checkbox, symbol, document.createTextNode(marker.label));
            item.append(label);
            return item;
        }));
    }

    toggleMarker(event) {
        const checkbox = event.currentTarget;
        if (checkbox.checked) this.hiddenMarkers.delete(checkbox.dataset.markerType);
        else this.hiddenMarkers.add(checkbox.dataset.markerType);
        this.drawFrame(0);
    }

    sectorColors(system) {
        const colors = Array(9).fill(null);
        if (!system.known) return colors;
        for (const planet of system.sectors || system.planets) {
            const position = planet.position;
            if (!Number.isInteger(position) || position < 1 || position > 9) continue;
            const type = planet.relation;
            if (type === 'uninhabited') continue;
            if (type === 'npc' && this.mapMode === 'npc') {
                const level = planet.conquestLevel <= 3 ? 0 : planet.conquestLevel <= 6 ? 1 : 2;
                if (!this.hiddenMarkers.has(['npc-low', 'npc-medium', 'npc-high'][level])) {
                    colors[position - 1] = npcLevels[level].color;
                }
            } else if (!this.hiddenMarkers.has(type) && (type === 'npc' ? this.mapMode !== 'players' : this.mapMode !== 'npc' || type === 'own')) {
                colors[position - 1] = this.markerColors[type];
            }
        }
        return colors;
    }

    drawSystemDisk(ctx, system, point, radius, isHovered) {
        ctx.save();
        const angle = 2 * Math.PI / 9;
        const top = -Math.PI / 2;
        const colors = this.sectorColors(system);
        colors.forEach((color, i) => {
            if (!color) return;
            ctx.beginPath();
            ctx.moveTo(point.x, point.y);
            ctx.arc(point.x, point.y, radius, top + i * angle, top + (i + 1) * angle);
            ctx.closePath();
            ctx.fillStyle = color;
            ctx.fill();
            // Le liseré détache la portion du halo lumineux, y compris au centre de la spirale.
            ctx.lineWidth = radius < 5 ? .5 : 1;
            ctx.strokeStyle = '#101b2b';
            ctx.stroke();
        });
        ctx.beginPath();
        for (let i = 0; i < 9; i++) {
            ctx.moveTo(point.x, point.y);
            ctx.lineTo(point.x + radius * Math.cos(top + i * angle), point.y + radius * Math.sin(top + i * angle));
        }
        ctx.lineWidth = radius < 5 ? .4 : .8;
        ctx.strokeStyle = 'rgba(125,156,185,.48)';
        ctx.stroke();
        if (system.hall || system.hasHall) {
            ctx.beginPath();
            ctx.arc(point.x, point.y, radius * .28, 0, 2 * Math.PI);
            ctx.fillStyle = '#00e676';
            ctx.fill();
            ctx.strokeStyle = '#10231b';
            ctx.stroke();
        }
        ctx.beginPath();
        ctx.arc(point.x, point.y, radius, 0, Math.PI * 2);
        ctx.strokeStyle = isHovered ? 'rgba(255,255,255,.9)' : 'rgba(157,202,239,.58)';
        ctx.lineWidth = isHovered ? 1.8 : 1.2;
        ctx.stroke();
        ctx.beginPath();
        const hasOwnedPlanet = system.ownsColony || system.planets.some((planet) => planet.ownedByCurrentPlayer);
        ctx.arc(point.x, point.y, radius + (radius < 5 ? 1.5 : hasOwnedPlanet ? 6 : 3), 0, Math.PI * 2);
        ctx.strokeStyle = hasOwnedPlanet ? '#00e676' : (isHovered ? 'rgba(202,232,255,.9)' : 'rgba(157,202,239,.5)');
        ctx.lineWidth = hasOwnedPlanet && radius >= 5 ? 3 : 1;
        ctx.stroke();
        ctx.restore();
    }

    drawMarkers(ctx, markers, x, y, centered = false) {
        ctx.save();
        if (centered) {
            ctx.beginPath();
            ctx.arc(x, y, 11, 0, Math.PI * 2);
            ctx.fillStyle = '#000000';
            ctx.fill();
            ctx.strokeStyle = '#ffda66';
            ctx.lineWidth = 1.2;
            ctx.stroke();
            ctx.textBaseline = 'middle';
        }
        ctx.font = centered ? '700 18px "Chakra Petch", sans-serif' : '600 14px "Chakra Petch", sans-serif';
        ctx.textAlign = 'center';
        const widths = markers.map((marker) => Math.max(18, ctx.measureText(marker.symbol).width + 8));
        let left = x - widths.reduce((sum, width) => sum + width, 0) / 2;
        markers.forEach((marker, index) => {
            const center = left + widths[index] / 2;
            ctx.lineWidth = 4;
            ctx.strokeStyle = '#050910';
            ctx.strokeText(marker.symbol, center, y);
            ctx.fillStyle = marker.color;
            ctx.fillText(marker.symbol, center, y);
            left += widths[index];
        });
        ctx.restore();
    }

    drawSpiralArms(ctx) {
        ctx.save();
        ctx.lineCap = 'round';
        for (let branch = 0; branch < 8; branch += 1) {
            ctx.beginPath();
            for (let step = 0; step <= 64; step += 1) {
                const position = this.galaxyArmPoint(branch, step / 64);
                const point = this.galaxyPoint(position);
                if (step === 0) ctx.moveTo(point.x, point.y);
                else ctx.lineTo(point.x, point.y);
            }

            const tint = branch % 2 === 0 ? '88,164,255' : '121,133,255';
            ctx.strokeStyle = 'rgba(' + tint + ',.055)';
            ctx.lineWidth = Math.max(3, 92 * this.zoom);
            ctx.shadowColor = 'rgba(' + tint + ',.28)';
            ctx.shadowBlur = Math.max(5, 36 * this.zoom);
            ctx.stroke();

            ctx.strokeStyle = 'rgba(190,218,255,.11)';
            ctx.lineWidth = Math.max(1, 11 * this.zoom);
            ctx.shadowBlur = 0;
            ctx.stroke();
        }
        ctx.restore();
    }

    drawGalaxyCore(ctx, center, galaxyRadius) {
        const radius = Math.max(14, galaxyRadius * .055);
        const core = ctx.createRadialGradient(center.x, center.y, 0, center.x, center.y, radius * 3.8);
        core.addColorStop(0, 'rgba(255,248,226,.82)');
        core.addColorStop(.12, 'rgba(255,218,157,.58)');
        core.addColorStop(.38, 'rgba(255,172,112,.2)');
        core.addColorStop(1, 'rgba(255,150,112,0)');
        ctx.fillStyle = core;
        ctx.fillRect(center.x - radius * 3.8, center.y - radius * 3.8, radius * 7.6, radius * 7.6);

        const nucleus = ctx.createRadialGradient(center.x - radius * .12, center.y - radius * .16, 0, center.x, center.y, radius);
        nucleus.addColorStop(0, 'rgba(255,255,244,.96)');
        nucleus.addColorStop(.28, 'rgba(255,231,184,.82)');
        nucleus.addColorStop(.7, 'rgba(255,191,132,.24)');
        nucleus.addColorStop(1, 'rgba(255,188,132,0)');
        ctx.fillStyle = nucleus;
        ctx.beginPath();
        ctx.arc(center.x, center.y, radius, 0, Math.PI * 2);
        ctx.fill();
    }

    drawSystemBackdrop(ctx, system) {
        this.drawBackdrop(ctx);
        this.drawLocalStars(ctx);
        const x = Math.min(this.width * .43, this.width - 210);
        const y = this.height * .53;
        const glowRadius = Math.max(this.width, this.height) * .62;
        const starColor = system?.starColor || '#ffe28c';
        const starRgb = starColor.match(/[a-f0-9]{2}/gi)?.map((part) => parseInt(part, 16)) || [255, 205, 130];
        const glow = ctx.createRadialGradient(x, y, 0, x, y, glowRadius);
        glow.addColorStop(0, 'rgba(' + starRgb.join(',') + ',.14)');
        glow.addColorStop(.24, 'rgba(110,147,220,.055)');
        glow.addColorStop(.66, 'rgba(77,104,170,.018)');
        glow.addColorStop(1, 'rgba(0,0,0,0)');
        ctx.fillStyle = glow;
        ctx.fillRect(x - glowRadius, y - glowRadius, glowRadius * 2, glowRadius * 2);

        for (let band = 0; band < 3; band += 1) {
            ctx.beginPath();
            ctx.ellipse(x, y, 160 + band * 116, 52 + band * 42, -.08, 0, Math.PI * 2);
            ctx.strokeStyle = 'rgba(156,191,232,' + (.035 - band * .008) + ')';
            ctx.lineWidth = 1;
            ctx.stroke();
        }
        if (system) this.drawLocalDust(ctx, system);
    }

    drawPlanetBackdrop(ctx, planet) {
        this.drawBackdrop(ctx);
        this.drawLocalStars(ctx);
        const x = this.width * .59, y = this.height * .53;
        const radius = Math.max(this.width, this.height) * .56;
        const hue = planet?.visual?.palette?.glow || '#7eb9e7';
        const color = hue.match(/[a-f0-9]{2}/gi)?.map((part) => parseInt(part, 16)) || [126, 185, 231];
        const haze = ctx.createRadialGradient(x, y, 0, x, y, radius);
        haze.addColorStop(0, 'rgba(' + color.join(',') + ',.13)');
        haze.addColorStop(.42, 'rgba(' + color.join(',') + ',.045)');
        haze.addColorStop(1, 'rgba(' + color.join(',') + ',0)');
        ctx.fillStyle = haze;
        ctx.fillRect(x - radius, y - radius, radius * 2, radius * 2);

        for (let i = 0; i < 5; i += 1) {
            const starX = ((i * 173 + 61) % 997) / 997 * this.width;
            const starY = ((i * 317 + 89) % 991) / 991 * this.height;
            ctx.fillStyle = 'rgba(218,235,255,' + (.24 + (i % 3) * .12) + ')';
            ctx.fillRect(starX, starY, 1.2, 1.2);
        }
    }

    drawLocalDust(ctx, system) {
        const seed = this.seededRandom(Number(system.id) * 3719 + 211);
        ctx.save();
        for (let i = 0; i < 180; i += 1) {
            const angle = seed() * Math.PI * 2;
            const distance = 80 + seed() * Math.max(this.width, this.height) * .43;
            const x = this.width * .43 + Math.cos(angle) * distance;
            const y = this.height * .53 + Math.sin(angle) * distance * .28;
            ctx.globalAlpha = .08 + seed() * .22;
            ctx.fillStyle = seed() < .45 ? '#9fcdf2' : '#f1c896';
            ctx.fillRect(x, y, .6 + seed() * 1.2, .6 + seed() * 1.2);
        }
        ctx.restore();
        ctx.globalAlpha = 1;
    }

    drawBackdrop(ctx) {
        const x = this.width * .48, y = this.height * .47;
        const radius = Math.max(this.width, this.height) * .86;
        const gradient = ctx.createRadialGradient(x, y, 0, x, y, radius);
        gradient.addColorStop(0, '#10253a');
        gradient.addColorStop(.34, '#0a1727');
        gradient.addColorStop(.72, '#07111e');
        gradient.addColorStop(1, '#050910');
        ctx.fillStyle = gradient;
        ctx.fillRect(0, 0, this.width, this.height);
    }

    drawSelection(ctx, system, color) {
        const point = this.galaxyPoint(system);
        const r = 16 + 3 * Math.sin(this.elapsed * 1.5);
        ctx.save();
        ctx.strokeStyle = color + 'a0';
        ctx.lineWidth = 1;
        ctx.setLineDash([3, 4]);
        ctx.beginPath();
        ctx.arc(point.x, point.y, r, 0, Math.PI * 2);
        ctx.stroke();
        ctx.setLineDash([]);
        for (const [dx, dy] of [[-1, -1], [1, -1], [1, 1], [-1, 1]]) {
            const x = point.x + dx * 22, y = point.y + dy * 22, leg = 6;
            ctx.beginPath();
            ctx.moveTo(x, y - dy * leg);
            ctx.lineTo(x, y);
            ctx.lineTo(x - dx * leg, y);
            ctx.stroke();
        }
        ctx.restore();
    }

    galaxyEdgePoint(reference, seed, incoming) {
        const extentX = this.galaxyExtentX || 2100;
        const extentY = this.galaxyExtentY || 780;
        const referenceAngle = reference ? Math.atan2(reference.wy / extentY, reference.wx / extentX) : (Number(seed) % 16) * Math.PI / 8;
        const angle = referenceAngle + (incoming ? Math.PI : 0);
        return { wx: Math.cos(angle) * extentX * 1.06, wy: Math.sin(angle) * extentY * 1.06 };
    }

    flightProgress(flight, now) {
        const arrival = Date.parse(flight.arrivalAt || '');
        const checkpoint = Number(flight.progressAt) * 1000;
        if (flight.progressAt != null && flight.progressBase != null && arrival > checkpoint) {
            const base = Number(flight.progressBase);
            return clamp(base + (1 - base) * Math.max(0, now - checkpoint) / (arrival - checkpoint), base, 1);
        }
        const departure = Date.parse(flight.watchStart || flight.departureAt || '');
        return clamp((now - departure) / (arrival - departure), 0, 1);
    }

    gatePosition(galaxyId) {
        if (galaxyId === this.gameMap.localGalaxyId) return { wx: 0, wy: 0 };
        const group = this.overviewGalaxies?.find(galaxy => galaxy.id === galaxyId);
        return group ? { wx: group.x, wy: 0 } : null;
    }

    drawGalacticGates(ctx) {
        ctx.save();
        ctx.font = '600 12px monospace';
        ctx.textAlign = 'center';
        for (const [id, label] of Object.entries(this.gameMap.gateLabels || {})) {
            const position = this.gatePosition(Number(id));
            if (!position) continue;
            const point = this.galaxyPoint(position);
            ctx.strokeStyle = '#86dfed';
            ctx.lineWidth = 1.5;
            ctx.beginPath();
            ctx.arc(point.x, point.y, 13, 0, Math.PI * 2);
            ctx.stroke();
            ctx.lineWidth = 3;
            ctx.strokeStyle = '#071321';
            ctx.strokeText(label, point.x, point.y + 27);
            ctx.fillStyle = '#a4f0ff';
            ctx.fillText(label, point.x, point.y + 27);
        }
        ctx.restore();
    }

    flightWaypoint(id) {
        return id < 0 ? this.gatePosition(-id) : this.systemById.get(id);
    }

    drawIntergalacticFlight(ctx, flight, now) {
        const color = missionColors[flight.mission] || '#00d4ff';
        const destination = flight.destinationSystem;
        if (flight.watchApproach || !['traveling', 'returning'].includes(flight.status)) {
            if (!destination) return;
            const point = this.galaxyPoint(destination);
            ctx.save();
            ctx.strokeStyle = color;
            ctx.lineWidth = 2;
            ctx.beginPath();
            ctx.arc(point.x, point.y, 13, 0, Math.PI * 2);
            ctx.stroke();
            ctx.restore();
            return;
        }

        // Les étapes acceptées restent visibles au panorama pendant le vol personnel.
        if (this.overviewGalaxies?.length && flight.ownedByCurrentPlayer && flight.transitRanges?.some(range => range.centralGates)) {
            ctx.save();
            ctx.strokeStyle = color + '80';
            ctx.setLineDash([2, 5]);
            ctx.beginPath();
            const itinerary = [
                ...flight.mapLegs,
                ...flight.transitRanges.map(range => ({ ...range, fromSystemId: -range.fromGalaxyId, toSystemId: -range.toGalaxyId })),
            ];
            for (const leg of itinerary) {
                const origin = this.flightWaypoint(leg.fromSystemId), target = this.flightWaypoint(leg.toSystemId);
                if (!origin || !target || leg.fromSystemId === leg.toSystemId) continue;
                const from = this.galaxyPoint(origin), to = this.galaxyPoint(target);
                const dx = to.x - from.x, dy = to.y - from.y;
                ctx.moveTo(from.x + dx * leg.fromFraction, from.y + dy * leg.fromFraction);
                ctx.lineTo(from.x + dx * leg.toFraction, from.y + dy * leg.toFraction);
            }
            ctx.stroke();
            ctx.restore();
        }
        const progress = this.flightProgress(flight, now);
        const active = flight.mapLegs?.find(leg => progress >= leg.start && progress < leg.end);
        if (!active) {
            const crossing = flight.transitRanges?.find(range => progress >= range.start && progress < range.end);
            if (crossing?.fromGalaxyId) this.drawGalaxyCrossing(ctx, crossing, color, progress);
            return;
        }
        const origin = this.flightWaypoint(active.fromSystemId);
        const target = this.flightWaypoint(active.toSystemId);
        if (!origin || !target) return;
        const from = this.galaxyPoint(origin), to = this.galaxyPoint(target);
        if (origin === target) {
            this.drawFlightArrow(ctx, from.x + 14, from.y - 10, 1, 0, color);
            return;
        }

        const dx = to.x - from.x, dy = to.y - from.y;
        const part = (progress - active.start) / (active.end - active.start);
        const fraction = active.fromFraction + part * (active.toFraction - active.fromFraction);
        ctx.save();
        ctx.strokeStyle = color + '99';
        ctx.setLineDash([4, 7]);
        ctx.beginPath();
        ctx.moveTo(from.x + dx * active.fromFraction, from.y + dy * active.fromFraction);
        ctx.lineTo(from.x + dx * active.toFraction, from.y + dy * active.toFraction);
        ctx.stroke();
        ctx.restore();
        this.drawFlightArrow(ctx, from.x + dx * fraction, from.y + dy * fraction, dx, dy, color);
    }

    drawGalaxyCrossing(ctx, crossing, color, progress) {
        const from = this.overviewGalaxies.find(group => group.id === crossing.fromGalaxyId);
        const to = this.overviewGalaxies.find(group => group.id === crossing.toGalaxyId);
        if (!from || !to || from === to) return;
        const direction = Math.sign(to.x - from.x);
        const start = this.galaxyPoint({ wx: crossing.centralGates ? from.x : from.x + direction * from.radius * .85, wy: 0 });
        const end = this.galaxyPoint({ wx: crossing.centralGates ? to.x : to.x - direction * to.radius * .85, wy: 0 });
        // Le lien indique les galaxies reliées. Aucune position physique dans le corridor.
        ctx.save();
        ctx.beginPath();
        ctx.strokeStyle = color;
        ctx.setLineDash([4, 5]);
        const dx = end.x - start.x;
        ctx.moveTo(start.x + dx * (crossing.fromFraction ?? 0), start.y);
        ctx.lineTo(start.x + dx * (crossing.toFraction ?? 1), end.y);
        ctx.stroke();
        ctx.restore();
        const part = (progress - crossing.start) / (crossing.end - crossing.start);
        const fraction = crossing.centralGates ? crossing.fromFraction + part * (crossing.toFraction - crossing.fromFraction) : 1;
        this.drawFlightArrow(ctx, start.x + (end.x - start.x) * fraction, end.y, direction, 0, color);
    }

    drawFlights(ctx) {
        const now = Date.now() + this.serverClockOffset;
        for (const flight of [...this.flights, ...this.campaignFlights, ...this.marketFlights]) {
            if (flight.guildFlight && !this.showGuildFlights) continue;
            if (flight.intergalactic) {
                this.drawIntergalacticFlight(ctx, flight, now);
                continue;
            }
            let origin = flight.originSystem;
            let destination = flight.destinationSystem;
            const originInGalaxy = this.overviewGalaxies?.length ? Boolean(origin) : flight.originGalaxy === this.gameMap.galaxy;
            const destinationInGalaxy = this.overviewGalaxies?.length ? Boolean(destination) : flight.destinationGalaxy === this.gameMap.galaxy;
            if (destination && (flight.watchBattle || flight.watchApproach && (!flight.originSystemId || origin === destination))) {
                const end = this.galaxyPoint(destination);
                const start = { x: end.x - 26, y: end.y - 20 };
                ctx.save();
                ctx.strokeStyle = missionColors.attack;
                ctx.lineWidth = 2;
                ctx.beginPath();
                if (flight.watchBattle) {
                    ctx.arc(end.x, end.y, 13, 0, Math.PI * 2);
                } else {
                    const part = this.flightProgress(flight, now);
                    this.drawFlightArrow(ctx, start.x + 26 * part, start.y + 20 * part, 26, 20, missionColors.attack);
                    ctx.beginPath();
                    ctx.moveTo(start.x, start.y);
                    ctx.lineTo(end.x, end.y);
                }
                ctx.stroke();
                ctx.restore();
                continue;
            }
            if (!this.overviewGalaxies?.length && !origin && !originInGalaxy && destination) origin = this.galaxyEdgePoint(destination, flight.id, true);
            if (!this.overviewGalaxies?.length && !destination && !destinationInGalaxy && origin) destination = this.galaxyEdgePoint(origin, flight.id, false);
            if (origin && !destination && flight.mission === 'pirate_campaign') {
                // Sonde avant rapport ou trajet interne : repère à l'ancre connue,
                // sans inventer une direction, un point de sortie ou une destination.
                const point = this.galaxyPoint(origin);
                ctx.save();
                ctx.strokeStyle = '#e6bbff';
                ctx.lineWidth = 2;
                ctx.setLineDash([3, 3]);
                ctx.beginPath();
                ctx.arc(point.x, point.y, 15, 0, Math.PI * 2);
                ctx.stroke();
                ctx.restore();
                continue;
            }
            if (!origin || !destination || (!originInGalaxy && !destinationInGalaxy)) continue;
            if (['attacking', 'defending', 'orbiting', 'orbit_pending', 'station_waiting'].includes(flight.status)) {
                const point = this.galaxyPoint(destination);
                const color = flight.watchApproach ? missionColors.attack : flight.mission === 'pirate_campaign' ? '#e6bbff' : (missionColors[flight.mission] || '#00d4ff');
                ctx.save();
                ctx.strokeStyle = color;
                ctx.globalAlpha = .38 + .24 * Math.sin(this.elapsed * 2.4 + Number(flight.id));
                ctx.lineWidth = 1.2;
                ctx.beginPath();
                ctx.arc(point.x, point.y, 7 + 3 * Math.sin(this.elapsed * 2.4), 0, Math.PI * 2);
                ctx.stroke();
                ctx.restore();
                continue;
            }
            if (!['traveling', 'returning'].includes(flight.status)) continue;
            const departure = Date.parse(flight.watchStart || flight.departureAt || '');
            const arrival = Date.parse(flight.arrivalAt || '');
            if (!Number.isFinite(departure) || !Number.isFinite(arrival) || arrival <= departure) continue;
            let progress = this.flightProgress(flight, now);
            // Un vol local se superpose au disque du système sur la carte d’ensemble.
            if (flight.mission === 'guild_hall_convoy' && origin === destination && !flight.recallRoute) {
                const point = this.galaxyPoint(origin);
                this.drawFlightArrow(ctx, point.x + 14, point.y - 10, flight.status === 'returning' ? -1 : 1, 0, missionColors[flight.mission]);
                continue;
            }
            let from = origin, to = destination;
            const marketReturn = flight.mission === 'market' && flight.status === 'returning';
            if (marketReturn) {
                // Reprendre la même courbe en sens inverse, depuis le point atteint en cas de rappel.
                progress = (1 - progress) * flight.returnFraction;
            } else if (flight.status === 'returning' && !flight.recallRoute && !flight.forwardRoute) {
                from = destination;
                to = origin;
            }
            let a = this.galaxyPoint(from), b = this.galaxyPoint(to);
            if (flight.recallRoute) {
                if (flight.recallRoute.hidden) continue;
                const returnSystem = this.systemById.get(Number(flight.recallRoute.returnSystemId));
                if (!returnSystem) continue;
                const p = clamp(Number(flight.recallRoute.startProgress), 0, 1), inv = 1 - p;
                const odx = b.x - a.x, ody = b.y - a.y, olen = Math.max(1, Math.hypot(odx, ody));
                const obend = Math.min(85, Math.max(14, olen * .16));
                const ocx = (a.x + b.x) / 2 - ody / olen * obend, ocy = (a.y + b.y) / 2 + odx / olen * obend;
                a = { x: inv * inv * a.x + 2 * inv * p * ocx + p * p * b.x, y: inv * inv * a.y + 2 * inv * p * ocy + p * p * b.y };
                b = this.galaxyPoint(returnSystem);
            }
            const bend = Math.min(85, Math.max(14, Math.hypot(b.x - a.x, b.y - a.y) * .16));
            const dx = b.x - a.x, dy = b.y - a.y, length = Math.max(1, Math.hypot(dx, dy));
            const cx = (a.x + b.x) / 2 - dy / length * bend;
            const cy = (a.y + b.y) / 2 + dx / length * bend;
            const pointOnRoute = (routeProgress) => {
                const inverse = 1 - routeProgress;
                return {
                    x: inverse * inverse * a.x + 2 * inverse * routeProgress * cx + routeProgress * routeProgress * b.x,
                    y: inverse * inverse * a.y + 2 * inverse * routeProgress * cy + routeProgress * routeProgress * b.y,
                };
            };
            const { x, y } = pointOnRoute(progress);
            flight.trail.push(progress);
            if (flight.trail.length > 12) flight.trail.shift();
            const color = flight.watchApproach ? missionColors.attack : flight.mission === 'pirate_campaign' ? '#e6bbff' : (missionColors[flight.mission] || '#00d4ff');
            ctx.save();
            ctx.beginPath();
            ctx.moveTo(a.x, a.y);
            ctx.quadraticCurveTo(cx, cy, b.x, b.y);
            ctx.strokeStyle = color + (flight.watchApproach ? 'a8' : '27');
            ctx.setLineDash([4, 7]);
            ctx.stroke();
            ctx.setLineDash([]);
            for (let i = 1; i < flight.trail.length; i++) {
                const previous = pointOnRoute(flight.trail[i - 1]);
                const current = pointOnRoute(flight.trail[i]);
                ctx.globalAlpha = i / flight.trail.length * .82;
                ctx.strokeStyle = color;
                ctx.lineWidth = .6 + i / flight.trail.length * 1.3;
                ctx.beginPath();
                ctx.moveTo(previous.x, previous.y);
                ctx.lineTo(current.x, current.y);
                ctx.stroke();
            }
            ctx.globalAlpha = 1;
            const tangentX = (1 - progress) * (cx - a.x) + progress * (b.x - cx);
            const tangentY = (1 - progress) * (cy - a.y) + progress * (b.y - cy);
            this.drawFlightArrow(ctx, x, y, marketReturn ? -tangentX : tangentX, marketReturn ? -tangentY : tangentY, color);
            ctx.restore();
        }
    }

    drawFlightArrow(ctx, x, y, dx, dy, color) {
        ctx.save();
        ctx.translate(x, y);
        ctx.rotate(Math.atan2(dy, dx));
        ctx.shadowColor = color;
        ctx.shadowBlur = 10;
        ctx.fillStyle = color;
        ctx.beginPath();
        ctx.moveTo(8, 0);
        ctx.lineTo(-5, -3.2);
        ctx.lineTo(-2, 0);
        ctx.lineTo(-5, 3.2);
        ctx.closePath();
        ctx.fill();
        ctx.restore();
    }

    drawMinimap() {
        if (!this.systems.length || !this.minimapContext || this.minimapWrapTarget.hidden) return;
        const rect = this.minimapCanvasTarget.getBoundingClientRect();
        if (rect.width <= 16 || rect.height <= 16) return;
        // Un changement de largeur pendant la vue planète peut avoir laissé le canvas masqué à 1 px.
        const pixelWidth = Math.round(rect.width * this.dpr);
        const pixelHeight = Math.round(rect.height * this.dpr);
        if (this.minimapCanvasTarget.width !== pixelWidth || this.minimapCanvasTarget.height !== pixelHeight) {
            this.minimapCanvasTarget.width = pixelWidth;
            this.minimapCanvasTarget.height = pixelHeight;
            this.minimapContext.setTransform(this.dpr, 0, 0, this.dpr, 0, 0);
        }
        const width = rect.width, height = rect.height, ctx = this.minimapContext;
        ctx.clearRect(0, 0, width, height);
        ctx.fillStyle = 'rgba(3,8,16,.98)';
        ctx.fillRect(0, 0, width, height);
        const bounds = this.systemBounds;
        const spanX = Math.max(1, bounds.maxX - bounds.minX), spanY = Math.max(1, bounds.maxY - bounds.minY);
        const scale = Math.min((width - 16) / spanX, (height - 16) / spanY);
        const mapX = (x) => width / 2 + (x - (bounds.minX + bounds.maxX) / 2) * scale;
        const mapY = (y) => height / 2 + (y - (bounds.minY + bounds.maxY) / 2) * scale;
        if (this.overviewGalaxies?.length) {
            const radius = this.galaxyExtentX * scale;
            for (const group of this.overviewGalaxies) {
                ctx.drawImage(this.overviewTexture, mapX(group.x) - radius, mapY(0) - radius, radius * 2, radius * 2);
            }
        } else {
            this.drawLocalMinimap(ctx, width, height, spanX, spanY, scale);
        }
        for (const placeholder of this.decorativeSystems || []) {
            const x = mapX(placeholder.wx), y = mapY(placeholder.wy);
            ctx.beginPath();
            ctx.arc(x, y, 2.1, 0, Math.PI * 2);
            ctx.fillStyle = 'rgba(151,184,214,.42)';
            ctx.fill();
            ctx.beginPath();
            ctx.arc(x, y, 3.1, 0, Math.PI * 2);
            ctx.strokeStyle = 'rgba(190,211,230,.38)';
            ctx.lineWidth = .7;
            ctx.stroke();
        }
        for (const system of this.systems) {
            const x = mapX(system.wx), y = mapY(system.wy);
            const radius = system.known ? 2.8 : 2.2;
            ctx.beginPath();
            ctx.arc(x, y, radius, 0, Math.PI * 2);
            ctx.fillStyle = '#a4bdd7';
            ctx.shadowColor = ctx.fillStyle;
            ctx.shadowBlur = 5;
            ctx.fill();
            ctx.shadowBlur = 0;
        }
        const viewWidth = this.width / this.zoom, viewHeight = this.height / this.zoom;
        const viewCenterX = mapX(this.camera.x), viewCenterY = mapY(this.camera.y);
        ctx.strokeStyle = 'rgba(0,212,255,.7)';
        ctx.lineWidth = 1;
        ctx.strokeRect(viewCenterX - viewWidth * scale / 2, viewCenterY - viewHeight * scale / 2, viewWidth * scale, viewHeight * scale);
    }

    drawLocalMinimap(ctx, width, height, spanX, spanY, scale) {
        const centerX = width / 2, centerY = height / 2;
        const radiusY = Math.min(width * .46, height * .39, spanX * scale / 2, spanY * scale / 2);
        const radiusX = radiusY;
        const galaxyGradient = ctx.createRadialGradient(centerX, centerY, 1, centerX, centerY, Math.max(radiusX, radiusY));
        galaxyGradient.addColorStop(0, 'rgba(255,216,151,.46)');
        galaxyGradient.addColorStop(.16, 'rgba(166,151,224,.32)');
        galaxyGradient.addColorStop(.5, 'rgba(41,125,205,.2)');
        galaxyGradient.addColorStop(1, 'rgba(20,67,119,0)');
        ctx.beginPath();
        ctx.ellipse(centerX, centerY, radiusX, radiusY, 0, 0, Math.PI * 2);
        ctx.fillStyle = galaxyGradient;
        ctx.fill();
        ctx.strokeStyle = 'rgba(97,191,245,.52)';
        ctx.lineWidth = 1;
        ctx.stroke();
        for (let arm = 0; arm < 8; arm++) {
            ctx.beginPath();
            for (let step = 0; step <= 90; step++) {
                const progress = step / 90;
                const angle = arm * Math.PI / 4 + progress * .82;
                const x = centerX + Math.cos(angle) * progress * radiusX * .94;
                const y = centerY + Math.sin(angle) * progress * radiusY * .9;
                if (step === 0) ctx.moveTo(x, y); else ctx.lineTo(x, y);
            }
            ctx.strokeStyle = arm % 2 ? 'rgba(103,151,239,.52)' : 'rgba(108,222,232,.48)';
            ctx.lineWidth = 1.8;
            ctx.shadowColor = ctx.strokeStyle;
            ctx.shadowBlur = 4;
            ctx.stroke();
            ctx.shadowBlur = 0;
        }
        for (const star of this.minimapStars || []) {
            ctx.fillStyle = star.color;
            ctx.globalAlpha = star.alpha;
            ctx.fillRect(centerX + star.x * radiusX * .9, centerY + star.y * radiusY * .86, star.size, star.size);
        }
        ctx.globalAlpha = 1;
    }

    pointerDown(event) {
        if (event.button !== undefined && event.button !== 0) return;
        if (event.target.closest('button, input, select, textarea, a, .gv2-hud, .gv2-map-settings, .gv2-map-controls, .gv2-minimap, .gv2-flight-log, .gv2-system-panel, .gv2-planet-panel')) return;
        const point = this.canvasPoint(event);
        if (!this.pointers.size) this.suppressSystemClick = false;
        this.pointers.set(event.pointerId, point);
        if (this.pointers.size === 2) {
            const [first, second] = [...this.pointers.values()];
            this.pinch = { distance: Math.hypot(first.x - second.x, first.y - second.y) };
            this.drag = null;
            this.suppressSystemClick = true;
            event.currentTarget.setPointerCapture?.(event.pointerId);
            return;
        }
        this.drag = {
            pointerId: event.pointerId,
            startX: point.x, startY: point.y,
            cameraX: this.camera.x, cameraY: this.camera.y,
            systemX: this.systemCamera.x, systemY: this.systemCamera.y, lastX: point.x,
            moved: false,
        };
        event.currentTarget.setPointerCapture?.(event.pointerId);
    }

    pointerLeave() {
        if (this.mode !== 'galaxy') return;
        this.hoveredSystem = null;
        this.tooltipTarget.hidden = true;
        this.coordinatesTarget.textContent = this.scopeCoordinates;
        this.drawFrame(0);
    }

    pointerMove(event) {
        const point = this.canvasPoint(event);
        if (this.pointers.has(event.pointerId)) this.pointers.set(event.pointerId, point);
        if (this.pinch && this.pointers.size === 2) {
            const [first, second] = [...this.pointers.values()];
            const distance = Math.hypot(first.x - second.x, first.y - second.y);
            this.zoomAt(distance / Math.max(1, this.pinch.distance), { x: (first.x + second.x) / 2, y: (first.y + second.y) / 2 });
            this.pinch.distance = distance;
            return;
        }
        if (this.mode === 'galaxy' && !this.drag && event.target.closest('.gv2-hud, .gv2-map-settings, .gv2-map-controls, .gv2-minimap, .gv2-flight-log, .gv2-station')) {
            const hadHover = this.hoveredSystem !== null;
            this.hoveredSystem = null;
            if (hadHover) this.drawFrame(0);
            this.tooltipTarget.hidden = true;
            this.coordinatesTarget.textContent = this.scopeCoordinates;
            return;
        }
        if (this.drag && this.drag.pointerId === event.pointerId) {
            const dx = point.x - this.drag.startX, dy = point.y - this.drag.startY;
            if (Math.abs(dx) + Math.abs(dy) > 3) this.drag.moved = true;
            if (this.drag.moved && this.mode === 'galaxy') {
                this.camera.x = this.drag.cameraX - dx / this.zoom;
                this.camera.y = this.drag.cameraY - dy / this.zoom;
                this.hasUserCamera = true;
                this.startLoop();
            } else if (this.drag.moved && this.mode === 'system') {
                this.systemCamera.x = this.drag.systemX + dx;
                this.systemCamera.y = this.drag.systemY + dy;
                this.drawFrame(0);
            } else if (this.drag.moved && this.mode === 'planet' && this.selectedPlanet) {
                this.selectedPlanet.visual.rotation += (point.x - this.drag.lastX) * .012;
                this.drawFrame(0);
            }
            this.drag.lastX = point.x;
            return;
        }
        if (this.mode === 'galaxy') {
            this.updateHover(point);
            this.galaxyCanvasTarget.style.cursor = this.hoveredSystem ? 'pointer' : (this.drag?.moved ? 'grabbing' : 'grab');
        } else if (this.mode === 'system') {
            this.systemCanvasTarget.style.cursor = this.nearestPlanet(point) ? 'pointer' : 'default';
        }
    }

    pointerUp(event) {
        this.pointers.delete(event.pointerId);
        if (this.pinch || event.type === 'pointercancel') {
            this.pinch = null;
            this.drag = null;
            this.suppressSystemClick = true;
            return;
        }
        if (!this.drag || this.drag.pointerId !== event.pointerId) return;
        const moved = this.drag.moved;
        const point = this.canvasPoint(event);
        this.drag = null;
        if (moved) {
            this.suppressSystemClick = true;
            return;
        }
        if (this.mode === 'galaxy') {
            const system = this.nearestSystem(point);
            if (system) {
                this.previewSystem(system);
            } else if (this.overviewGalaxies?.length) {
                const galaxy = this.overviewGalaxies.find(group => {
                    const center = this.galaxyPoint({ wx: group.x, wy: 0 });
                    return Math.hypot(center.x - point.x, center.y - point.y) <= this.galaxyExtentX * this.zoom;
                });
                if (galaxy) {
                    this.galaxySelectTarget.value = String(galaxy.id);
                    this.changeGalaxy();
                }
            }
        } else if (this.mode === 'system') {
            const planet = this.nearestPlanet(point);
            if (planet) {
                this.selectPlanetById(planet.id);
                this.enterPlanetView();
            }
        }
    }

    canvasPoint(event) {
        const rect = event.currentTarget.getBoundingClientRect();
        return { x: event.clientX - rect.left, y: event.clientY - rect.top };
    }

    nearestSystem(point) {
        // Les emplacements sans système réel restent décoratifs et ne capturent pas la sélection.
        let nearest = null, distance = 36, placeholderDistance = Infinity;
        for (const system of this.systems) {
            const screen = this.galaxyPoint(system);
            const current = Math.hypot(screen.x - point.x, screen.y - point.y);
            if (current < distance) { nearest = system; distance = current; }
        }
        for (const placeholder of this.decorativeSystems || []) {
            const screen = this.galaxyPoint(placeholder);
            placeholderDistance = Math.min(placeholderDistance, Math.hypot(screen.x - point.x, screen.y - point.y));
        }
        return placeholderDistance < distance ? null : nearest;
    }

    nearestPlanet(point) {
        if (!this.selectedSystem) return null;
        let nearest = null, distance = Infinity;
        for (const planet of this.selectedSystem.planets) {
            const visual = planet.visual;
            if (!Number.isFinite(visual?.sx) || !Number.isFinite(visual?.sy) || !Number.isFinite(visual?.screenRadius)) continue;
            const current = Math.hypot(visual.sx - point.x, visual.sy - point.y);
            if (current < Math.max(22, visual.screenRadius + 8) && current < distance) { nearest = planet; distance = current; }
        }
        return nearest;
    }

    systemSummary(system) {
        if (!system.known) return [];
        const labels = { own: 'Vos colonies', npc: 'Planètes PNJ', guild: 'Même guilde', 'allied-guild': 'Guilde alliée', commander: 'Allié commandant', defense: 'Pacte de défense', 'non-aggression': 'Pacte de non-agression', neutral: 'Planètes neutres', enemy: 'Planètes ennemies', uninhabited: 'Planètes vierges' };
        return Object.entries(labels).flatMap(([type, label]) => {
            const planets = system.planets.filter((planet) => planet.relation === type);
            if (!planets.length) return [];
            let value = String(planets.length);
            if (type === 'npc') {
                const levels = planets.map((planet) => Number(planet.conquestLevel)).filter(Number.isFinite);
                if (levels.length) {
                    const low = Math.min(...levels), high = Math.max(...levels);
                    value += low === high ? ' · niveau ' + low : ' · niveaux ' + low + ' à ' + high;
                }
            }
            return [{ type, label, value }];
        });
    }

    systemHoverCoordinates(system) {
        const tag = system.known && system.hall?.tag;
        return (tag ? '[' + tag + '] ' : '') + system.galaxy + ':' + system.number;
    }

    renderSystemHover(system, distanceLabel) {
        const title = document.createElement('strong');
        title.className = 'gv2-tooltip-title';
        title.textContent = system.name;
        const coordinates = document.createElement('span');
        coordinates.className = 'gv2-tooltip-coordinates';
        coordinates.textContent = this.systemHoverCoordinates(system);
        const state = document.createElement('p');
        state.className = 'gv2-tooltip-state';
        state.textContent = system.remote && system.known ? 'Système exploré' : system.known
            ? 'Exploré · ' + system.planets.length + (system.planets.length === 1 ? ' planète cartographiée' : ' planètes cartographiées')
            : 'Non exploré · contenu inconnu';
        const facts = document.createElement('dl');
        facts.className = 'gv2-tooltip-facts';
        const summary = this.systemSummary(system);
        if (system.known && (system.hall || system.hasHall)) {
            summary.unshift({ label: 'Hall de guilde', value: 'Installé' });
        }
        for (const row of summary) {
            const entry = document.createElement('div');
            const label = document.createElement('dt');
            const value = document.createElement('dd');
            label.textContent = row.label;
            value.textContent = row.value;
            entry.append(label, value);
            facts.append(entry);
        }
        const hint = document.createElement('p');
        hint.className = 'gv2-tooltip-hint';
        hint.textContent = 'Cliquer pour afficher la fiche du système';
        const nodes = [title, coordinates, state];
        if (facts.childElementCount) nodes.push(facts);
        if (distanceLabel) {
            const distance = document.createElement('p');
            distance.className = 'gv2-tooltip-distance';
            distance.textContent = distanceLabel;
            nodes.push(distance);
        }
        this.tooltipTarget.replaceChildren(...nodes, hint);
    }

    updateHover(point) {
        const system = this.nearestSystem(point);
        if (this.hoveredSystem === system) return;
        this.hoveredSystem = system;
        this.drawFrame(0);
        if (!system) {
            this.tooltipTarget.hidden = true;
            this.coordinatesTarget.textContent = this.scopeCoordinates;
            return;
        }
        const origin = this.gameMap.origin;
        let distanceLabel = '';
        if (origin) {
            if (Number(origin.galaxyId) !== Number(system.galaxyId)) {
                distanceLabel = 'Système d’une autre galaxie';
            } else {
                const sameSystem = Number(origin.systemId) === Number(system.id);
                const distanceAu = new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 1 }).format(system.distanceFromOrigin);
                distanceLabel = sameSystem ? 'Système de votre colonie de départ' : 'Jusqu’à l’entrée du système depuis ' + origin.planetCoordinates + ' : ' + distanceAu + ' UA';
            }
        }
        this.renderSystemHover(system, distanceLabel);
        this.tooltipTarget.hidden = false;
        const hud = this.element.querySelector('.gv2-hud');
        const minTop = Math.max(8, hud.getBoundingClientRect().bottom - this.sceneTarget.getBoundingClientRect().top + 10);
        this.tooltipTarget.style.maxHeight = Math.max(80, this.height - minTop - 8) + 'px';
        const width = this.tooltipTarget.offsetWidth, height = this.tooltipTarget.offsetHeight;
        const left = point.x + 18 + width > this.width - 8 ? point.x - width - 18 : point.x + 18;
        const top = point.y + 18 + height > this.height - 8 ? point.y - height - 18 : point.y + 18;
        this.tooltipTarget.style.left = clamp(left, 8, Math.max(8, this.width - width - 8)) + 'px';
        this.tooltipTarget.style.top = clamp(top, minTop, Math.max(minTop, this.height - height - 8)) + 'px';
        this.coordinatesTarget.textContent = system.galaxy + ':' + system.number;
    }

    wheel(event) {
        if (event.target.closest('.gv2-map-settings, .gv2-search-results, .gv2-system-panel, .gv2-planet-panel, .gv2-flight-log')) return;
        event.preventDefault();
        const rect = this.sceneTarget.getBoundingClientRect();
        const x = event.clientX - rect.left, y = event.clientY - rect.top;
        this.zoomAt(event.deltaY < 0 ? 1.12 : .89, { x, y });
    }

    zoomAt(factor, point = { x: this.width / 2, y: this.height / 2 }) {
        if (this.mode === 'planet') {
            this.planetScale = clamp(this.planetScale * factor, .6, 2.5);
            this.drawFrame(0);
            this.startLoop();
            return;
        }
        if (this.mode === 'system') {
            const next = clamp(this.systemScale * factor, .6, 3);
            const ratio = next / this.systemScale;
            const centerX = this.solarLayoutCache?.centerX ?? this.width / 2;
            const centerY = this.solarLayoutCache?.centerY ?? this.height / 2;
            this.systemCamera.x = point.x - centerX - (point.x - centerX - this.systemCamera.x) * ratio;
            this.systemCamera.y = point.y - centerY - (point.y - centerY - this.systemCamera.y) * ratio;
            this.systemScale = next;
            this.drawFrame(0);
            this.startLoop();
            return;
        }
        if (this.mode !== 'galaxy') return;
        const { x, y } = point;
        const previousZoom = Math.max(.001, this.zoom);
        const cursorWorldX = this.camera.x + (x - this.width / 2) / previousZoom;
        const cursorWorldY = this.camera.y + (y - this.height / 2) / previousZoom;
        if (this.canZoomToOverview && factor < 1 && previousZoom * factor < this.baseZoom * .7) {
            this.galaxySelectTarget.value = '0';
            this.changeGalaxy();
            return;
        }
        const minZoom = this.overviewGalaxies?.length ? this.baseZoom * .65 : Math.max(.025, this.baseZoom * .2);
        const maxZoom = this.overviewGalaxies?.length ? 2.6 : Math.min(2.6, this.baseZoom * 8);
        const nextZoom = clamp(previousZoom * factor, minZoom, maxZoom);
        this.camera.x = cursorWorldX - (x - this.width / 2) / nextZoom;
        this.camera.y = cursorWorldY - (y - this.height / 2) / nextZoom;
        this.zoom = this.targetZoom = nextZoom;
        this.hasUserCamera = true;
        this.drawFrame(0);
        this.startLoop();
    }

    syncListLink(system) {
        // Les deux vues utilisent l'identifiant validé par le serveur, jamais
        // le numéro local affiché qui peut être partagé entre deux galaxies.
        const listLink = this.element.parentElement.querySelector('[data-galaxy-list-link]');
        if (!listLink) return;
        const url = new URL(listLink.href);
        if (system) url.searchParams.set('system', system.id);
        else url.searchParams.delete('system');
        listLink.setAttribute('href', url.pathname + url.search + url.hash);
    }

    previewSystem(system, focus = true) {
        if (this.mode !== 'galaxy' || !system) return;
        if (system.remote) {
            const url = new URL(this.galaxySelectTarget.form.action);
            url.search = new URLSearchParams(new FormData(this.galaxySelectTarget.form));
            url.searchParams.set('galaxy', system.galaxyId);
            url.searchParams.set('system', system.id);
            window.location.assign(url);
            return;
        }
        this.planetReturnView = null;
        this.prepareSystemPanel(system);
        // La fiche reste en dehors de la scène : la sélection ne touche ni
        // la caméra ni les dimensions de la scène, même sur petit écran.
        this.hoveredSystem = null;
        this.tooltipTarget.hidden = true;
        this.showSystemPreview(focus);
    }

    prepareSystemPanel(system) {
        if (this.selectedSystem?.id !== system.id) {
            this.systemScale = 1;
            this.systemCamera = { x: 0, y: 0 };
        }
        this.selectedSystem = system;
        this.selectedPlanet = null;
        this.syncListLink(system);
        const template = this.element.querySelector('template[data-gv2-system="' + system.id + '"]');
        this.systemContentTarget.replaceChildren();
        if (template) this.systemContentTarget.append(template.content.cloneNode(true));
    }

    showSystemPreview(focus = true) {
        this.systemPanelTarget.hidden = false;
        this.planetPanelTarget.hidden = true;
        this.systemBackTarget.hidden = this.planetBackTarget.hidden = true;
        this.minimapWrapTarget.hidden = this.fleetLogTarget.parentElement.hidden = false;
        this.locationTarget.textContent = this.selectedSystem.name;
        this.coordinatesTarget.textContent = this.selectedSystem.galaxy + ':' + this.selectedSystem.number;
        this.mapHelpTarget.textContent = galaxyHelp;
        if (focus) this.focusPanel(this.systemPanelTarget);
        this.drawFrame(0);
    }

    enterSelectedSystem() {
        const system = this.selectedSystem;
        if (this.mode !== 'galaxy' || !system || !(system.known || system.northpol || system.voraclys)) return;
        this.savedCamera = { camera: { ...this.camera }, zoom: this.zoom, userCamera: this.hasUserCamera };
        this.planetReturnView = null;
        this.systemBackTarget.hidden = false;
        this.planetBackTarget.hidden = true;
        this.minimapWrapTarget.hidden = true;
        this.fleetLogTarget.parentElement.hidden = true;
        this.mapHelpTarget.textContent = solarHelp;
        const destinationZoom = clamp(this.baseZoom * 2.9, .25, 1.25);
        this.mode = this.motionReduced ? 'system' : 'transition-to-system';
        this.setCanvasMode('system');
        this.focusPanel(this.systemPanelTarget);
        if (this.motionReduced) {
            this.camera = { x: system.wx, y: system.wy };
            this.zoom = this.targetZoom = destinationZoom;
            this.drawFrame(0);
        } else {
            this.animateCamera(system.wx, system.wy, destinationZoom, 520, () => {
                this.mode = 'system';
                this.drawFrame(0);
            });
        }
    }

    animateCamera(x, y, zoom, duration, done) {
        this.cameraAnimation = {
            startX: this.camera.x, startY: this.camera.y, startZoom: this.targetZoom,
            endX: x, endY: y, endZoom: zoom, started: performance.now(), duration, done,
        };
        this.startLoop();
    }

    stepCameraAnimation(time) {
        const animation = this.cameraAnimation;
        if (!animation) return;
        const progress = clamp((time - animation.started) / animation.duration, 0, 1);
        const eased = 1 - Math.pow(1 - progress, 3);
        this.camera.x = animation.startX + (animation.endX - animation.startX) * eased;
        this.camera.y = animation.startY + (animation.endY - animation.startY) * eased;
        this.targetZoom = animation.startZoom + (animation.endZoom - animation.startZoom) * eased;
        if (progress === 1) {
            this.camera.x = animation.endX;
            this.camera.y = animation.endY;
            this.targetZoom = animation.endZoom;
            this.cameraAnimation = null;
            animation.done?.();
        }
    }

    toGalaxy() {
        const wasOverview = this.mode === 'galaxy' || this.planetReturnView === 'galaxy';
        this.syncListLink(null);
        this.setCanvasMode('galaxy');
        this.systemPanelTarget.hidden = true;
        this.planetPanelTarget.hidden = true;
        this.systemBackTarget.hidden = true;
        this.planetBackTarget.hidden = true;
        this.minimapWrapTarget.hidden = false;
        this.fleetLogTarget.parentElement.hidden = false;
        this.locationTarget.textContent = this.overviewGalaxies?.length ? this.gameMap.universe : this.gameMap.galaxy || this.gameMap.universe;
        this.coordinatesTarget.textContent = this.scopeCoordinates;
        this.mapHelpTarget.textContent = galaxyHelp;
        this.searchInputTarget.focus({ preventScroll: true });
        this.selectedSystem = this.selectedPlanet = this.planetReturnView = null;
        if (wasOverview) {
            this.mode = 'galaxy';
            this.drawFrame(0);
            return;
        }

        const saved = this.savedCamera || { camera: this.baseCamera, zoom: this.baseZoom };
        const done = () => {
            this.savedCamera = null;
            this.mode = 'galaxy';
            this.zoom = this.targetZoom = saved.zoom;
            this.hasUserCamera = saved.userCamera;
            this.drawFrame(0);
        };
        if (this.motionReduced) {
            this.camera = { ...saved.camera };
            done();
        } else {
            this.mode = 'transition-to-galaxy';
            this.animateCamera(saved.camera.x, saved.camera.y, saved.zoom, 420, done);
        }
    }

    setCanvasMode(mode) {
        this.element.dataset.view = mode;
        if (this.localFirstSteps) this.localFirstSteps.hidden = mode === 'galaxy';
        if (mode !== 'system') this.hideStations();
        this.galaxyCanvasTarget.classList.toggle('is-active', mode === 'galaxy');
        this.systemCanvasTarget.classList.toggle('is-active', mode === 'system');
        this.planetCanvasTarget.classList.toggle('is-active', mode === 'planet');
        if (mode !== 'galaxy') {
            this.hoveredSystem = null;
            this.tooltipTarget.hidden = true;
        }
    }

    selectPlanet(event) {
        const id = Number(event.currentTarget.dataset.planetId);
        this.selectPlanetById(id);
    }

    selectPlanetById(id) {
        if (!this.selectedSystem) return;
        const planet = this.selectedSystem.planets.find((candidate) => Number(candidate.id) === Number(id));
        if (!planet) return;
        this.selectedPlanet = planet;
        if (this.mode === 'galaxy') this.planetReturnView = 'galaxy';
        const template = this.element.querySelector('template[data-gv2-planet="' + planet.id + '"]');
        if (template) {
            this.planetContentTarget.replaceChildren(template.content.cloneNode(true));
            this.planetPanelTarget.hidden = false;
            this.systemPanelTarget.hidden = true;
            this.focusPanel(this.planetPanelTarget);
        }
        this.systemContentTarget.querySelectorAll('.gv2-planet-choice').forEach((button) => {
            button.classList.toggle('is-selected', Number(button.dataset.planetId) === Number(planet.id));
        });
        this.preparePlanetTexture(planet);
        this.drawFrame(0);
    }

    closePlanet() {
        this.toGalaxy();
    }

    returnToPlanetSystem() {
        // La planète vient toujours de la sélection courante (recherche ou fiche).
        this.toSystem(true);
    }

    focusPanel(panel) {
        const heading = panel.querySelector('h2');
        if (!heading) return;
        panel.scrollTop = 0;
        heading.tabIndex = -1;
        heading.focus({ preventScroll: true });
    }

    navigateBack(event) {
        if (event.key !== 'Escape' || event.defaultPrevented || event.target.closest('input, select, textarea')) return;
        if (this.displayedStation) {
            this.hoveredStation = this.focusedStation = null;
            this.updateStationLabel();
            event.preventDefault();
            return;
        }
        if (!this.planetBackTarget.hidden) this.toSystem(true);
        else if (!this.planetPanelTarget.hidden) this.toSystem(true);
        else if (!this.systemPanelTarget.hidden) this.toGalaxy();
        else return;
        event.preventDefault();
    }

    enterPlanetView() {
        if (!this.selectedPlanet) return;
        this.mode = this.motionReduced ? 'planet' : 'transition-to-planet';
        this.setCanvasMode('planet');
        this.systemPanelTarget.hidden = true;
        this.planetPanelTarget.hidden = false;
        this.systemBackTarget.hidden = true;
        this.planetBackTarget.hidden = false;
        this.minimapWrapTarget.hidden = true;
        this.fleetLogTarget.parentElement.hidden = true;
        this.locationTarget.textContent = this.selectedPlanet.name;
        this.coordinatesTarget.textContent = this.selectedPlanet.coordinates;
        this.mapHelpTarget.textContent = 'Représentation visuelle procédurale · utilisez ‹ Système pour revenir';
        if (this.motionReduced) {
            this.mode = 'planet';
            this.drawFrame(0);
        } else {
            window.setTimeout(() => { if (this.mode !== 'transition-to-planet') return; this.mode = 'planet'; this.drawFrame(0); }, 420);
        }
    }

    toSystem(restoreChoice = false) {
        if (!this.selectedSystem) return;
        if (this.planetReturnView === 'galaxy') {
            this.planetReturnView = null;
            this.mode = 'galaxy';
            this.setCanvasMode('galaxy');
            this.showSystemPreview(false);
            const choice = this.systemContentTarget.querySelector('[data-planet-id="' + this.selectedPlanet?.id + '"]');
            if (restoreChoice === true && choice) choice.focus({ preventScroll: true });
            else this.focusPanel(this.systemPanelTarget);
            return;
        }
        this.mode = this.motionReduced ? 'system' : 'transition-to-system-from-planet';
        this.setCanvasMode('system');
        this.planetPanelTarget.hidden = true;
        this.systemPanelTarget.hidden = false;
        this.systemBackTarget.hidden = false;
        this.planetBackTarget.hidden = true;
        const choice = this.systemContentTarget.querySelector('[data-planet-id="' + this.selectedPlanet?.id + '"]');
        if (choice?.getClientRects?.().length) choice.focus({ preventScroll: true });
        else this.focusPanel(this.systemPanelTarget);
        this.minimapWrapTarget.hidden = true;
        this.fleetLogTarget.parentElement.hidden = true;
        this.locationTarget.textContent = this.selectedSystem.name;
        this.coordinatesTarget.textContent = this.selectedSystem.galaxy + ':' + this.selectedSystem.number;
        this.mapHelpTarget.textContent = solarHelp;
        if (this.motionReduced) {
            this.mode = 'system';
            this.drawFrame(0);
        } else {
            window.setTimeout(() => { if (this.mode !== 'transition-to-system-from-planet') return; this.mode = 'system'; this.drawFrame(0); }, 420);
        }
    }

    systemCanvasClick(event) {
        if (this.suppressSystemClick) return;
        if (this.mode !== 'system') return;
        const planet = this.nearestPlanet(this.canvasPoint(event));
        if (!planet) return;
        this.selectPlanetById(planet.id);
        this.enterPlanetView();
    }

    systemCanvasDoubleClick(event) {
        if (this.suppressSystemClick) return;
        if (this.mode !== 'system') return;
        const planet = this.nearestPlanet(this.canvasPoint(event));
        if (!planet) return;
        this.selectPlanetById(planet.id);
        this.enterPlanetView();
    }

    buildSolarLayout(planets, bounds) {
        const centerX = (bounds.left + bounds.right) / 2;
        const centerY = (bounds.top + bounds.bottom) / 2;
        const radiusX = Math.max(60, (bounds.right - bounds.left) / 2 - 28);
        const radiusY = Math.max(50, (bounds.bottom - bounds.top) / 2 - 28);
        const aspect = Math.min(.85, radiusY / radiusX);
        const positions = [];
        [...planets].sort((a, b) => Number(a.position) - Number(b.position)).forEach((planet, index) => {
            const progress = planets.length === 1 ? .75 : .42 + .58 * index / (planets.length - 1);
            const radius = radiusX * progress;
            let best = null;
            for (let step = 0; step < 36; step += 1) {
                const angle = planet.visual.angle + step * Math.PI / 18;
                const x = centerX + Math.cos(angle) * radius;
                const y = centerY + Math.sin(angle) * radius * aspect;
                const clearance = Math.min(Math.hypot(x - centerX, y - centerY),
                    ...positions.map((other) => Math.hypot(x - other.x, y - other.y)));
                if (!best || clearance > best.clearance) best = { planet, x, y, radius, aspect, angle, clearance };
            }
            positions.push(best);
        });
        return { centerX, centerY, positions, radiusX, aspect };
    }

    advanceSolarLayout(layout, dt) {
        if (this.motionReduced || !(dt > 0)) return;
        for (const point of layout.positions) {
            point.angle += dt * point.planet.visual.speed;
            point.x = layout.centerX + Math.cos(point.angle) * point.radius;
            point.y = layout.centerY + Math.sin(point.angle) * point.radius * point.aspect;
        }
    }

    drawPlanetGlobe(ctx, x, y, radius, palette) {
        const globe = ctx.createRadialGradient(x - radius * .38, y - radius * .35, 0, x, y, radius);
        globe.addColorStop(0, this.rgb(palette.cloud, .95));
        globe.addColorStop(.4, this.rgb(palette.land, 1));
        globe.addColorStop(.72, this.rgb(palette.sea, 1));
        globe.addColorStop(1, 'rgba(3,8,17,.96)');
        ctx.beginPath();
        ctx.arc(x, y, radius, 0, Math.PI * 2);
        ctx.fillStyle = globe;
        ctx.fill();
        ctx.save();
        ctx.beginPath();
        ctx.arc(x, y, radius, 0, Math.PI * 2);
        ctx.clip();
        ctx.fillStyle = 'rgba(0,0,0,.26)';
        ctx.fillRect(x, y - radius, radius, radius * 2);
        ctx.restore();
    }

    drawSystem(dt) {
        const ctx = this.systemCanvasTarget.getContext('2d');
        ctx.clearRect(0, 0, this.width, this.height);
        const system = this.selectedSystem;
        this.drawSystemBackdrop(ctx, system);
        if (!system) return;
        const mobile = this.width <= 720;
        const bounds = {
            left: 24,
            right: this.width - 24,
            top: 40,
            bottom: this.height - 40,
        };
        const key = [system.id, this.width, this.height, bounds.right].join(':');
        if (this.solarLayoutCache?.key !== key) this.solarLayoutCache = { key, ...this.buildSolarLayout(system.planets, bounds) };
        this.advanceSolarLayout(this.solarLayoutCache, dt);
        const { centerX: layoutX, centerY: layoutY, positions } = this.solarLayoutCache;
        const centerX = layoutX + this.systemCamera.x;
        const centerY = layoutY + this.systemCamera.y;
        ctx.save();
        ctx.translate(centerX, centerY);
        ctx.scale(mobile ? .45 : .65, mobile ? .45 : .65);
        this.drawStar(ctx, 0, 0, system.starColor || '#ffe28c', this.elapsed);
        ctx.restore();

        for (const { planet, x: baseX, y: baseY, radius: orbitRadius, aspect } of positions) {
            const x = centerX + (baseX - layoutX) * this.systemScale;
            const y = centerY + (baseY - layoutY) * this.systemScale;
            const radius = orbitRadius * this.systemScale;
            const visual = planet.visual;
            visual.sx = x;
            visual.sy = y;
            ctx.beginPath();
            ctx.ellipse(centerX, centerY, radius, radius * aspect, 0, 0, Math.PI * 2);
            ctx.strokeStyle = 'rgba(209,225,246,.095)';
            ctx.lineWidth = .7;
            ctx.stroke();
            const planetRadius = clamp(visual.radius * (mobile ? .75 : 1), mobile ? 10 : 12, mobile ? 16 : 21);
            visual.screenRadius = planetRadius;
            if (visual.ring) this.drawRing(ctx, x, y, planetRadius, visual.palette.glow, true);
            const halo = ctx.createRadialGradient(x, y, 0, x, y, planetRadius * 3.4);
            halo.addColorStop(0, visual.palette.glow + '38');
            halo.addColorStop(1, visual.palette.glow + '00');
            ctx.fillStyle = halo;
            ctx.fillRect(x - planetRadius * 3.4, y - planetRadius * 3.4, planetRadius * 6.8, planetRadius * 6.8);
            this.drawPlanetGlobe(ctx, x, y, planetRadius, visual.palette);
            if (visual.ring) this.drawRing(ctx, x, y, planetRadius, visual.palette.glow, false);
            if (this.selectedPlanet?.id === planet.id) {
                ctx.beginPath();
                ctx.arc(x, y, planetRadius + 7, 0, Math.PI * 2);
                ctx.strokeStyle = '#00d4ff';
                ctx.setLineDash([3, 4]);
                ctx.stroke();
                ctx.setLineDash([]);
            }
            ctx.font = '12px "JetBrains Mono", monospace';
            ctx.textAlign = 'center';
            ctx.fillStyle = '#c3d5e6';
            ctx.fillText(String(planet.position).padStart(2, '0'), x, y + planetRadius + 17);
            if (this.selectedPlanet?.id === planet.id) {
                ctx.font = '600 14px "Chakra Petch", sans-serif';
                ctx.strokeStyle = '#050910';
                ctx.lineWidth = 4;
                const labelX = clamp(x, 80, this.width - 80);
                ctx.strokeText(planet.name, labelX, y + planetRadius + 35);
                ctx.fillStyle = '#f1f7ff';
                ctx.fillText(planet.name, labelX, y + planetRadius + 35);
            }
            const marker = mapMarkers[planet.relation] || mapMarkers.uninhabited;
            this.drawMarkers(ctx, [{ ...marker, color: this.markerColors[planet.relation], symbol: marker.symbol + (planet.relation === 'npc' ? ' ' + planet.conquestLevel : '') }], x, y - planetRadius - 10);
        }
        const entry = { x: centerX + (this.solarLayoutCache.radiusX + 24) * this.systemScale, y: centerY };
        // Les stations et les signaux partagent le temps visuel. Le focus ou le survol
        // stabilise le repère pour permettre de l’activer au clavier ou à la souris.
        if (this.mode === 'system' && !this.motionReduced && !this.focusedStation && !this.hoveredStation) this.solarEventTime += dt;
        const hall = system.known && system.hall;
        const pirate = system.known && this.pirateSystems.has(system.id);
        const hallPoint = this.stationOrbit(ctx, centerX, centerY, (mobile ? 42 : 62) * this.systemScale, -.45 + this.solarEventTime * .065, hall);
        const piratePoint = this.stationOrbit(ctx, centerX, centerY, this.solarLayoutCache.radiusX * 1.10 * this.systemScale, -.8 + this.solarEventTime * .035, pirate);
        if (system.known) {
            this.drawLocalFlights(ctx, system, entry, hallPoint);
            this.drawRelayContacts(ctx, system, entry, { x: centerX, y: centerY });
        }
        if (this.mode === 'system' && (this.hasNorthpolTarget || this.hasVoraclysTarget)) {
            this.drawSolarEvents(ctx, system, centerX, centerY);
        }
        if (this.mode === 'system') this.layoutStations(hall, pirate, hallPoint, piratePoint);
    }

    drawSolarEvents(ctx, system, centerX, centerY) {
        // Ces mouvements illustrent le signal public. Ils ne créent ni planète colonisable ni trajet de flotte.
        const { radiusX, aspect } = this.solarLayoutCache;
        const scale = radiusX * this.systemScale;
        for (const marker of this.northpolTargets) {
            if (system.id !== Number(marker.dataset.systemId)) {
                this.placeMapMarker(marker, -50, -50, 'system');
                continue;
            }
            const radius = scale * .32;
            const angle = .75 + Number(marker.dataset.stack) + this.solarEventTime * .055;
            ctx.beginPath();
            ctx.ellipse(centerX, centerY, radius, radius * aspect, 0, 0, Math.PI * 2);
            ctx.strokeStyle = 'rgba(177,223,248,.42)';
            ctx.lineWidth = 1;
            ctx.stroke();
            this.placeMapMarker(marker, centerX + radius * Math.cos(angle), centerY + radius * aspect * Math.sin(angle), 'system');
        }
        for (const marker of this.voraclysTargets) {
            if (system.id !== Number(marker.dataset.systemId) || marker.dataset.pursuit === '1') {
                this.placeMapMarker(marker, -50, -50, 'system');
                continue;
            }
            if (marker.dataset.cocoonOrbit) {
                this.placeCocoon(ctx, system, marker, centerX, centerY, scale, aspect);
                continue;
            }
            const time = marker.dataset.phase === 'cocoon' ? 0 : this.solarEventTime;
            const phase = Number(marker.dataset.stack) + .8;
            const x = centerX + scale * .60 * Math.sin(phase + time * .13);
            const y = centerY + scale * aspect * (.36 * Math.sin(time * .21 - phase) + .15 * Math.cos(time * .09));
            // La silhouette originale regarde vers la gauche. Orienter la tête dans le sens du déplacement.
            const facingRight = Math.cos(phase + time * .13) > 0;
            if (marker.hasAttribute('data-facing-right') !== facingRight) marker.toggleAttribute('data-facing-right', facingRight);
            this.placeMapMarker(marker, x, y, 'system');
        }
    }

    placeCocoon(ctx, system, marker, centerX, centerY, scale, aspect) {
        const orbit = Number(marker.dataset.cocoonOrbit);
        const host = system.planets.find(planet => Number(planet.position) === orbit);
        let x = host?.visual.sx;
        let y = host?.visual.sy;
        if (!host) {
            // Le signal public dessine seulement le corps porteur. Il ne crée aucune planète interactive.
            const radius = scale * (.40 + .05 * orbit);
            const phase = orbit * 2.4;
            x = centerX + radius * Math.cos(phase);
            y = centerY + radius * aspect * Math.sin(phase);
            ctx.beginPath();
            ctx.arc(x, y, 10, 0, Math.PI * 2);
            ctx.fillStyle = '#77718c';
            ctx.fill();
            ctx.fillStyle = '#f1f7ff';
            ctx.textAlign = 'center';
            ctx.fillText(String(orbit), x, y + 24);
        }
        ctx.beginPath();
        ctx.ellipse(x, y, 36, 24, 0, 0, Math.PI * 2);
        ctx.strokeStyle = '#bc8be3';
        ctx.stroke();
        const angle = -.8 + this.solarEventTime * .15;
        this.placeMapMarker(marker, x + 36 * Math.cos(angle), y + 24 * Math.sin(angle), 'system');
    }

    hideStations() {
        this.stationsTarget.hidden = true;
        this.hallStationTarget.hidden = this.pirateStationTarget.hidden = true;
        this.hoveredStation = this.focusedStation = null;
        this.updateStationLabel();
    }

    stationOrbit(ctx, centerX, centerY, radius, angle, visible) {
        const height = radius * this.solarLayoutCache.aspect;
        if (visible) {
            ctx.save();
            ctx.beginPath();
            ctx.ellipse(centerX, centerY, radius, height, 0, 0, Math.PI * 2);
            ctx.strokeStyle = 'rgba(144, 207, 225, .35)';
            ctx.setLineDash([3, 5]);
            ctx.stroke();
            ctx.restore();
        }
        return { x: centerX + radius * Math.cos(angle), y: centerY + height * Math.sin(angle) };
    }

    layoutStations(hall, pirate, hallPoint, piratePoint) {
        if (!hall && !pirate) {
            if (!this.stationsTarget.hidden) this.hideStations();
            return;
        }
        this.stationsTarget.hidden = false;
        const { positions } = this.solarLayoutCache;
        const diameter = Math.min(24, ...positions.map(({ planet }) => planet.visual.screenRadius * 2));
        this.setStation(this.hallStationTarget, hall, hallPoint.x, hallPoint.y, diameter);
        this.setStation(this.pirateStationTarget, pirate, piratePoint.x, piratePoint.y, diameter);
        if (!this.stationsTarget.contains(this.displayedStation) || this.displayedStation?.hidden) this.updateStationLabel();
    }

    setStation(link, available, x, y, diameter) {
        const visible = Boolean(available) && x >= 22 && y >= 22 && x <= this.width - 22 && y <= this.height - 22;
        if (!visible && link === document.activeElement) this.systemBackTarget.focus({ preventScroll: true });
        if (link.hidden === visible) link.hidden = !visible;
        if (!visible) {
            if (this.hoveredStation === link) this.hoveredStation = null;
            if (this.focusedStation === link) this.focusedStation = null;
            return;
        }
        const image = link.querySelector('img');
        if (!image.hasAttribute('src')) image.src = image.dataset.src;
        const style = '--station-x:' + x.toFixed(1) + 'px;--station-y:' + y.toFixed(1) + 'px;--planet-diameter:' + diameter + 'px';
        if (link.getAttribute('style') !== style) link.setAttribute('style', style);
        if (available.profileUrl) {
            if (link.getAttribute('href') !== available.profileUrl) link.setAttribute('href', available.profileUrl);
            const label = available.tag ? 'Hall de guilde [' + available.tag + ']' : 'Hall de guilde';
            if (link.getAttribute('aria-label') !== label) {
                // Le même repère sert aux différents systèmes visités.
                link.setAttribute('aria-label', label);
                link.querySelector('.gv2-station-label').textContent = label;
            }
        }
    }

    stationLink(target) {
        return target.closest('.gv2-station');
    }

    stationHover(event) {
        if (event.pointerType !== 'mouse') return;
        const link = this.stationLink(event.target);
        if (!link || link.contains(event.relatedTarget)) return;
        this.hoveredStation = link;
        this.updateStationLabel();
    }

    stationLeave(event) {
        const link = this.stationLink(event.target);
        if (event.pointerType !== 'mouse' || !link || link.contains(event.relatedTarget)) return;
        this.hoveredStation = null;
        this.updateStationLabel();
    }

    stationFocus(event) {
        const link = this.stationLink(event.target);
        this.focusedStation = link?.matches(':focus-visible') ? link : null;
        this.updateStationLabel();
    }

    stationBlur(event) {
        if (!this.stationLink(event.target)) return;
        this.focusedStation = null;
        this.updateStationLabel();
    }

    updateStationLabel() {
        const next = [this.focusedStation, this.hoveredStation]
            .find((link) => link && !link.hidden) || null;
        if (next === this.displayedStation) return;
        // Un seul nom reste affiché. Échap peut le fermer en conservant le focus sur le lien.
        this.displayedStation?.removeAttribute('data-show-label');
        this.displayedStation = next;
        next?.setAttribute('data-show-label', '');
    }

    drawStar(ctx, x, y, color, time) {
        const pulse = 1 + .022 * Math.sin(time * 1.2) + .012 * Math.sin(time * 2.3);
        for (let i = 3; i >= 0; i--) {
            const radius = (105 + i * 42) * pulse;
            const glow = ctx.createRadialGradient(x, y, radius * .12, x, y, radius);
            glow.addColorStop(0, color + '22');
            glow.addColorStop(.42, color + '0b');
            glow.addColorStop(1, color + '00');
            ctx.fillStyle = glow;
            ctx.beginPath();
            ctx.arc(x, y, radius, 0, Math.PI * 2);
            ctx.fill();
        }
        ctx.save();
        ctx.translate(x, y);
        for (let i = 0; i < 5; i++) {
            const angle = i * 1.257 + time * .018;
            const length = 7 + 4 * Math.sin(time * .5 + i * 2);
            ctx.beginPath();
            ctx.moveTo(Math.cos(angle) * 26, Math.sin(angle) * 26);
            ctx.quadraticCurveTo(Math.cos(angle + .12) * (30 + length), Math.sin(angle + .12) * (30 + length), Math.cos(angle + .25) * 26, Math.sin(angle + .25) * 26);
            ctx.strokeStyle = color + '55';
            ctx.lineWidth = 1.4;
            ctx.stroke();
        }
        ctx.restore();
        const core = ctx.createRadialGradient(x - 4, y - 4, 0, x, y, 36 * pulse);
        core.addColorStop(0, '#ffffff');
        core.addColorStop(.14, color);
        core.addColorStop(.65, color + 'a0');
        core.addColorStop(1, color + '00');
        ctx.fillStyle = core;
        ctx.beginPath();
        ctx.arc(x, y, 36 * pulse, 0, Math.PI * 2);
        ctx.fill();
    }

    drawRing(ctx, x, y, radius, color, back) {
        ctx.save();
        ctx.beginPath();
        ctx.ellipse(x, y, radius * 2.15, radius * .52, -.18, back ? Math.PI : 0, back ? Math.PI * 2 : Math.PI);
        ctx.strokeStyle = color + (back ? '45' : '75');
        ctx.lineWidth = Math.max(1.2, radius * .28);
        ctx.stroke();
        ctx.restore();
    }

    drawLocalStars(ctx) {
        for (const star of this.backgroundStars) {
            const alpha = star.alpha * (.6 + .4 * Math.sin(this.elapsed + star.phase));
            ctx.fillStyle = 'rgba(201,216,239,' + alpha + ')';
            ctx.fillRect(star.x * this.width, star.y * this.height, star.size, star.size);
        }
    }

    activeRelayContacts(system, now = (Date.now() + this.serverClockOffset) / 1000) {
        if (Number(this.relayTraffic?.systemId) !== Number(system.id)) return [];
        return this.relayTraffic.contacts.filter(contact => contact.observedAt <= now && now < contact.until);
    }

    drawRelayContacts(ctx, system, entryPoint, stationPoint) {
        if (!system.known) return;
        const now = (Date.now() + this.serverClockOffset) / 1000;
        const pointAt = position => {
            if (position === 0) return stationPoint;
            if (position === 10) return entryPoint;
            const visual = system.planets.find(planet => planet.position === position)?.visual;
            return visual && { x: visual.sx, y: visual.sy };
        };
        for (const contact of this.activeRelayContacts(system, now)) {
            const start = pointAt(contact.segmentStart);
            const end = pointAt(contact.to);
            if (!start || !end || contact.to === contact.segmentStart) continue;
            const fraction = clamp((contact.from - contact.segmentStart) / (contact.to - contact.segmentStart), 0, 1);
            const progress = fraction + (1 - fraction) * (now - contact.observedAt) / (contact.until - contact.observedAt);
            const dx = end.x - start.x, dy = end.y - start.y;
            const x = start.x + dx * progress, y = start.y + dy * progress;
            ctx.save();
            ctx.strokeStyle = '#f5cd82a8';
            ctx.setLineDash([3, 5]);
            ctx.beginPath();
            ctx.moveTo(x, y);
            ctx.lineTo(end.x, end.y);
            ctx.stroke();
            ctx.restore();
            this.drawFlightArrow(ctx, x, y, dx, dy, '#f5cd82');
        }
    }

    drawLocalFlights(ctx, system, entryPoint, hallPoint) {
        const now = Date.now() + this.serverClockOffset;
        // La position 10 est la frontière du système. Les positions 1 à 9 suivent leurs globes.
        const pointAt = position => {
            if (position === 0) return hallPoint;
            if (position === 10) return entryPoint;
            const visual = system.planets.find(planet => planet.position === position)?.visual;
            return visual && { x: visual.sx, y: visual.sy };
        };
        for (const flight of this.flights) {
            if (flight.guildFlight && !this.showGuildFlights) continue;
            const color = flight.watchApproach ? missionColors.attack : missionColors[flight.mission] || '#00d4ff';
            if (!['traveling', 'returning'].includes(flight.status)) {
                const planet = system.planets.find(candidate => candidate.id === flight.destinationPlanetId);
                if (!planet?.visual) continue;
                ctx.save();
                ctx.strokeStyle = color;
                ctx.globalAlpha = .55 + .25 * Math.sin(this.elapsed * 2 + Number(flight.id));
                ctx.beginPath();
                ctx.arc(planet.visual.sx, planet.visual.sy, 8 + 3 * Math.sin(this.elapsed * 2), 0, Math.PI * 2);
                ctx.stroke();
                ctx.restore();
                continue;
            }
            if (!(flight.watchStart || flight.departureAt) || flight.recallRoute?.hidden) continue;
            const progress = this.flightProgress(flight, now);
            const returning = !flight.intergalactic && flight.status === 'returning' && (!flight.forwardRoute || Boolean(flight.recallRoute));
            // Un rappel vers l’origine retrace la fraction déjà parcourue. Un repli vers
            // une autre colonie n’a pas de segments figés pour sa nouvelle destination.
            if (flight.recallRoute && (flight.recallRoute.returnSystemId !== flight.originSystemId
                || flight.recallRoute.returnPosition !== Number(flight.originCoordinates?.split(':').at(-1)))) continue;
            const routeProgress = returning ? (1 - progress) * (flight.recallRoute?.startProgress ?? 1) : progress;
            let leg = flight.localLegs?.find(segment => segment.systemId === system.id
                && routeProgress >= segment.start && routeProgress <= segment.end);
            // Pour un ancien vol entièrement local, les deux positions et l’ETA suffisent.
            if (!flight.intergalactic && !leg && !flight.localLegs?.length && flight.originSystemId === system.id && flight.destinationSystemId === system.id) {
                leg = { from: Number(flight.originCoordinates.split(':').at(-1)),
                    to: Number(flight.destinationCoordinates.split(':').at(-1)), start: 0, end: 1 };
                if (!flight.destinationPlanetId) leg.to = flight.mission === 'guild_hall_convoy' ? 0 : 10;
            }
            if (!leg || leg.end <= leg.start || !Number.isFinite(routeProgress)) continue;
            const start = pointAt(leg.from);
            const end = pointAt(leg.to);
            if (!start || !end) continue;
            const part = (routeProgress - leg.start) / (leg.end - leg.start);
            const dx = end.x - start.x, dy = end.y - start.y;
            ctx.save();
            ctx.strokeStyle = color + '99';
            ctx.setLineDash([4, 7]);
            ctx.beginPath();
            const fromFraction = leg.fromFraction ?? 0;
            const toFraction = leg.toFraction ?? 1;
            const fraction = fromFraction + part * (toFraction - fromFraction);
            ctx.moveTo(start.x + dx * fromFraction, start.y + dy * fromFraction);
            ctx.lineTo(start.x + dx * toFraction, start.y + dy * toFraction);
            ctx.stroke();
            ctx.restore();
            this.drawFlightArrow(ctx, start.x + dx * fraction, start.y + dy * fraction,
                returning ? -dx : dx, returning ? -dy : dy, color);
        }
    }

    drawPlanet(dt) {
        const ctx = this.planetCanvasTarget.getContext('2d');
        ctx.clearRect(0, 0, this.width, this.height);
        const planet = this.selectedPlanet;
        this.drawPlanetBackdrop(ctx, planet);
        if (!planet) return;
        const visual = planet.visual;
        if (!visual.sphereCanvas) this.preparePlanetTexture(planet);
        const radius = Math.min(this.width, this.height) * .27 * this.planetScale;
        const x = this.width * .5, y = this.height * .5;
        const color = visual.palette.glow;
        for (let i = 5; i >= 0; i--) {
            const glowRadius = radius + 7 + i * 9;
            const atmosphere = ctx.createRadialGradient(x, y, radius - 6, x, y, glowRadius);
            atmosphere.addColorStop(0, color + '00');
            atmosphere.addColorStop(.58, color + '0' + Math.min(9, i + 2));
            atmosphere.addColorStop(1, color + '00');
            ctx.fillStyle = atmosphere;
            ctx.beginPath();
            ctx.arc(x, y, glowRadius, 0, Math.PI * 2);
            ctx.fill();
        }
        if (visual.ring) this.drawPlanetRings(ctx, x, y, radius, color, true);
        this.drawDecorativeMoon(ctx, visual, x, y, radius, true);
        if (!this.motionReduced) visual.rotation += dt * .14;
        this.renderSphere(visual, radius, visual.rotation);
        ctx.save();
        ctx.beginPath();
        ctx.arc(x, y, radius, 0, Math.PI * 2);
        ctx.clip();
        ctx.drawImage(visual.sphereCanvas, x - radius, y - radius, radius * 2, radius * 2);
        ctx.restore();
        ctx.save();
        ctx.beginPath();
        ctx.arc(x, y, radius * 1.006, 0, Math.PI * 2);
        ctx.strokeStyle = color + '99';
        ctx.lineWidth = Math.max(1, radius * .014);
        ctx.shadowColor = color;
        ctx.shadowBlur = Math.max(5, radius * .055);
        ctx.stroke();
        ctx.restore();
        if (visual.ring) this.drawPlanetRings(ctx, x, y, radius, color, false);
        this.drawDecorativeMoon(ctx, visual, x, y, radius, false);
        const light = ctx.createRadialGradient(x - radius * .48, y - radius * .42, 0, x - radius * .35, y - radius * .3, radius * 1.7);
        light.addColorStop(0, 'rgba(255,255,255,.12)');
        light.addColorStop(.35, 'rgba(100,180,255,.035)');
        light.addColorStop(1, 'rgba(0,0,0,.42)');
        ctx.fillStyle = light;
        ctx.beginPath();
        ctx.arc(x, y, radius, 0, Math.PI * 2);
        ctx.fill();
    }

    sampleTextureNoise(grid, columns, rows, u, v) {
        const gx = ((u % 1) + 1) % 1 * columns;
        const x0 = Math.floor(gx) % columns;
        const x1 = (x0 + 1) % columns;
        const txRaw = gx - Math.floor(gx);
        const tx = txRaw * txRaw * (3 - 2 * txRaw);
        const gy = clamp(v, 0, 1) * (rows - 1);
        const y0 = Math.floor(gy);
        const y1 = Math.min(rows - 1, y0 + 1);
        const tyRaw = gy - y0;
        const ty = tyRaw * tyRaw * (3 - 2 * tyRaw);
        const top = grid[y0 * columns + x0] * (1 - tx) + grid[y0 * columns + x1] * tx;
        const bottom = grid[y1 * columns + x0] * (1 - tx) + grid[y1 * columns + x1] * tx;
        return top * (1 - ty) + bottom * ty;
    }

    preparePlanetTexture(planet) {
        const visual = planet.visual;
        const width = 384, height = 192;
        const canvas = document.createElement('canvas');
        canvas.width = width;
        canvas.height = height;
        const context = canvas.getContext('2d');
        const image = context.createImageData(width, height);
        const pixels = image.data;
        const random = this.seededRandom(visual.seed);
        const palette = visual.palette;
        const octaves = [
            { columns: 4, rows: 3, weight: .48 },
            { columns: 8, rows: 5, weight: .25 },
            { columns: 16, rows: 9, weight: .14 },
            { columns: 32, rows: 17, weight: .08 },
            { columns: 64, rows: 33, weight: .05 },
        ].map((octave) => ({
            ...octave,
            values: Array.from({ length: octave.columns * octave.rows }, () => random()),
        }));
        const smooth = (value, low, high) => {
            const t = clamp((value - low) / (high - low), 0, 1);
            return t * t * (3 - 2 * t);
        };

        for (let y = 0; y < height; y += 1) {
            const v = y / (height - 1);
            for (let x = 0; x < width; x += 1) {
                const u = x / width;
                let elevation = 0, cloudNoise = 0;
                for (let octave = 0; octave < octaves.length; octave += 1) {
                    const layer = octaves[octave];
                    const noise = this.sampleTextureNoise(layer.values, layer.columns, layer.rows, u, v);
                    elevation += noise * layer.weight;
                    if (octave < 4) cloudNoise += noise * (octave === 0 ? .38 : octave === 1 ? .32 : .2);
                }

                const latitude = Math.abs(v * 2 - 1);
                let landMix;
                if (visual.kind === 'gas') {
                    const bands = Math.sin(v * Math.PI * 28 + elevation * 8) * .18;
                    const turbulence = Math.sin(u * 18 + elevation * 7 + Math.cos(v * 21) * 2) * .07;
                    landMix = smooth(.5 + bands + turbulence + elevation * .2, .42, .62);
                } else {
                    landMix = smooth(elevation + (visual.kind === 'ice' ? .04 : 0), .48, .56);
                    if (visual.kind === 'ice') landMix = Math.max(landMix, smooth(latitude, .72, .91) * .82);
                }

                const pixel = (y * width + x) * 4;
                const coast = 1 - Math.min(1, Math.abs(elevation - .52) * 24);
                let red = palette.sea[0] * (1 - landMix) + palette.land[0] * landMix;
                let green = palette.sea[1] * (1 - landMix) + palette.land[1] * landMix;
                let blue = palette.sea[2] * (1 - landMix) + palette.land[2] * landMix;
                const surfaceShade = (elevation - .5) * 20 + coast * 8;
                red += surfaceShade;
                green += surfaceShade;
                blue += surfaceShade;

                const cloudMask = smooth(cloudNoise + Math.sin(v * Math.PI * 4 + elevation * 5) * .06, .66, .79);
                const cloudAmount = visual.kind === 'gas' ? cloudMask * .72 : cloudMask * .46;
                red = red * (1 - cloudAmount) + palette.cloud[0] * cloudAmount;
                green = green * (1 - cloudAmount) + palette.cloud[1] * cloudAmount;
                blue = blue * (1 - cloudAmount) + palette.cloud[2] * cloudAmount;
                const variation = (random() - .5) * 5;
                pixels[pixel] = clamp(red + variation, 0, 255);
                pixels[pixel + 1] = clamp(green + variation, 0, 255);
                pixels[pixel + 2] = clamp(blue + variation, 0, 255);
                pixels[pixel + 3] = 255;
            }
        }
        context.putImageData(image, 0, 0);
        visual.texture = canvas;
        visual.textureWidth = width;
        visual.textureHeight = height;
        visual.texturePixels = pixels;
        visual.sphereCanvas = document.createElement('canvas');
        visual.sphereCanvas.width = visual.sphereCanvas.height = visual.sphereSize;
        visual.sphereContext = visual.sphereCanvas.getContext('2d');
    }

    renderSphere(visual, radius, rotation) {
        const size = visual.sphereSize, pixels = new Uint8ClampedArray(size * size * 4);
        const texture = visual.texturePixels;
        const textureWidth = visual.textureWidth, textureHeight = visual.textureHeight;
        const lightX = -.46, lightY = -.28, lightZ = .84;
        const atmosphereColor = visual.palette.glow.match(/[a-f0-9]{2}/gi)?.map((part) => parseInt(part, 16)) || [126, 185, 231];
        for (let y = 0; y < size; y++) {
            for (let x = 0; x < size; x++) {
                const nx = (x - size / 2 + .5) / (size / 2);
                const ny = (y - size / 2 + .5) / (size / 2);
                const distance = nx * nx + ny * ny;
                if (distance >= 1) continue;
                const nz = Math.sqrt(1 - distance);
                const longitude = Math.atan2(nx, nz) / (Math.PI * 2) + rotation / (Math.PI * 2);
                const latitude = Math.acos(clamp(ny, -1, 1)) / Math.PI;
                const tx = Math.floor(((longitude % 1 + 1) % 1) * (textureWidth - 1));
                const ty = clamp(Math.floor(latitude * (textureHeight - 1)), 0, textureHeight - 1);
                const index = (ty * textureWidth + tx) * 4;
                const diffuse = Math.max(0, nx * lightX + ny * lightY + nz * lightZ);
                const illumination = .075 + diffuse * .925;
                const specular = Math.pow(diffuse, visual.kind === 'gas' ? 28 : 42) * (visual.kind === 'gas' ? 18 : 30);
                const edge = Math.pow(1 - nz, 2.15) * .24;
                const pixelIndex = (y * size + x) * 4;
                pixels[pixelIndex] = clamp(texture[index] * illumination + specular + atmosphereColor[0] * edge, 0, 255);
                pixels[pixelIndex + 1] = clamp(texture[index + 1] * illumination + specular + atmosphereColor[1] * edge, 0, 255);
                pixels[pixelIndex + 2] = clamp(texture[index + 2] * illumination + specular + atmosphereColor[2] * edge, 0, 255);
                pixels[pixelIndex + 3] = 255;
            }
        }
        const image = new ImageData(pixels, size, size);
        visual.sphereContext.putImageData(image, 0, 0);
    }

    drawPlanetRings(ctx, x, y, radius, color, behind) {
        ctx.save();
        ctx.translate(x, y);
        ctx.scale(1, .32);
        const inner = radius * 1.35, outer = radius * 1.95;
        const gradient = ctx.createRadialGradient(0, 0, inner, 0, 0, outer);
        gradient.addColorStop(0, color + '05');
        gradient.addColorStop(.35, color + (behind ? '55' : '88'));
        gradient.addColorStop(1, color + '05');
        ctx.beginPath();
        ctx.arc(0, 0, outer, behind ? Math.PI : 0, behind ? Math.PI * 2 : Math.PI);
        ctx.lineTo(Math.cos(Math.PI) * inner, Math.sin(Math.PI) * inner);
        ctx.arc(0, 0, inner, Math.PI, 0, true);
        ctx.closePath();
        ctx.fillStyle = gradient;
        ctx.fill();
        ctx.restore();
    }

    drawDecorativeMoon(ctx, visual, x, y, radius, behind) {
        const angle = this.elapsed * .28 + visual.moonAngle;
        if ((Math.sin(angle) < 0) !== behind) return;
        const moonX = x + Math.cos(angle) * (radius + visual.moonDistance);
        const moonY = y + Math.sin(angle) * (radius + visual.moonDistance) * .35;
        ctx.beginPath();
        ctx.arc(moonX, moonY, visual.moonSize, 0, Math.PI * 2);
        ctx.fillStyle = '#bac9d9';
        ctx.shadowColor = '#9fd9ff';
        ctx.shadowBlur = 8;
        ctx.fill();
        ctx.shadowBlur = 0;
    }

    rgb(color, alpha) {
        return 'rgba(' + color.join(',') + ',' + alpha + ')';
    }

    updateFlightTimers() {
        const now = Date.now() + this.serverClockOffset;
        for (const flight of this.flights) {
            if (!flight.transitRanges?.length) continue;
            const stage = this.fleetLogTarget.querySelector(`[data-flight-id="${flight.id}"] [data-intergalactic-stage]`);
            if (!stage) continue;
            const progress = this.flightProgress(flight, now);
            const crossing = flight.transitRanges.some(range => progress >= range.start && progress < range.end);
            const leg = flight.mapLegs?.find(range => progress >= range.start && progress < range.end);
            const galaxy = leg && (this.systemById.get(leg.fromSystemId) || this.systemById.get(leg.toSystemId))?.galaxy;
            stage.hidden = !crossing && !galaxy;
            stage.textContent = crossing ? '· En transit' : (galaxy ? '· Galaxie ' + galaxy : '');
        }
        this.element.querySelectorAll('[data-galaxy-v2-countdown]').forEach((element) => {
            const arrival = Date.parse(element.dataset.galaxyV2Countdown || '');
            if (!Number.isFinite(arrival)) return;
            const remaining = Math.max(0, Math.floor((arrival - now) / 1000));
            const minutes = Math.floor(remaining / 60);
            const seconds = remaining % 60;
            element.textContent = remaining > 0 ? 'Arrivée dans ' + minutes + ' min ' + seconds.toString().padStart(2, '0') + ' s' : 'Arrivée imminente';
        });
    }

    indexSearch() {
        this.searchIndex = [];
        for (const system of this.systems) {
            this.searchIndex.push({
                type: 'system', id: system.id, system,
                name: system.name + (system.northpol ? ' · Northpol' : '') + (system.cocoon ? ' · Cocon de Voraclys' : (system.voraclys ? ' · Voraclys, le Léviathan' : '')),
                detail: system.galaxy + ':' + system.number + (system.remote && system.known ? ' · système exploré' : system.known ? ' · ' + system.planets.length + ' planètes cartographiées' : ' · signal inconnu'),
            });
            if (system.known) {
                for (const planet of system.planets) {
                    this.searchIndex.push({
                        type: 'planet', id: planet.id, system, planet, name: planet.name,
                        detail: planet.coordinates + ' · ' + (planet.ownedByCurrentPlayer ? 'Votre colonie' : (planet.ownerName || (planet.npc ? 'Monde PNJ' : 'Inhabitée'))),
                    });
                }
            }
        }
    }

    search() {
        const query = this.searchInputTarget.value.trim().toLocaleLowerCase('fr');
        this.searchClearTarget.classList.toggle('is-visible', query.length > 0);
        this.searchClearTarget.hidden = query.length === 0;
        this.searchResultsTarget.replaceChildren();
        if (query.length < 2) {
            this.hideSearchResults();
            return;
        }
        const matches = this.searchIndex
            .map((item) => {
                const name = item.name.toLocaleLowerCase('fr');
                const coords = item.detail.toLocaleLowerCase('fr');
                const score = name === query ? 100 : name.startsWith(query) ? 80 : name.includes(query) ? 50 : coords.includes(query) ? 25 : 0;
                return score ? { ...item, score } : null;
            })
            .filter(Boolean)
            .sort((a, b) => b.score - a.score)
            .slice(0, 12);
        if (!matches.length) {
            const empty = document.createElement('div');
            empty.className = 'gv2-search-empty';
            empty.textContent = 'Aucun résultat connu pour « ' + this.searchInputTarget.value.trim() + ' ».';
            this.searchResultsTarget.append(empty);
        } else {
            matches.forEach((item, index) => {
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'gv2-search-result';
                button.dataset.index = String(index);
                const icon = document.createElement('span');
                icon.className = 'gv2-search-result-icon';
                icon.textContent = item.type === 'system' ? '✦' : '◉';
                const main = document.createElement('span');
                main.className = 'gv2-search-result-main';
                const name = document.createElement('strong');
                name.textContent = item.name;
                const detail = document.createElement('small');
                detail.textContent = item.detail;
                main.append(name, detail);
                button.append(icon, main);
                button.addEventListener('click', () => this.selectSearchResult(item));
                if (item.type === 'system') {
                    button.addEventListener('focus', () => { this.focusedSystem = item.system;this.drawFrame(0); });
                    button.addEventListener('blur', () => { this.focusedSystem = null;this.drawFrame(0); });
                }
                this.searchResultsTarget.append(button);
            });
        }
        this.searchResultsTarget.hidden = false;
        this.searchStatusTarget.textContent = matches.length + ' résultat' + (matches.length === 1 ? '' : 's') + ' affiché' + (matches.length === 1 ? '' : 's');
    }

    searchKeydown(event) {
        if (event.key === 'Escape') {
            event.preventDefault();
            event.stopPropagation();
            this.hideSearchResults();
            this.searchInputTarget.focus({ preventScroll: true });
            return;
        }
        if (['ArrowDown', 'ArrowUp'].includes(event.key) && this.searchResultsTarget.hidden) this.search();
        const items = Array.from(this.searchResultsTarget.querySelectorAll('.gv2-search-result'));
        if (['ArrowDown', 'ArrowUp'].includes(event.key) && items.length) {
            event.preventDefault();
            const current = items.indexOf(document.activeElement);
            const next = current < 0 ? (event.key === 'ArrowDown' ? 0 : items.length - 1) : (current + (event.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length;
            items[next].focus();
        }
        if (event.key === 'Enter' && event.currentTarget === this.searchInputTarget) {
            event.preventDefault();
            if (items.length) items[0].click();
        }
    }

    selectSearchResult(item) {
        this.hideSearchResults();
        // La recherche reste disponible dans les vues rapprochées. Si elle
        // sélectionne ailleurs, revenir d’abord à la caméra de la galaxie.
        if (this.mode !== 'galaxy') {
            const saved = this.savedCamera;
            this.cameraAnimation = null;
            this.mode = 'galaxy';
            this.setCanvasMode('galaxy');
            if (saved) {
                this.camera = { ...saved.camera };
                this.zoom = this.targetZoom = saved.zoom;
                this.hasUserCamera = saved.userCamera;
            }
            this.savedCamera = null;
        }
        this.planetReturnView = null;
        this.previewSystem(item.system, item.type === 'system');
        if (item.type === 'planet') this.selectPlanetById(item.planet.id);
    }

    hideSearchResults() {
        this.searchResultsTarget.hidden = true;
        this.searchStatusTarget.textContent = '';
    }

    clearSearch() {
        this.searchInputTarget.value = '';
        this.hideSearchResults();
        this.searchClearTarget.hidden = true;
        this.searchClearTarget.classList.remove('is-visible');
        this.searchInputTarget.focus();
    }

    changeGalaxy() {
        this.galaxySelectTarget.form.requestSubmit();
    }

    zoomIn() {
        this.zoomAt(1.2);
    }

    zoomOut() {
        this.zoomAt(.83);
    }

    fitView() {
        if (this.mode === 'galaxy') {
            this.hasUserCamera = false;
            this.fitGalaxy();
        } else if (this.mode === 'system') {
            this.systemScale = 1;
            this.systemCamera = { x: 0, y: 0 };
        } else if (this.mode === 'planet') {
            this.planetScale = 1;
        }
        this.drawFrame(0);
    }

    centerHome() {
        const origin = this.gameMap.origin;
        if (this.mode !== 'galaxy' || !origin) return;
        const home = this.systemById.get(Number(origin.systemId));
        if (!home) {
            const url = new URL(window.location.href);
            url.search = new URLSearchParams({ galaxy: origin.galaxyId, system: origin.systemId });
            url.hash = 'ma-colonie';
            window.location.assign(url);
            return;
        }
        this.previewSystem(home, false);
        this.selectPlanetById(origin.planetId);
        this.camera = { x: home.wx, y: home.wy };
        this.zoom = this.targetZoom = Math.min(2.6, this.baseZoom * 2);
        this.hasUserCamera = true;
        this.drawFrame(0);
    }

    toggleMotion() {
        this.motionReduced = !this.motionReduced;
        this.updateMotionButton();
        this.refreshMotion();
    }

    refreshMotion() {
        if (this.motionReduced) {
            this.stopLoop();
            // Ne pas laisser une transition de caméra figée si la préférence
            // change après un clic sur Entrer ou Retour.
            const animation = this.cameraAnimation;
            if (animation) {
                this.stepCameraAnimation(animation.started + animation.duration);
                this.zoom = this.targetZoom;
            }
        } else this.startLoop();
        this.drawFrame(0);
    }

    updateMotionButton() {
        if (!this.hasMotionToggleTarget) return;
        this.motionToggleTarget.setAttribute('aria-pressed', String(this.motionReduced));
        this.motionToggleTarget.setAttribute('aria-label', this.motionReduced ? 'Animer la galaxie et les planètes' : 'Pause des animations');
        this.motionToggleTarget.title = this.motionReduced ? 'Animations réduites' : 'Réduire les animations';
        this.motionToggleTarget.classList.toggle('is-reduced', this.motionReduced);
        this.motionToggleTarget.textContent = this.motionReduced ? 'Animer' : 'Pause';
    }

    minimapPointer(event) {
        event.preventDefault();
        const rect = this.minimapCanvasTarget.getBoundingClientRect();
        const x = event.clientX - rect.left, y = event.clientY - rect.top;
        const bounds = this.systemBounds;
        const spanX = Math.max(1, bounds.maxX - bounds.minX), spanY = Math.max(1, bounds.maxY - bounds.minY);
        const scale = Math.min((rect.width - 16) / spanX, (rect.height - 16) / spanY);
        const worldX = (bounds.minX + bounds.maxX) / 2 + (x - rect.width / 2) / scale;
        const worldY = (bounds.minY + bounds.maxY) / 2 + (y - rect.height / 2) / scale;
        let nearest = null, nearestDistance = 12 / scale, placeholderDistance = Infinity;
        for (const system of this.systems) {
            const distance = Math.hypot(system.wx - worldX, system.wy - worldY);
            if (distance < nearestDistance) { nearest = system; nearestDistance = distance; }
        }
        for (const placeholder of this.decorativeSystems || []) {
            placeholderDistance = Math.min(placeholderDistance, Math.hypot(placeholder.wx - worldX, placeholder.wy - worldY));
        }
        if (nearest && nearestDistance <= placeholderDistance) {
            this.previewSystem(nearest);
            return;
        }
        this.camera.x = worldX;
        this.camera.y = worldY;
        this.hasUserCamera = true;
        this.startLoop();
    }
}

function systemGridBounds(points) {
    if (!points.length) return { minX: -2100, maxX: 2100, minY: -780, maxY: 780 };
    return {
        minX: Math.min(...points.map((point) => point.x)),
        maxX: Math.max(...points.map((point) => point.x)),
        minY: Math.min(...points.map((point) => point.y)),
        maxY: Math.max(...points.map((point) => point.y)),
    };
}

function lerpColor(from, to, amount) {
    return Math.round(from + (to - from) * amount);
}
