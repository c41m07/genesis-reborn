import { test, expect } from './support/isolated-test.mjs';
import { prepareOwnedColony, queryIsolatedSql, runIsolatedSql } from './support/game-fixtures.mjs';

test.use({ hasTouch: true, viewport: { width: 1920, height: 1080 } });

async function joinUniverse(page) {
    await page.emulateMedia({ reducedMotion: 'reduce' });
    const email = 'station-' + crypto.randomUUID().slice(0, 8) + '@example.test';
    const password = crypto.randomUUID() + '!Aa1';
    const project = process.env.BROWSER_ROUTER;

    await page.goto('/inscription');
    await page.getByLabel('Adresse email').fill(email);
    await page.getByLabel('Nom de commandant').fill(email.split('@')[0]);
    await page.getByLabel('Mot de passe (12 caractères minimum)', { exact: true }).fill(password);
    await page.getByLabel('Confirmer le mot de passe').fill(password);
    await page.getByRole('button', { name: 'Créer mon compte' }).click();
    await expect(page).toHaveURL(/connexion/);
    await page.getByLabel('Adresse email').fill(email);
    await page.getByLabel('Mot de passe', { exact: true }).fill(password);
    await page.getByRole('button', { name: /Connexion/ }).click();
    await page.locator('article.universe-card').filter({ has: page.getByRole('heading', { name: /Omega/ }) }).getByRole('button').click();
    await expect(page).toHaveURL(/planetes\/\d+$/);

    const home = Number(new URL(page.url()).pathname.split('/').pop());
    const universe = Number(queryIsolatedSql(project, "SELECT id FROM universe WHERE slug='omega-1'"));
    expect(universe).toBeGreaterThan(0);
    return {project, email, home, universe};
}

function openStations(project, universe) {
    // Deux stations publiques, chacune au centre de sa propre galaxie.
    runIsolatedSql(project, "INSERT INTO resource_market (universe_id,enabled,stock,targets,pressure,last_occurrence) VALUES ("
        + universe + ", 1, '{}', '{}', '{}', '') ON DUPLICATE KEY UPDATE enabled=1");
    runIsolatedSql(project, "INSERT IGNORE INTO galaxy (universe_id,name) VALUES (" + universe + ",'B')");
    const otherGalaxy = Number(queryIsolatedSql(project, "SELECT id FROM galaxy WHERE universe_id=" + universe + " AND name='B'"));
    runIsolatedSql(project, "INSERT IGNORE INTO solar_system (galaxy_id,coord_x,coord_y,name) VALUES (" + otherGalaxy + ",0,0,'Système de recette')");
    runIsolatedSql(project, `INSERT INTO resource_market (universe_id,station,enabled,stock,targets,pressure,last_occurrence)
        VALUES (${universe},${otherGalaxy},1,'{}','{}','{}','')`);
    return otherGalaxy;
}

async function prepareMarket(page) {
    const {project, email, home, universe} = await joinUniverse(page);
    const otherGalaxy = openStations(project, universe);
    // Départ réel, sur les stocks et les cargos de la colonie de recette.
    prepareOwnedColony(project, email);
    runIsolatedSql(project, `UPDATE resource_market SET stock='{"metal":50000,"nano":50000}', targets='{"metal":50000,"nano":50000}' WHERE universe_id=${universe}`);
    runIsolatedSql(project, `INSERT INTO fleet (player_universe_id,home_planet_id,status,mission,speed_ratio,cargo,reserved_fuel,orbit_fuel,orbit_duration_seconds,travel_seconds,dispatch_token)
        SELECT owner_id,id,'idle','idle',1,'{}',0,0,0,0,'' FROM planet WHERE id=${home} AND NOT EXISTS (SELECT id FROM fleet WHERE home_planet_id=${home} AND status='idle')`);
    runIsolatedSql(project, `INSERT INTO fleet_ship (fleet_id,slug,tier,quantity)
        SELECT id,'transport','basic',300 FROM fleet WHERE home_planet_id=${home} AND status='idle' LIMIT 1 ON DUPLICATE KEY UPDATE quantity=quantity+300`);
    return {project, email, home, universe, otherGalaxy};
}

test('Stations commerciales : afficher les deux noyaux et ouvrir la bonne Bourse', async ({page}) => {
    const {project, universe} = await joinUniverse(page);
    const marker = page.getByRole('link', { name: 'Station commerciale A:0:0 : ouvrir la Bourse' });
    const response = await page.goto('/carte-v2');
    expect(response.status()).toBe(200);
    await expect(marker).toHaveCount(0);
    expect(await page.locator('.gv2-market-legend').count()).toBe(0);

    const otherGalaxy = openStations(project, universe);
    const remote = page.getByRole('link', {name:'Station commerciale B:0:0 : ouvrir la Bourse'});
    await page.goto('/carte-v2?galaxy=0');
    await page.getByRole('button', {name:'Vue entière'}).click();
    await expect(remote).toBeVisible();
    await expect(marker).toBeVisible();
    const first = await marker.boundingBox();
    const second = await remote.boundingBox();
    expect(second.x).toBeGreaterThan(first.x + first.width);
    expect(Math.abs(first.y - second.y)).toBeLessThan(2);
    await remote.press('Enter');
    await expect(page.getByLabel('Bourse de destination')).toHaveValue(String(otherGalaxy));
    await expect(page.locator('.market-hero')).toContainText('B:0:0');
    await page.setViewportSize({width:390,height:844});
    await page.goto('/carte-v2?galaxy=' + otherGalaxy);
    await expect(remote).toBeVisible();
    await remote.tap();
    await expect(page.getByLabel('Bourse de destination')).toHaveValue(String(otherGalaxy));
    await page.setViewportSize({width:1920,height:1080});
    await page.goto('/carte-v2?galaxy=' + otherGalaxy);
    await expect(marker).toHaveCount(0);
});

test('Station commerciale : naviguer au clavier, au toucher et sans JavaScript', async ({page, browser}) => {
    const {project, home, universe} = await joinUniverse(page);
    openStations(project, universe);
    const marker = page.getByRole('link', {name:'Station commerciale A:0:0 : ouvrir la Bourse'});
    await page.goto('/carte-v2');
    await page.getByRole('button', {name: 'Vue entière'}).click();
    await expect(marker).toBeVisible();
    const map = page.locator('.galaxy-v2');
    const data = JSON.parse(await map.getAttribute('data-galaxy-v2-map-value'));
    expect(data.systems.every(system => system.number > 0)).toBe(true);
    expect(data.systems.flatMap(system => system.planets).every(planet => planet.coordinates !== 'A:0:0')).toBe(true);
    await expect(marker).toHaveAttribute('href', '/bourse?station=0&planet=' + home);
    await expect.poll(() => marker.locator('img').evaluate(image => image.complete && image.naturalWidth > 0)).toBe(true);

    // Un zoom à partir du centre de la scène ne déplace le noyau que par
    // rapport à la caméra : le repère change de position avec la projection.
    const label = marker.locator('.gv2-station-label');
    await expect(label).toBeHidden();
    await marker.hover();
    await expect(label).toBeVisible();
    await expect(label).toHaveText('Bourse');
    await page.mouse.move(0, 0);
    await expect(label).toBeHidden();
    const beforeZoom = await marker.getAttribute('style');
    await page.getByRole('button', { name: 'Zoomer', exact: true }).click();
    await expect(marker).not.toHaveAttribute('style', beforeZoom);
    await page.getByRole('button', { name: 'Vue entière' }).click();
    const known = data.systems.find(system => system.known && system.planets.some(planet => planet.ownedByCurrentPlayer));
    await page.goto('/carte-v2?system=' + known.id);
    await page.getByRole('button', { name: 'Entrer dans le système' }).click();
    await expect(marker).toBeHidden();
    await page.locator('[data-galaxy-v2-target="systemBack"]').click();
    await expect(marker).toBeVisible();

    await marker.focus();
    await expect(marker).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(page).toHaveURL(/\/bourse\?station=0&planet=\d+$/);
    const hero = page.locator('.market-hero');
    const stationArt = hero.locator('img[alt=""]');
    await expect(stationArt).toHaveAttribute('src', /art\/bourse-station\.webp$/);
    await expect.poll(() => stationArt.evaluate(img => img.naturalWidth)).toBeGreaterThan(0);
    await expect(page.getByRole('heading', { name: 'Cours et stock disponible' })).toBeVisible();

    await page.goto('/carte-v2');
    await page.getByRole('button', { name: 'Grille de repérage' }).click();
    await expect(marker).toBeVisible();
    await marker.click();
    await expect(page).toHaveURL(/\/bourse\?station=0&planet=\d+$/);

    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/carte-v2');
    await page.getByRole('button', {name: 'Vue entière'}).click();
    await expect(marker).toBeVisible();
    const target = await marker.boundingBox();
    expect(target.width).toBeGreaterThanOrEqual(44);
    expect(target.height).toBeGreaterThanOrEqual(44);
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390);
    await marker.tap();
    await expect(page).toHaveURL(/\/bourse\?station=0&planet=\d+$/);

    const plain = await browser.newContext({ javaScriptEnabled: false, storageState: await page.context().storageState() });
    try {
        const native = await plain.newPage();
        await native.goto('/carte-v2');
        await expect(native.getByRole('link', { name: 'Station commerciale A:0:0 : ouvrir la Bourse' })).toHaveCount(0);
        await native.getByRole('list', { name: 'Repères de la carte' }).getByRole('link', { name: 'Bourse A:0:0', exact: true }).click();
        await expect(native).toHaveURL(/\/bourse\?station=0&planet=\d+$/);
    } finally {
        await plain.close();
    }
});

test('Marché des joueurs : confirmer les frais, publier puis retirer une vente', async ({page}) => {
    const {project, home} = await prepareMarket(page);
    const hero = page.locator('.market-hero');
    const stationArt = hero.locator('img[alt=""]');
    await page.goto('/bourse');
    // Les frais du lot sont annoncés avant toute écriture, même sur un petit écran.
    runIsolatedSql(project, `INSERT INTO market_account (membership_id,cents,goods)
        SELECT owner_id,2000,'{"metal":100}' FROM planet WHERE id=${home}`);
    await page.getByRole('link', {name:'Marché des joueurs', exact:true}).click();
    await page.getByLabel('Quantité à mettre en vente').fill('100');
    await page.getByLabel('Prix par unité en crédits').fill('3.50');
    await page.getByRole('button', {name:'Vérifier la taxe et le produit de la vente'}).click();
    await expect(page.getByText(/Taxe à payer maintenant/)).toContainText('7,00 crédits');
    await expect(stationArt).toHaveAttribute('src', /art\/marche-joueurs\.webp$/);
    await page.waitForLoadState('load');
    await expect.poll(() => stationArt.evaluate(img => img.naturalWidth)).toBe(1536);
    for (const width of [1920, 768, 390, 320]) {
        await page.setViewportSize({width, height:900});
        await expect(stationArt).toBeVisible();
        const [title, illustration] = await Promise.all([hero.getByRole('heading').boundingBox(), stationArt.boundingBox()]);
        expect(title.x).toBeGreaterThanOrEqual(illustration.x);
        expect(title.x + title.width).toBeLessThanOrEqual(illustration.x + illustration.width);
        if (width <= 600) {
            expect(title.y).toBeGreaterThanOrEqual(illustration.y);
            expect(title.y + title.height).toBeLessThanOrEqual(illustration.y + illustration.height + 1);
        }
        expect(illustration.x + illustration.width).toBeLessThanOrEqual(width);
        await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
    }
    await page.getByRole('button', {name:'Payer la taxe et publier'}).focus();
    await page.keyboard.press('Enter');
    await expect(page.getByText(/Votre solde/)).toContainText('13,00 crédits');
    await page.getByRole('button', {name:'Retirer les invendus'}).click();
    await expect(page.getByText(/Votre solde/)).toContainText('13,00 crédits');
    await page.getByRole('link', {name:'Comptoir de la station'}).click();
});

test('Cours de la station : consulter l’historique sur ordinateur et mobile', async ({page, browser}) => {
    const {project, universe, email} = await prepareMarket(page);
    runIsolatedSql(project, `INSERT INTO admin_audit_log (action,target_type,target_id,created_at,details)
        VALUES ('market_settings','universe',${universe},UTC_TIMESTAMP() - INTERVAL 31 DAY,
                '{"enabled":true,"targets":{"metal":25000,"nano":100000}}')`);
    runIsolatedSql(project, `INSERT INTO market_player_sale (universe_id,resource,quantity,unit_cents,sold_at)
        VALUES (${universe},'metal',30,350,UTC_TIMESTAMP()),(${universe},'metal',10,150,UTC_TIMESTAMP()),
               (${universe},'metal',1,500,UTC_TIMESTAMP() - INTERVAL 10 DAY)`);
    const withoutScripts = await browser.newContext({ javaScriptEnabled: false, storageState: await page.context().storageState() });
    try {
        const native = await withoutScripts.newPage();
        await native.goto('/bourse?operation=deposit');
        await expect(native.locator('.market-series')).toHaveCount(0);
        await native.locator('.market-history > summary').click();
        await native.getByRole('link', {name:'Afficher les cours détaillés'}).click();
        await native.getByRole('radio', {name:'30 jours'}).check();
        await expect(native.locator('.market-chart:visible')).toHaveAttribute('data-days', '30');
        await native.getByRole('spinbutton', {name:/Basique/}).fill('1');
        await native.getByLabel('Quantité du lot').fill('100');
        await native.getByRole('button', {name:'Calculer le devis'}).click();
        await expect(native.getByRole('heading', {name:'Déposer à la station'})).toBeVisible();
        await native.getByRole('button', {name:'Modifier l’échange'}).click();
        await expect(native.getByLabel('Quantité du lot')).toHaveValue('100');
    } finally {
        await withoutScripts.close();
    }
    const table = page.getByRole('group', { name: 'Composez votre convoi', exact: true }).getByRole('table', { name: /Transport/ });
    const basic = table.getByRole('spinbutton', { name: /Basique/ });
    for (const theme of ['light', 'dark']) {
        runIsolatedSql(project, `UPDATE player SET preferences=JSON_SET(CASE WHEN JSON_TYPE(preferences)='OBJECT' THEN preferences ELSE JSON_OBJECT() END,'$.theme','${theme}') WHERE email='${email}'`);
        await page.goto('/bourse?operation=barter');
        await expect(page.locator('body')).toHaveAttribute('data-theme', theme);
        const history = page.locator('details.market-history');
        await expect(history).not.toHaveAttribute('open', '');
        await expect(history.locator('.market-series')).toHaveCount(0);
        let releaseHistory;
        let requestedHistory;
        const requested = new Promise(resolve => { requestedHistory = resolve; });
        const release = new Promise(resolve => { releaseHistory = resolve; });
        await page.route(/historique=1/, async route => {
            requestedHistory();
            await release;
            await route.continue().catch(() => {});
        }, {times: 1});
        await history.locator('summary').first().press('Enter');
        await requested;
        await history.locator('summary').first().press('Enter');
        await expect(history).not.toHaveAttribute('open', '');
        releaseHistory();
        await expect(history.locator('.market-series')).toHaveCount(0);
        await history.locator('summary').first().press('Enter');
        const week = history.getByRole('radio', {name:'7 jours'});
        await expect(week).toBeChecked();
        await expect(page.locator('.market-trend[data-direction="1"] strong')).toHaveText('↗');
        await expect(page.locator('.market-trend[data-direction="-1"] strong')).toHaveText('↘');
        await expect(page.locator('.market-trend[data-direction="0"] strong').first()).toHaveText('=');
        for (const width of [1920, 768, 390, 320]) {
            await page.setViewportSize({width, height: 900});
            await expect(table).toBeVisible();
            await basic.fill('1');
            await week.focus();
            await page.keyboard.press('ArrowRight');
            const chart = history.locator('figure:visible');
            await expect(chart).toHaveAttribute('data-days', '30');
            await expect(chart.locator('.market-line-players circle')).toHaveCount(2);
            const values = history.locator('details:visible');
            await values.locator('summary').click();
            await expect(values.locator('tbody tr:visible')).toHaveCount(30);
            await expect(values.locator('tbody tr:visible').first()).toContainText('3,0000');
            await week.check();
            await expect(values.locator('tbody tr:visible')).toHaveCount(7);
            await expect(chart.locator('.market-line-players circle')).toHaveCount(1);
            await values.locator('summary').click();
            const resource = history.getByRole('combobox', {name:'Ressource'});
            await resource.selectOption('nano');
            await expect(chart).toContainText('Aucune vente entre joueurs enregistrée');
            await expect(basic).toHaveValue('1');
            await resource.selectOption('metal');
            await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
        }
    }
});

test('Convoi commercial : lancer les cargos et suivre leur route entre deux galaxies', async ({page}) => {
    const {project, home, universe, otherGalaxy} = await prepareMarket(page);
    const marker = page.getByRole('link', { name: 'Station commerciale A:0:0 : ouvrir la Bourse' });
    const remote = page.getByRole('link', {name:'Station commerciale B:0:0 : ouvrir la Bourse'});
    const map = page.locator('.galaxy-v2');
    const table = page.getByRole('group', { name: 'Composez votre convoi', exact: true }).getByRole('table', { name: /Transport/ });
    const recap = page.getByRole('complementary', { name: 'Récapitulatif du convoi' });
    const basic = table.getByRole('spinbutton', { name: /Basique/ });
    await page.setViewportSize({width:320, height:900});
    await page.goto('/bourse?operation=barter');
    await basic.fill('0');
    await page.getByRole('button', {name:'Choisir la mission'}).click();
    await expect(page.getByText('Sélectionnez au moins un cargo disponible.')).toBeVisible();
    await basic.fill('291');
    await expect(recap.getByText('291', {exact:true})).toBeVisible();
    await table.getByRole('button', {name:/Max.*Basique/}).click();
    await expect(basic).toHaveValue(await basic.getAttribute('max'));
    const estimation = page.waitForResponse(r => new URL(r.url()).pathname === '/bourse' && r.request().method() === 'POST');
    await basic.fill('1');
    const preview = await estimation;
    expect(preview.status()).toBe(200);
    await expect(recap.locator('[data-market-wizard-target="fuel"]')).toHaveText(/\d.* H/);
    for (const target of ['arrival', 'returnTime']) {
        await expect(recap.locator('[data-market-wizard-target="'+target+'"]')).toHaveText(/\d{2}\/\d{2}.*\d{2}:\d{2}/);
    }
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(320);
    await basic.press('Enter');
    await expect(page.getByRole('button', {name:'Vérifier la destination'})).toBeVisible();
    await page.getByLabel('Opération').selectOption('deposit');
    await expect(recap).toContainText('Déposer à la station');
    await expect(page.getByLabel('Ressource à recevoir en troc')).toBeHidden();
    await page.getByLabel('Opération').selectOption('barter');
    await page.getByLabel('Ressource à recevoir en troc').selectOption('nano');
    await page.getByLabel('Quantité du lot').fill('100');
    await expect(recap.getByRole('status')).toContainText(/À recevoir.*Nano/);
    await page.getByRole('button', {name:'Vérifier la destination'}).click();
    await expect(page.getByText('Destination du convoi', {exact:true})).toBeFocused();
    await page.getByRole('button', {name:'Modifier la mission'}).click();
    await expect(page.getByLabel('Quantité du lot')).toHaveValue('100');
    await page.getByRole('button', {name:'Vérifier la destination'}).click();
    await page.getByRole('button', { name: 'Calculer le devis' }).click();
    await page.getByRole('button', { name: 'Confirmer et lancer les cargos' }).click();
    await expect(page.locator('.market-trip')).toContainText('Vers la station');
    const remaining = page.locator('.market-trip [data-countdown-target="time"]');
    await expect(remaining).toHaveText(/\d+h \d+m \d+s/);
    const initial = await remaining.innerText();
    await expect(remaining).not.toHaveText(initial);
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(320);
    for (const route of ['/flottes', '/planetes/' + home]) {
        await page.goto(route);
        const panel = page.locator('[data-live-region="active-flights"]');
        await expect(panel.locator('[data-market-trade]')).toContainText('Bourse · A:0:0');
        await expect(panel.locator('h2 .badge')).toHaveText('1');
    }
    // Observer un tracé du convoi sur le vrai canvas, même quand les animations sont réduites.
    await page.addInitScript(() => {
        const stroke = CanvasRenderingContext2D.prototype.stroke;
        CanvasRenderingContext2D.prototype.stroke = function (...args) {
            if (this.strokeStyle === '#ffd37827' || (typeof this.strokeStyle === 'string' && this.strokeStyle.startsWith('rgba(255, 211, 120,'))) this.canvas.dataset.marketRouteDrawn = 'true';
            return stroke.apply(this, args);
        };
    });
    runIsolatedSql(project, 'UPDATE resource_market SET enabled=0 WHERE universe_id=' + universe);
    await page.goto('/carte-v2');
    await expect(marker).toHaveCount(0);
    await expect(page.locator('.gv2-flight-entry[data-market-trade]')).toContainText('Aller');
    await expect(map.locator('canvas[data-market-route-drawn]')).toHaveCount(1);
    await page.locator('.gv2-flight-entry[data-market-trade] a').click();
    await expect(page.locator('.market-trip:target')).toContainText('Vers la station');

    // Sur la même carte, un convoi distant rejoint les deux noyaux dans l’ordre.
    runIsolatedSql(project, `UPDATE market_trade SET station=${otherGalaxy},leg_seconds=5400,
        due_at=departed_at + INTERVAL 5400 SECOND WHERE origin_id=${home} AND status='outbound'`);
    runIsolatedSql(project, 'UPDATE resource_market SET enabled=1 WHERE universe_id=' + universe);
    await page.addInitScript(() => {
        const proto = CanvasRenderingContext2D.prototype;
        const lineTo = proto.lineTo;
        const moveTo = proto.moveTo;
        proto.moveTo = function (x, y) {
            this.testMove = [x, y];
            return moveTo.call(this, x, y);
        };
        proto.lineTo = function (x, y) {
            if (this.canvas.classList.contains('gv2-canvas--galaxy') && this.getLineDash().join(',') === '2,5'
                && this.strokeStyle.startsWith('rgba(255, 211, 120,')) {
                window.marketSegments = [...(window.marketSegments || []).slice(-1), [this.testMove, [x, y]]];
            }
            return lineTo.call(this, x, y);
        };
    });
    for (const width of [1440, 390]) {
        await page.setViewportSize({width, height:900});
        await page.goto('/carte-v2?galaxy=0');
        await page.getByRole('button', {name:'Vue entière'}).press('Enter');
        await expect.poll(() => page.evaluate(() => {
            const segments = window.marketSegments;
            if (segments?.length !== 2) return false;
            const [[colony, gate], [entry, exit]] = segments;
            const matchesStation = (point, label) => {
                const station = document.querySelector(`.gv2-station--market[aria-label*="${label}"]`);
                return station && !station.hidden && ['x', 'y'].every((axis, i) =>
                    Math.abs(parseFloat(station.style.getPropertyValue('--station-' + axis)) - point[i]) < 0.1);
            };
            return Math.hypot(colony[0] - gate[0], colony[1] - gate[1]) > 1
                && matchesStation(gate, 'A:0:0') && matchesStation(entry, 'A:0:0') && matchesStation(exit, 'B:0:0');
        })).toBe(true);
    }
    await page.goto('/carte-v2?galaxy=' + otherGalaxy);
    await expect(remote).toBeVisible();
    await expect(page.locator('.gv2-flight-entry[data-market-trade]')).toContainText('Bourse · B:0:0');
    await expect(map.locator('canvas[data-market-route-drawn]')).toHaveCount(0);
});

test('Le devis distant affiche les deux traversées et fige leur durée au départ', async ({page}) => {
    const {project, home, universe, otherGalaxy} = await prepareMarket(page);
    runIsolatedSql(project, `
        UPDATE universe SET game_settings=JSON_MERGE_PATCH(COALESCE(game_settings,'{}'),'{"features":{"intergalactic_navigation":true}}') WHERE id=${universe};
        INSERT INTO player_technology(player_universe_id,slug,tier,level)
          SELECT owner_id,'intergalactic_navigation','basic',3 FROM planet WHERE id=${home};
    `);
    await page.goto('/bourse?station='+otherGalaxy+'&operation=deposit');
    const basic = page.getByRole('spinbutton',{name:/Basique/});
    await basic.fill('1');
    await page.getByRole('button',{name:'Choisir la mission'}).click();
    await page.getByLabel('Quantité du lot').fill('100');
    await page.getByRole('button',{name:'Vérifier la destination'}).click();
    await page.getByRole('button',{name:'Calculer le devis'}).click();
    const seconds = 1800 + Math.ceil(2000 * 0.5625 / 515 * 3600);
    const duration = Math.floor(seconds/3600)+' h '+Math.floor(seconds%3600/60)+' min '+seconds%60+' s';
    await expect(page.locator('.market-data').getByText(duration,{exact:true})).toBeVisible();
    const expires = Number(await page.locator('[data-quote-expires]').getAttribute('data-quote-expires'));
    const arrival = Date.parse(await page.locator('[data-convoy-arrival] time').getAttribute('datetime'))/1000;
    const eta = Date.parse(await page.locator('[data-convoy-return] time').getAttribute('datetime'))/1000;
    expect(eta - arrival).toBe(seconds);
    expect(arrival).toBeGreaterThan(expires);
    expect(eta - (expires - 120)).toBeGreaterThanOrEqual(2 * seconds);
    expect(eta - (expires - 120)).toBeLessThan(2 * seconds + 15);
    await page.getByRole('button',{name:'Confirmer et lancer les cargos'}).click();
    await expect(page.locator('.market-trip')).toContainText('Vers la station');
    expect(Number(queryIsolatedSql(project,`SELECT leg_seconds FROM market_trade WHERE origin_id=${home} AND station=${otherGalaxy}`))).toBe(seconds);
});
