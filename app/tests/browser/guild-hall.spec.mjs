import { test, expect } from './support/isolated-test.mjs';
import { queryIsolatedSql, runIsolatedSql } from './support/game-fixtures.mjs';

async function register(page, key) {
    const email = 'fixture-hall-' + key + '@example.test';
    const password = crypto.randomUUID() + 'Aa!';
    await page.goto('/inscription');
    await page.getByLabel('Adresse email').fill(email);
    await page.getByLabel('Nom de commandant').fill('Hall-' + key);
    await page.getByLabel('Mot de passe (12 caractères minimum)', { exact: true }).fill(password);
    await page.getByLabel('Confirmer le mot de passe').fill(password);
    await page.getByRole('button', { name: 'Créer mon compte' }).click();
    await expect(page).toHaveURL(/connexion/);
    await page.getByLabel('Adresse email').fill(email);
    await page.getByLabel('Mot de passe', { exact: true }).fill(password);
    await page.getByRole('button', { name: /Connexion/ }).click();
    await page.locator('.universe-card').filter({ has: page.getByRole('heading', { name: /Omega/ }) }).getByRole('button').click();
    await expect(page).toHaveURL(/planetes\/\d+$/);
}

test('Pilote Hall : don natif, confirmation du commandant et présentation depuis Galaxie', async ({ page, browser, baseURL }, testInfo) => {
    test.skip(process.env.GUILD_HALL_BROWSER_FIXTURE !== '1', 'Seuil positif réservé au pilote isolé.');
    const key = crypto.randomUUID().slice(0, 8);
    await page.addInitScript(() => {
        const arc = CanvasRenderingContext2D.prototype.arc;
        const fillText = CanvasRenderingContext2D.prototype.fillText;
        const locations = new WeakMap();
        window.hallPoints = {};
        CanvasRenderingContext2D.prototype.arc = function (x, y, ...rest) {
            locations.set(this, { x, y });
            return arc.call(this, x, y, ...rest);
        };
        CanvasRenderingContext2D.prototype.fillText = function (text, ...rest) {
            if (this.canvas.classList.contains('gv2-canvas--galaxy') && /^[^:]+:\d+$/.test(text)) {
                window.hallPoints[text] = locations.get(this);
            }
            return fillText.call(this, text, ...rest);
        };
    });
    await register(page, key);
    const colony = Number(new URL(page.url()).pathname.split('/').pop());
    const system = Number(queryIsolatedSql(process.env.BROWSER_ROUTER, 'SELECT solar_system_id FROM planet WHERE id=' + colony));
    const galaxy = Number(queryIsolatedSql(process.env.BROWSER_ROUTER, 'SELECT galaxy_id FROM solar_system WHERE id=' + system));
    await page.goto('/guildes/creer');
    await page.getByLabel('Nom de votre nouvelle guilde').fill('Guilde hall ' + key);
    await page.getByLabel('Tag de la guilde', { exact: true }).fill('HAL');
    await page.getByRole('button', { name: 'Fonder une guilde' }).click();
    await expect(page.getByRole('heading', { name: 'Guilde hall ' + key })).toBeVisible();
    const project = process.env.BROWSER_ROUTER;
    const guild = Number(queryIsolatedSql(project, 'SELECT g.id FROM guild g JOIN planet p ON p.owner_id=g.leader_id WHERE p.id=' + colony));
    expect(guild).toBeGreaterThan(0);

    const native = await browser.newContext({ baseURL, javaScriptEnabled: false, viewport: { width: 390, height: 844 }, storageState: await page.context().storageState() });
    try {
        const screen = await native.newPage();
        await screen.goto('/guildes');
        const hallShortcut = screen.getByRole('region', { name: 'Hall de guilde' });
        await expect(hallShortcut.getByText('En financement')).toBeVisible();
        await hallShortcut.getByRole('link', { name: /Ouvrir le Hall/ }).press('Enter');
        await expect(screen).toHaveURL(/\/guildes\/hall$/);
        const resourceFields = screen.locator('.hall-resource-fields input');
        expect(await resourceFields.evaluateAll(inputs => inputs.map(input => input.id)))
            .toEqual(['hall-metal', 'hall-nano', 'hall-hydrogen', 'hall-antimatter']);
        await screen.getByLabel('Colonie qui finance le don').focus();
        for (const field of await resourceFields.all()) {
            await screen.keyboard.press('Tab');
            await expect(field).toBeFocused();
        }
        const progress = screen.getByRole('progressbar', { name: 'Progression de la construction' });
        const quorum = screen.getByRole('progressbar', { name: 'Donateurs qualifiés' });
        await expect(screen.getByRole('region', { name: 'Placer le Hall' })).toHaveCount(0);
        await expect(progress).toHaveAttribute('value', '0');
        await expect(quorum).toHaveAttribute('value', '0');
        const fundingNotice = screen.locator('.guild-hall-funding-notice');
        await expect(fundingNotice).toContainText('Le placement n’est pas encore disponible');
        await expect(fundingNotice).toContainText('Le nombre minimal de donateurs qualifiés n’est pas encore atteint.');
        await expect(screen.locator('[aria-labelledby="hall-donation-title"]')).toContainText('Les dons sont prélevés sur la colonie choisie.');
        await expect(screen.getByRole('link', { name: 'Hall de guilde' })).toHaveAttribute('aria-current', 'page');
        const proofUrl = screen.url();
        async function capturePlacement(state) {
            for (const theme of ['dark', 'light']) {
                runIsolatedSql(project, "UPDATE player SET preferences=JSON_SET(IF(JSON_TYPE(preferences)='OBJECT',preferences,JSON_OBJECT()),'$.theme','" + theme + "','$.firstStepsGuide',false) WHERE email='fixture-hall-" + key + "@example.test'");
                for (const [width, height] of [[1920, 1080], [390, 844]]) {
                    await page.setViewportSize({ width, height });
                    await page.goto(proofUrl);
                    await expect(page.locator('body')).toHaveAttribute('data-theme', theme);
                    const target = page.getByRole('heading', { name: state === 'pret' ? 'Placer le Hall' : 'Station de Guilde hall ' + key, exact: true });
                    await expect(target).toBeVisible();
                    await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
                    if (width === 390) await target.scrollIntoViewIfNeeded();
                    await page.screenshot({ path: testInfo.outputPath('S19-' + state + '-' + theme + '-' + width + '.png'), animations: 'disabled' });
                    if (state === 'pret') {
                        const label = page.locator('.guild-hall-confirm');
                        const checkbox = label.getByRole('checkbox', { name: 'Je confirme l’emplacement de mon Hall.' });
                        const caption = label.getByText('Je confirme l’emplacement de mon Hall.', { exact: true });
                        const [hitArea, box, text] = await Promise.all([label.boundingBox(), checkbox.boundingBox(), caption.boundingBox()]);
                        expect(hitArea.height).toBeGreaterThanOrEqual(44);
                        expect(box.width).toBeGreaterThanOrEqual(16);
                        expect(box.width).toBeLessThanOrEqual(24);
                        expect(box.height).toBeLessThanOrEqual(24);
                        expect(text.x - (box.x + box.width)).toBeGreaterThan(0);
                        expect(text.x - (box.x + box.width)).toBeLessThanOrEqual(20);
                        expect(Math.abs((box.y + box.height / 2) - (text.y + text.height / 2))).toBeLessThanOrEqual(2);
                        await expect(checkbox).not.toBeChecked();
                        await checkbox.press('Space');
                        await expect(checkbox).toBeFocused();
                        await expect(checkbox).toBeChecked();
                        await expect(checkbox).toHaveCSS('outline-style', 'solid');
                        await caption.click();
                        await expect(checkbox).not.toBeChecked();
                    }
                }
            }
        }
        for (const theme of ['dark','light']) {
            runIsolatedSql(project, "UPDATE player SET preferences=JSON_SET(IF(JSON_TYPE(preferences)='OBJECT',preferences,JSON_OBJECT()),'$.theme','" + theme + "','$.firstStepsGuide',false) WHERE email='fixture-hall-" + key + "@example.test'");
            for (const [width,height] of [[1920,1080],[390,844]]) {
                await page.setViewportSize({ width, height });
                await page.goto(proofUrl);
                await expect(page.locator('body')).toHaveAttribute('data-theme', theme);
                await expect(page.locator('.guild-hall-funding-notice')).toBeVisible();
                const panels = page.locator('.guild-project-detail > section');
                const main = await panels.first().boundingBox();
                const donation = await panels.last().boundingBox();
                if (width === 1920) expect(donation.x).toBeGreaterThanOrEqual(main.x + main.width);
                else expect(donation.y).toBeGreaterThanOrEqual(main.y + main.height);
                await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
                if (width === 390) await page.locator('.guild-hall-funding-notice').scrollIntoViewIfNeeded();
                await page.screenshot({ path: testInfo.outputPath('S11-' + theme + '-' + width + '.png'), animations: 'disabled' });
            }
        }
        const hydrogen = screen.getByLabel('Hydrogène', { exact: true });
        await expect(hydrogen).toHaveAttribute('max', '22');
        await hydrogen.fill('22');
        await screen.getByRole('button', { name: 'Donner ces ressources' }).click();
        await expect(progress).toHaveAttribute('value', '22');
        await expect(quorum).toHaveAttribute('value', '1');
        await expect(fundingNotice).toContainText('10 unités de force à financer');
        await expect(screen.getByRole('button', { name: 'Donner ces ressources' })).toHaveCount(0);
        await expect(screen.getByText('La force restante est réservée aux autres donateurs.', { exact: false })).toBeVisible();
        await expect(screen.getByText('Votre minimum personnel est atteint.', { exact: false })).toBeVisible();
        await expect(screen.getByRole('button', { name: 'Installer le Hall' })).toHaveCount(0);

        // Les deux inscriptions sont isolées ; la fixture ne préfinance aucun don.
        let successor;
        for (const peerKey of [key + 'a', key + 'b']) {
            const peerContext = await browser.newContext({ baseURL });
            try {
                const peer = await peerContext.newPage();
                await register(peer, peerKey);
                const planet = Number(new URL(peer.url()).pathname.split('/').pop());
                runIsolatedSql(project, 'INSERT INTO guild_member (guild_id,player_universe_id) SELECT ' + guild + ', owner_id FROM planet WHERE id=' + planet);
                successor = Number(queryIsolatedSql(project, 'SELECT owner_id FROM planet WHERE id=' + planet));
                await peer.goto('/guildes/hall');
                await expect(peer.getByText(/Il vous manque 5 points/)).toBeVisible();
                await expect(peer.getByText(/utiliser une part réservée : de 5 à 5 points/)).toBeVisible();
                await peer.getByLabel('Hydrogène', { exact: true }).fill('5');
                await peer.getByRole('button', { name: 'Donner ces ressources' }).click();
                await expect(peer.getByText(/Votre minimum personnel est atteint/)).toBeVisible();
                await expect(peer.getByRole('region', { name: 'Placer le Hall' })).toHaveCount(0);
                await expect(peer.getByRole('button', { name: 'Installer le Hall' })).toHaveCount(0);
            } finally {
                await peerContext.close();
            }
        }
        await screen.reload();
        await expect(progress).toHaveAttribute('value', '32');
        await expect(quorum).toHaveAttribute('value', '3');
        await expect(fundingNotice).toHaveCount(0);
        await expect(screen.getByRole('button', { name: 'Donner ces ressources' })).toHaveCount(0);
        const placement = screen.getByRole('region', { name: 'Placer le Hall' });
        await expect(screen.locator('.guild-project-detail > section').first()).toHaveAttribute('aria-labelledby', 'hall-placement-title');
        await expect(screen.locator('#hall-station-title')).toHaveCount(0);
        await expect(placement.getByLabel('Je confirme l’emplacement de mon Hall.')).toHaveAttribute('required', '');
        await capturePlacement('pret');
        await screen.getByLabel('Système à revendiquer').selectOption(String(system));
        await screen.getByLabel('Je confirme l’emplacement de mon Hall.').check();
        // Un formulaire encore ouvert doit respecter un changement de commandement.
        const commander = Number(queryIsolatedSql(project, 'SELECT leader_id FROM guild WHERE id=' + guild));
        runIsolatedSql(project, 'UPDATE guild SET leader_id=' + successor + ' WHERE id=' + guild);
        try {
            await screen.getByRole('button', { name: 'Installer le Hall' }).click();
            await expect(screen.getByText('Seul le commandant actuel peut installer le Hall.')).toBeVisible();
            await expect(screen.getByRole('region', { name: 'Placer le Hall' })).toHaveCount(0);
        } finally {
            runIsolatedSql(project, 'UPDATE guild SET leader_id=' + commander + ' WHERE id=' + guild);
        }
        await screen.reload();
        await screen.getByLabel('Système à revendiquer').selectOption(String(system));
        await screen.getByLabel('Je confirme l’emplacement de mon Hall.').check();
        await screen.getByRole('button', { name: 'Installer le Hall' }).click();
        const installed = screen.getByRole('region', { name: 'Station de Guilde hall ' + key });
        await expect(installed.getByText('Hall installé', { exact: true })).toBeVisible();
        await expect(installed.getByText(/Position 0/)).toBeVisible();
        await expect(screen.getByRole('region', { name: 'Installation terminée' })).toContainText('Les dons de construction sont clos.');
        await expect(screen.getByRole('region', { name: 'Opérations du Hall' })).toContainText('Aucun de vos convois');
        const directory = screen.getByRole('region', { name: 'Installations du Hall' });
        await expect(directory).toBeVisible();
        const atelier = directory.getByRole('link', { name: 'Consulter : Atelier d’assemblage' });
        await atelier.press('Enter');
        await expect(screen).toHaveURL(/\/guildes\/hall\/installations\/atelier$/);
        await expect(screen.getByRole('heading', { name: 'Atelier d’assemblage', level: 1 })).toBeVisible();
        await screen.getByRole('link', { name: '← Installations du Hall' }).press('Enter');
        const deposit = screen.getByRole('link', { name: 'Préparer un dépôt' });
        await deposit.press('Enter');
        await expect(screen).toHaveURL(/\/guildes\/hall\/installations\/depot$/);
        await expect(screen.getByRole('heading', { name: 'Dépôt de ressources', level: 1 })).toBeVisible();
        await screen.getByRole('link', { name: '← Installations du Hall' }).press('Enter');
        await expect(screen.getByRole('region', { name: 'Placer le Hall' })).toHaveCount(0);
        await expect(screen.getByRole('button', { name: 'Installer le Hall' })).toHaveCount(0);
        await expect(screen.getByRole('button', { name: 'Donner ces ressources' })).toHaveCount(0);
        await capturePlacement('installe');
        await screen.goto('/guildes');
        await expect(hallShortcut.getByText(/Installé · .* · Position 0/)).toBeVisible();
        await hallShortcut.getByRole('link', { name: /Ouvrir le Hall/ }).click();
        await installed.getByRole('link', { name: 'Voir le système dans Galaxie' }).press('Enter');
        await expect(screen).toHaveURL(/\/carte-v2\?/);
        await screen.goto('/carte?galaxy=' + galaxy + '&system=' + system);
        await expect(screen.locator('[data-system-guild-hall]')).toContainText('Hall de guilde · [HAL]');
    } finally {
        await native.close();
    }

    await page.setViewportSize({ width: 1440, height: 900 });
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await page.goto('/carte-v2?galaxy=' + galaxy + '&system=' + system);
    const shell = page.locator('.galaxy-v2');
    const map = JSON.parse(await shell.getAttribute('data-galaxy-v2-map-value'));
    const site = map.systems.find(row => row.id === system);
    expect(site.hall).toEqual({ position: 0, tag: 'HAL', profileUrl: '/guildes/' + guild });
    const search = page.getByRole('searchbox', { name: 'Rechercher un système ou une planète connue' });
    await search.fill(site.name);
    await page.locator('.gv2-search-results button').filter({ hasText: site.name }).first().focus();
    const code = '[HAL] ' + site.galaxy + ':' + site.number;
    await expect.poll(() => page.evaluate(key => Boolean(window.hallPoints[key]), code)).toBe(true);
    const point = await page.evaluate(key => window.hallPoints[key], code);
    await search.fill('');
    const canvas = page.locator('.gv2-canvas--galaxy');
    await canvas.scrollIntoViewIfNeeded();
    const bounds = await canvas.boundingBox();
    await page.mouse.move(bounds.x + point.x, bounds.y + point.y);
    await expect(page.locator('.gv2-tooltip-coordinates')).toHaveText(code);
    await expect(page.getByRole('complementary', { name: 'Informations sur le système sélectionné' }).locator('[data-system-guild-hall]')).toContainText('[HAL]');
    await page.getByRole('button', { name: 'Entrer dans le système' }).click();
    await expect(shell).toHaveAttribute('data-view', 'system');
    const station = page.getByRole('link', { name: 'Hall de guilde [HAL]', exact: true });
    await expect(station).toBeVisible();
    await expect.poll(() => station.locator('img').evaluate(image => image.naturalWidth)).toBe(192);
    await expect(page.getByRole('link', { name: /Station pirate/ })).toHaveCount(0);
    const label = station.locator('.gv2-station-label');
    await expect(label).toBeHidden();
    await station.hover();
    await expect(label).toBeVisible();
    await expect(label).toHaveText('Hall de guilde [HAL]');
    await page.mouse.move(0, 0);
    await expect(label).toBeHidden();
    await station.press('Tab');
    await page.keyboard.press('Shift+Tab');
    await expect(station).toBeFocused();
    await expect(label).toBeVisible();
    await expect(label).toHaveText('Hall de guilde [HAL]');
    await station.press('Enter');
    await expect(page).toHaveURL(new RegExp('/guildes/' + guild + '$'));
});

test('Hall installé : chaque membre peut régler son partage de production au clavier', async ({page}) => {
    test.skip(process.env.GUILD_HALL_BROWSER_FIXTURE !== '1', 'Hall installé requis.');
    const project = process.env.BROWSER_ROUTER;
    const key = crypto.randomUUID().slice(0, 8);
    await register(page, key);
    const colony = Number(new URL(page.url()).pathname.split('/').pop());
    await page.goto('/guildes/creer');
    await page.getByLabel('Nom de votre nouvelle guilde').fill('Partage ' + key);
    await page.getByLabel('Tag de la guilde', {exact:true}).fill('SHR');
    await page.getByRole('button', {name:'Fonder une guilde'}).click();
    runIsolatedSql(project, `INSERT INTO guild_hall (guild_id,solar_system_id,required_strength,required_donors,minimum_donor_strength,strength,revision,started_at,placed_at)
        SELECT g.id,p.solar_system_id,32,1,1,32,1,UTC_TIMESTAMP(),UTC_TIMESTAMP() FROM planet p JOIN guild g ON g.leader_id=p.owner_id WHERE p.id=${colony}
        ON DUPLICATE KEY UPDATE solar_system_id=VALUES(solar_system_id),placed_at=UTC_TIMESTAMP()`);
    await page.goto('/guildes/hall');
    const sharing = page.getByRole('switch', {name:'Partager ma production avec le Hall'});
    await expect(sharing).toHaveAccessibleDescription('');
    for (const [width, checked] of [[1440, true], [390, false]]) {
        await page.setViewportSize({width, height:900});
        await expect(sharing).toHaveAttribute('aria-checked', String(checked));
        await sharing.press('Space');
        await expect(sharing).toHaveAttribute('aria-checked', String(!checked));
        await page.reload();
        await expect(sharing).toHaveAttribute('aria-checked', String(!checked));
    }
});

test('Dock du Hall : sélection mixte et rang cible sur ordinateur et mobile', async ({page}) => {
    test.skip(process.env.GUILD_HALL_BROWSER_FIXTURE !== '1', 'Barème du Dock requis dans la pile isolée.');
    const project = process.env.BROWSER_ROUTER;
    const key = crypto.randomUUID().slice(0, 8);
    await register(page, key);
    const colony = Number(new URL(page.url()).pathname.split('/').pop());
    const member = Number(queryIsolatedSql(project, 'SELECT owner_id FROM planet WHERE id=' + colony));
    await page.goto('/guildes/creer');
    await page.getByLabel('Nom de votre nouvelle guilde').fill('Chantier ' + key);
    await page.getByLabel('Tag de la guilde', {exact:true}).fill('DCK');
    await page.getByRole('button', {name:'Fonder une guilde'}).click();
    const guild = Number(queryIsolatedSql(project, 'SELECT id FROM guild WHERE leader_id=' + member));
    runIsolatedSql(project, `INSERT INTO guild_hall (guild_id,solar_system_id,required_strength,required_donors,minimum_donor_strength,strength,revision,started_at,placed_at)
        SELECT ${guild},solar_system_id,32,1,1,32,1,UTC_TIMESTAMP(),UTC_TIMESTAMP() FROM planet WHERE id=${colony}
        ON DUPLICATE KEY UPDATE solar_system_id=VALUES(solar_system_id),placed_at=UTC_TIMESTAMP();
        INSERT INTO guild_hall_building (hall_id,slug,level) SELECT id,'dock',1 FROM guild_hall WHERE guild_id=${guild};
        INSERT INTO planet_building (planet_id,slug,tier,level) VALUES (${colony},'shipyard','intermediate',10),(${colony},'shipyard','superior',10)
            ON DUPLICATE KEY UPDATE level=10;
        UPDATE planet_resource SET current_stock=150000,last_updated_at=UTC_TIMESTAMP() WHERE planet_id=${colony};
        INSERT INTO fleet (player_universe_id,home_planet_id,status,mission,speed_ratio,cargo,reserved_fuel,orbit_fuel,orbit_duration_seconds,travel_seconds,dispatch_token)
            SELECT ${member},${colony},'idle','idle',1,'{}',0,0,0,0,'' WHERE NOT EXISTS (SELECT id FROM fleet WHERE home_planet_id=${colony} AND status='idle');`);
    const fleet = Number(queryIsolatedSql(project, "SELECT id FROM fleet WHERE status='idle' AND home_planet_id=" + colony + ' LIMIT 1'));
    runIsolatedSql(project, `INSERT INTO fleet_ship (fleet_id,slug,tier,quantity) VALUES (${fleet},'fighter','basic',291),(${fleet},'probe','intermediate',2)
        ON DUPLICATE KEY UPDATE quantity=VALUES(quantity)`);
    await page.goto('/guildes/hall/installations/dock?dock_origin=' + colony);
    const fighter = page.locator('[name="ships[fighter][basic]"]');
    const probe = page.locator('[name="ships[probe][intermediate]"]');
    for (const width of [1920,390]) {
        await page.setViewportSize({width,height:900});
        await expect(fighter).toBeVisible();
        await fighter.fill('291');
        await fighter.locator('..').getByRole('button', {name:/Max/}).click();
        await expect(fighter).toHaveValue('291');
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
    }
    await fighter.fill('1');
    await probe.fill('2');
    await page.getByLabel('Rang cible').selectOption('superior');
    await page.getByRole('button', {name:'Comparer les coûts et les durées'}).press('Enter');
    await expect(page.getByRole('heading', {name:'Total à débiter'})).toBeVisible();
    await expect(page.locator('#hall-dock').locator('..')).toContainText('Basique → Supérieur');
    await expect(page.locator('#hall-dock').locator('..')).toContainText('Intermédiaire → Supérieur');
    await page.getByRole('button', {name:'Confirmer et moderniser'}).click();
    expect(Number(queryIsolatedSql(project, `SELECT COUNT(*) FROM guild_dock_order WHERE membership_id=${member} AND target_tier='superior'`))).toBe(2);
    const queue = page.getByRole('region', {name:'Mes modernisations au Dock'});
    await expect(queue.getByRole('listitem')).toHaveCount(2);
    await expect(queue).toContainText('Basique → Supérieur');
    await expect(queue).toContainText('Intermédiaire → Supérieur');
    const fragment = await queue.getAttribute('data-dock-queue-url-value');
    const wrongOwner = new URL(fragment, page.url());
    wrongOwner.searchParams.set('empire', String(member + 1));
    expect(await page.evaluate(async url => (await fetch(url)).status, wrongOwner.href)).toBe(404);

    await page.goto('/guildes/hall');
    await expect(page.getByRole('region',{name:'Opérations du Hall'}).getByRole('region',{name:'Mes modernisations au Dock'})).toBeVisible();
    await expect(queue.getByRole('listitem')).toHaveCount(2);
    await page.setViewportSize({width:1920,height:1080});
    await expect(queue.locator('time')).toHaveCount(2);
    await queue.getByRole('link',{name:'Voir toutes mes modernisations'}).press('Enter');
    await expect(page.getByRole('heading', {name:'Mes modernisations', exact:true})).toBeVisible();

    // Reproduire une remise pendant la saisie sans attendre la durée de jeu du deuxième lot.
    runIsolatedSql(project, `UPDATE guild_dock_order SET due_at=UTC_TIMESTAMP()+INTERVAL 3 SECOND
        WHERE membership_id=${member} AND ship_slug='probe'`);
    await page.goto('/guildes/hall/installations/dock?dock_origin=' + colony);
    await fighter.fill('3');
    runIsolatedSql(project, `UPDATE guild_dock_order SET completed_at=UTC_TIMESTAMP()
        WHERE membership_id=${member} AND ship_slug='probe'`);
    await expect(queue.getByRole('listitem')).toHaveCount(1, {timeout:10000});
    await expect(fighter).toHaveValue('3');
    await page.setViewportSize({width:390,height:900});
    const system = Number(queryIsolatedSql(project, 'SELECT solar_system_id FROM planet WHERE id=' + colony));
    await page.emulateMedia({reducedMotion:'reduce'});
    await page.goto('/carte-v2?system=' + system);
    await page.getByRole('button', {name:'Entrer dans le système', exact:true}).click();
    const hall = page.getByRole('link',{name:'Hall de guilde [DCK]', exact:true});
    await expect(hall).toBeVisible();
    const initial = await hall.getAttribute('style');
    await page.getByRole('button',{name:'Animer la galaxie et les planètes', exact:true}).click();
    await expect(hall).not.toHaveAttribute('style', initial);
    await page.getByRole('button',{name:'Pause des animations', exact:true}).click();
    await hall.press('Enter');
    await expect(page).toHaveURL(new RegExp('/guildes/' + guild + '$'));
});

test('Relais du Hall : renforts alliés et rupture du traité', async ({page, browser, baseURL}) => {
    test.setTimeout(120000);
    test.skip(process.env.GUILD_HALL_BROWSER_FIXTURE !== '1', 'Relais requis dans la pile isolée.');
    const project = process.env.BROWSER_ROUTER;
    const alliedContext = await browser.newContext({baseURL});
    try {
        const partner = await alliedContext.newPage();
        const colonies = [];
        for (const screen of [page, partner]) {
            const key = crypto.randomUUID().slice(0, 8);
            await register(screen, key);
            const planet = Number(new URL(screen.url()).pathname.split('/').pop());
            await screen.goto('/guildes/creer');
            await screen.getByLabel('Nom de votre nouvelle guilde').fill('Relais ' + key);
            await screen.getByLabel('Tag de la guilde', {exact:true}).fill(key.slice(0, 5).toUpperCase());
            await screen.getByRole('button', {name:'Fonder une guilde'}).click();
            const guild = Number(queryIsolatedSql(project, 'SELECT g.id FROM guild g JOIN planet p ON p.owner_id=g.leader_id WHERE p.id=' + planet));
            expect(guild).toBeGreaterThan(0);
            colonies.push({guild, planet, commander:'Hall-' + key});
        }
        const [own, ally] = colonies;
        const rivalContext = await browser.newContext({baseURL});
        let rival;
        try {
            const rivalPage = await rivalContext.newPage();
            await register(rivalPage, crypto.randomUUID().slice(0, 8));
            rival = Number(new URL(rivalPage.url()).pathname.split('/').pop());
        } finally {
            await rivalContext.close();
        }
        runIsolatedSql(project, `INSERT INTO guild_relation (guild_a_id,guild_b_id,proposer_id,status,version) VALUES (${own.guild},${ally.guild},${own.guild},'allies',1);
            INSERT INTO guild_hall (guild_id,solar_system_id,required_strength,required_donors,minimum_donor_strength,strength,revision,started_at,placed_at)
                SELECT ${own.guild},solar_system_id,32,1,1,32,1,UTC_TIMESTAMP(),UTC_TIMESTAMP() FROM planet WHERE id=${own.planet}
                ON DUPLICATE KEY UPDATE solar_system_id=VALUES(solar_system_id),placed_at=UTC_TIMESTAMP();
            INSERT INTO guild_hall_building (hall_id,slug,level) SELECT id,'relay',1 FROM guild_hall WHERE guild_id=${own.guild};
            INSERT INTO fleet (player_universe_id,home_planet_id,destination_id,destination_system_id,status,mission,speed_ratio,cargo,reserved_fuel,orbit_fuel,orbit_duration_seconds,travel_seconds,departure_at,arrival_at,dispatch_token)
                SELECT h.owner_id,h.id,t.id,t.solar_system_id,'traveling','orbit',1,'{}',0,0,3600,3600,UTC_TIMESTAMP(),DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 HOUR),UUID()
                FROM planet h JOIN planet t ON t.id=${own.planet} WHERE h.id=${ally.planet};
            INSERT INTO fleet_ship (fleet_id,slug,tier,quantity) VALUES (LAST_INSERT_ID(),'fighter','basic',12);`);
        await page.goto('/guildes/hall/installations/relay');
        const relay = page.locator('#hall-relay');
        const refresh = relay.getByRole('button', {name:'Actualiser les contacts'});
        await expect(page.locator('[data-relay-indicator]:visible').first()).toBeVisible();
        await expect(page.locator('[data-watch-indicator]:visible')).toHaveCount(0);
        for (const width of [1440,390]) {
            await page.setViewportSize({width,height:900});
            await expect(relay.getByRole('heading', {name:'Mouvements de flotte alliés'})).toBeVisible();
            await expect(relay.locator('.fleet-info-panel li')).toContainText('Mise en orbite');
            await expect(relay.locator('.fleet-info-panel li')).toContainText(ally.commander);
            await expect(relay.locator('.fleet-info-panel li')).toContainText('12 vaisseaux');
            await expect(relay.locator('.fleet-info-panel li time')).toHaveText(/à \d{2}:\d{2}:\d{2}/);
            await expect(relay.locator('.fleet-info-panel li [data-relay-remaining]')).toContainText('dans');
            await refresh.focus();
            await expect(refresh).toBeFocused();
            expect(await relay.evaluate(node => node.scrollWidth <= node.clientWidth)).toBe(true);
        }
        await page.goto('/planetes/' + own.planet);
        const panels = page.locator('.overview-page [data-watch-panel]');
        const urgent = panels.getByRole('region', {name:'Alertes urgentes'});
        const info = panels.getByRole('region', {name:'Mouvements de flotte alliés'});
        await page.setViewportSize({width:1440,height:900});
        await expect(info).toBeVisible();
        const fullWidth = (await info.boundingBox()).width;
        runIsolatedSql(project, `INSERT INTO fleet (player_universe_id,home_planet_id,destination_id,destination_system_id,status,mission,speed_ratio,cargo,reserved_fuel,orbit_fuel,orbit_duration_seconds,travel_seconds,departure_at,arrival_at,dispatch_token)
            SELECT h.owner_id,h.id,t.id,t.solar_system_id,'traveling','attack',1,'{}',0,0,0,4200,DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 HOUR),DATE_ADD(UTC_TIMESTAMP(),INTERVAL 10 MINUTE),UUID()
            FROM planet h JOIN planet t ON t.id=${ally.planet} WHERE h.id=${rival};
            INSERT INTO fleet_ship (fleet_id,slug,tier,quantity) VALUES (LAST_INSERT_ID(),'fighter','basic',37);`);
        await expect(urgent).toBeVisible({timeout:15000});
        await expect(urgent).toContainText('37 vaisseaux');
        await expect(urgent.getByText('Impact le', {exact:false}).first()).toBeVisible();
        await expect(urgent.locator('[data-relay-remaining]')).toContainText('dans');
        const left = await urgent.boundingBox();
        const right = await info.boundingBox();
        expect(Math.abs(left.y - right.y)).toBeLessThan(2);
        expect(right.x).toBeGreaterThan(left.x + left.width);
        expect(Math.abs(left.width - right.width)).toBeLessThan(2);
        expect(fullWidth).toBeGreaterThan(left.width + right.width);
        await page.setViewportSize({width:390,height:844});
        for (const theme of ['dark', 'light']) {
            runIsolatedSql(project, "UPDATE player u JOIN player_universe m ON m.player_id=u.id JOIN planet p ON p.owner_id=m.id SET u.preferences=JSON_SET(IF(JSON_TYPE(u.preferences)='OBJECT',u.preferences,JSON_OBJECT()),'$.theme','" + theme + "') WHERE p.id=" + own.planet);
            await page.reload();
            await expect(page.locator('body')).toHaveAttribute('data-theme', theme);
            await expect(urgent).toContainText('37 vaisseaux');
            await expect(info).toContainText('12 vaisseaux');
            const top = await urgent.boundingBox();
            expect((await info.boundingBox()).y).toBeGreaterThanOrEqual(top.y + top.height);
            for (const panel of [urgent, info]) {
                expect(await panel.evaluate(node => node.scrollWidth <= node.clientWidth)).toBe(true);
            }
            const galaxyLink = urgent.getByRole('link', {name:'Voir sur Galaxie'});
            await galaxyLink.focus();
            await expect(galaxyLink).toBeFocused();
        }
        await page.goto('/guildes/hall/installations/relay');
        runIsolatedSql(project, `UPDATE guild_relation SET status='neutral' WHERE guild_a_id=${own.guild} AND guild_b_id=${ally.guild}`);
        await expect(relay).toContainText('Aucun mouvement de flotte allié', {timeout:15000});
        await expect(page.locator('[data-relay-indicator]:visible')).toHaveCount(0);
        await refresh.press('Enter');
        await expect(relay).toContainText('Aucun mouvement de flotte allié');
        await expect(relay).not.toContainText(ally.commander);
    } finally {
        await alliedContext.close();
    }
});


test('Le système avec un Hall installé affiche un point vert dans son anneau de colonie', async ({page}) => {
    test.skip(process.env.GUILD_HALL_BROWSER_FIXTURE !== '1', 'Hall activé dans la pile isolée.');
    const project = process.env.BROWSER_ROUTER;
    const key = crypto.randomUUID().slice(0, 8);
    await register(page, key);
    const colony = Number(new URL(page.url()).pathname.split('/').pop());
    await page.goto('/guildes/creer');
    await page.getByLabel('Nom de votre nouvelle guilde').fill('Observatoire ' + key);
    await page.getByLabel('Tag de la guilde', {exact:true}).fill('OBS');
    await page.getByRole('button', {name:'Fonder une guilde'}).click();
    const guild = Number(queryIsolatedSql(project, 'SELECT g.id FROM guild g JOIN planet p ON p.owner_id=g.leader_id WHERE p.id=' + colony));
    const system = Number(queryIsolatedSql(project, 'SELECT solar_system_id FROM planet WHERE id=' + colony));
    runIsolatedSql(project, `INSERT INTO guild_hall (guild_id,solar_system_id,required_strength,required_donors,minimum_donor_strength,strength,revision,started_at,placed_at)
        VALUES (${guild},${system},32,1,1,32,1,UTC_TIMESTAMP(),UTC_TIMESTAMP())
        ON DUPLICATE KEY UPDATE solar_system_id=VALUES(solar_system_id),placed_at=UTC_TIMESTAMP()`);
    await page.addInitScript(() => {
        const arc = CanvasRenderingContext2D.prototype.arc;
        const stroke = CanvasRenderingContext2D.prototype.stroke;
        const lastArc = new WeakMap();
        CanvasRenderingContext2D.prototype.arc = function (x, y, ...rest) {
            lastArc.set(this, {x, y});
            return arc.call(this, x, y, ...rest);
        };
        CanvasRenderingContext2D.prototype.stroke = function (...args) {
            if (this.canvas.classList.contains('gv2-canvas--galaxy') && this.strokeStyle === '#00e676') {
                window.ownedSystemCenter = lastArc.get(this);
            }
            return stroke.apply(this, args);
        };
    });
    await page.emulateMedia({reducedMotion:'reduce'});
    await page.goto('/carte-v2?system=' + system);
    const canvas = page.locator('.gv2-canvas--galaxy');
    await expect(page.locator('.gv2-system-panel [data-system-guild-hall]')).toContainText('[OBS]');
    await expect.poll(() => canvas.evaluate(element => {
        const point = window.ownedSystemCenter;
        if (!point) return [];
        const bounds = element.getBoundingClientRect();
        const x = Math.round(point.x * element.width / bounds.width);
        const y = Math.round(point.y * element.height / bounds.height);
        return Array.from(element.getContext('2d').getImageData(x, y, 1, 1).data);
    })).toEqual([0, 230, 118, 255]);
    await canvas.screenshot({path:'output/playwright/galaxy-hall-sectors.png'});
});
