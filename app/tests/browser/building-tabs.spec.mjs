import { test, expect } from './support/isolated-test.mjs';
import { prepareOwnedColony, runIsolatedSql, queryIsolatedSql } from './support/game-fixtures.mjs';

async function checkLockedArtwork(page, panel, tab) {
    const image = panel.locator('.catalog-card-art img');
    const state = panel.locator('.catalogue-family-mark');
    await page.mouse.move(0, 0);
    const preferences = page.locator('.catalog-preferences:not([open]) > summary');
    if (await preferences.isVisible()) await preferences.press('Enter');
    await page.getByRole('switch', { name: 'Afficher les éléments verrouillés' }).focus();
    await expect(image).toHaveCSS('filter', 'grayscale(1)');
    await image.hover();
    await expect(image).toHaveCSS('filter', 'none');
    await page.mouse.move(0, 0);
    await tab.focus();
    await expect(image).toHaveCSS('filter', 'none');
    await expect(state).toContainText('Verrouillé');
    await expect(tab).toHaveAccessibleDescription(/Rang verrouillé, consulter les prérequis/);
    const requirements = panel.locator('.catalog-prerequisites');
    const link = requirements.getByRole('link').first();
    await expect(link).toBeHidden();
    const height = (await panel.boundingBox()).height;
    await requirements.locator('summary').press('Enter');
    await expect(link).toBeVisible();
    await expect(link).toHaveAttribute('href', /#item-/);
    expect((await panel.boundingBox()).height).toBe(height);
    await requirements.locator('summary').press('Enter');
    await expect(link).toBeHidden();
}

test('Les rangs bâtiments partagent une carte accessible et conservent les filtres au rafraîchissement', async ({ page, browser }) => {
    test.setTimeout(180000);
    // Une action bloquée doit indiquer son sélecteur au lieu d’épuiser le scénario.
    page.setDefaultTimeout(15_000);
    page.setDefaultNavigationTimeout(25_000);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    const id = crypto.randomUUID().slice(0, 8), email = `building-${id}@example.test`, password = 'Browser-test-2026!';
    await page.goto('/inscription');
    await page.getByLabel('Adresse email').fill(email);
    await page.getByLabel('Nom de commandant').fill(`Building-${id}`);
    await page.getByLabel('Mot de passe (12 caractères minimum)', { exact: true }).fill(password);
    await page.getByLabel('Confirmer le mot de passe').fill(password);
    await page.getByRole('button', { name: 'Créer mon compte' }).click();
    await expect(page).toHaveURL(/connexion/);
    await page.getByLabel('Adresse email').fill(email);
    await page.getByLabel('Mot de passe', { exact: true }).fill(password);
    await page.getByRole('button', { name: /Connexion/ }).click();
    await page.locator('article.universe-card').first().getByRole('button').click();
    await expect(page).toHaveURL(/planetes\/\d+$/);
    const path = new URL(page.url()).pathname, planet = Number(path.split('/').pop());
    prepareOwnedColony(process.env.BROWSER_ROUTER, email, { stock: 30000, showLockedItems: true });
    const sql = query => runIsolatedSql(process.env.BROWSER_ROUTER, query);
    // Le stock suffit pour ouvrir l’Intermédiaire, mais pas pour acheter le dernier niveau Basique.
    sql(`INSERT INTO planet_building (planet_id,slug,tier,level) VALUES (${planet},'power_plant','basic',49),(${planet},'lab','basic',5)`);
    sql(`INSERT INTO player_technology (player_universe_id,slug,tier,level) SELECT owner_id,'engineering_foundations','basic',5 FROM planet WHERE id=${planet}`);
    // La recherche est partagée dans l’univers ; elle ouvre ici le rang Intermédiaire local.
    sql(`INSERT INTO player_technology (player_universe_id,slug,tier,level) SELECT owner_id,'engineering_foundations','intermediate',5 FROM planet WHERE id=${planet}`);
    await page.setViewportSize({ width: 1440, height: 1000 });
    await page.goto(`${path}?section=buildings`);
    const family = page.locator('.building-card[data-slug="power_plant"]');
    const tab = tier => page.locator(`#building-tab-power_plant-${tier}`);
    const panel = tier => page.locator(`#item-power_plant-${tier}`);
    const toggle = page.getByRole('switch', { name: 'Afficher les éléments verrouillés' });
    await expect(page.locator('.building-card')).toHaveCount(13);
    await expect(family.getByRole('tab')).toHaveCount(3);
    await expect(family.locator('.building-rank-tabs .building-rank-level')).toHaveText(['Niv. 49', 'Niv. 0', 'Niv. 0']);
    await expect(tab('superior').locator('.building-rank-level')).toHaveClass(/is-empty/);
    await expect(tab('superior').locator('.building-rank-level')).toHaveCSS('color', 'rgb(255, 163, 163)');
    await expect(tab('superior')).toHaveAccessibleDescription(/Niveau 0.*Rang verrouillé/);
    await expect(tab('basic')).toHaveAttribute('aria-selected', 'true');
    await expect(panel('basic').locator('.catalogue-level-badge')).toHaveText('Niv. 49');
    await expect(tab('basic').locator('.building-rank-up')).toHaveCount(0);
    await expect(tab('basic')).toHaveAccessibleDescription(/Ressources insuffisantes/);
    await expect(family.locator('.card-stock-badge, .tier-label')).toHaveCount(0);
    await expect(panel('basic').locator('.costs')).toContainText('48,91 k');
    await expect(panel('basic').locator('.costs > span').first()).toHaveAttribute('aria-label', /Métal : [\d ]+/);
    await expect(panel('basic').getByRole('button',{name:/^Il manque :.*Métal : [\d ]+/})).toBeDisabled();
    await expect(panel('basic').locator('.catalog-card-art img')).toHaveCSS('filter','none');
    await expect(panel('basic').locator('form [name="tier"]')).toHaveValue('basic');
    await tab('intermediate').click();
    await expect(tab('intermediate').locator('.building-rank-up')).toBeVisible();
    await expect(panel('intermediate')).toBeVisible();
    await expect(panel('intermediate').locator('img')).toHaveAttribute('src', /power_plant__intermediate.webp$/);
    await expect(panel('intermediate').locator('.catalog-card-heading > h3')).toHaveText('Complexe énergétique à antimatière');
    await expect(panel('intermediate').locator('form [name="tier"]')).toHaveValue('intermediate');
    // Recharger sans ancre : le rang doit provenir du stockage du navigateur.
    await page.evaluate(() => history.replaceState(null, '', location.pathname + location.search));
    await page.reload();
    await expect(panel('intermediate')).toBeVisible();
    const intermediateMetal = panel('intermediate').locator('.costs > [data-resource=metal]');
    await expect(intermediateMetal).toHaveAttribute('aria-label', 'Métal : 13 354');
    await expect(intermediateMetal.locator('[data-cost-amount]')).toHaveText('13,35 k');
    await tab('intermediate').focus();
    await page.keyboard.press('ArrowRight');
    await expect(tab('superior')).toBeFocused();
    await expect(panel('superior')).toBeVisible();
    await expect(tab('superior').locator('.building-rank-cross, .building-rank-up')).toHaveCount(0);
    await expect(panel('superior').locator('img')).toHaveAttribute('src', /power_plant__superior.webp$/);
    await expect(panel('superior').locator('.catalog-card-art img')).toHaveCSS('filter','none');
    await checkLockedArtwork(page,panel('superior'),tab('superior'));
    await expect(panel('superior').locator('.card-body>form')).toHaveCount(0);
    await toggle.click();
    await expect(toggle).toHaveAttribute('aria-checked', 'false');
    await expect(tab('superior')).toBeHidden();
    await expect(panel('basic')).toBeVisible();
    await page.getByRole('button', { name: 'Énergie', exact: true }).click();
    await toggle.click();
    await expect(page.locator('.building-card[data-category="storage"]').first()).toBeHidden();
    await tab('intermediate').click();
    await page.locator('h1').click();
    await expect(page).toHaveURL(/#item-power_plant-intermediate$/);
    await page.goBack();
    await expect(panel('superior')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Énergie', exact: true })).toHaveAttribute('aria-pressed', 'true');
    await page.goForward();
    await expect(panel('intermediate')).toBeVisible();
    const previousFamily = await family.elementHandle();
    await Promise.all([
        page.waitForResponse(response => {
            const url = new URL(response.url());
            return url.pathname === path && url.searchParams.get('section') === 'buildings'
                && response.request().method() === 'GET'
                && response.request().headers()['x-genesis-live'] === '1';
        }),
        page.evaluate(() => window.dispatchEvent(new CustomEvent('genesis:refresh'))),
    ]);
    await expect.poll(() => previousFamily.evaluate(element => element.isConnected)).toBe(false);
    await expect(tab('intermediate')).toHaveAttribute('aria-selected', 'true');
    await expect(page.getByRole('button', { name: 'Énergie', exact: true })).toHaveAttribute('aria-pressed', 'true');
    await expect(toggle).toHaveAttribute('aria-checked', 'true');
    await page.getByRole('button', { name: 'Tous', exact: true }).click();
    for (const [width, columns] of [[1920, 4], [1600, 4], [1440, 4], [768, 2], [390, 1], [320, 1]]) {
        await page.setViewportSize({ width, height: 1000 });
        const rail = page.locator('.catalog-operations-rail');
        const catalog = page.locator('.colony-catalog-workspace > .colony-catalog');
        await expect(rail).toHaveCSS('position', 'sticky');
        await expect(rail.locator('[data-queue-type] > summary')).toHaveCount(3);
        await expect(rail.locator('[data-catalog-disclosure="flights"] > summary')).toBeVisible();
        await expect(rail.locator('[data-catalog-disclosure="incoming"] > summary')).toBeVisible();
        await page.evaluate(() => window.scrollTo({ top: 0, behavior: 'instant' }));
        const railBox = await rail.boundingBox(), catalogBox = await catalog.boundingBox();
        expect(railBox.y + railBox.height).toBeLessThanOrEqual(catalogBox.y);
        await page.evaluate(() => window.scrollTo({ top: 900, behavior: 'instant' }));
        await expect.poll(async () => {
            const rect = await rail.boundingBox();
            const top = await rail.evaluate(element => Number.parseFloat(getComputedStyle(element).top));
            return Math.abs(rect.y - top);
        }).toBeLessThanOrEqual(1);

        await tab('superior').click();
        const firstRow = await page.locator('.building-card:visible').evaluateAll(cards => {
            const top = Math.round(cards[0].getBoundingClientRect().top);
            return cards.filter(card => Math.round(card.getBoundingClientRect().top) === top).length;
        });
        expect(firstRow, `Colonnes à ${width} px`).toBe(columns);
        await expect(panel('superior').locator('.catalog-card-art')).toHaveCSS('filter', 'none');
        await expect(panel('superior').locator('.catalog-card-art img')).toHaveCSS('object-fit', 'cover');
        const positions = await family.getByRole('tab').evaluateAll(tabs => tabs.map(tab => Math.round(tab.getBoundingClientRect().top)));
        expect(new Set(positions).size).toBe(1);
        const visibleRank = await tab('intermediate').locator('.building-rank-name > span:visible').innerText();
        const visibleLevel = await tab('intermediate').locator('.building-rank-level').innerText();
        await expect(tab('intermediate')).toHaveAccessibleName(visibleRank + ' ' + visibleLevel);
        await expect(tab('intermediate')).toHaveAccessibleDescription(/Intermédiaire/);
        const overflow = await family.getByRole('tab').evaluateAll(tabs => tabs.filter(tab => tab.scrollWidth > tab.clientWidth).map(tab => ({ label: tab.innerText, available: tab.clientWidth, content: tab.scrollWidth })));
        expect(overflow, `Onglets à ${width} px`).toEqual([]);
        const costs = await panel('superior').locator('.costs > span').evaluateAll(spans => spans.map(span => Math.round(span.getBoundingClientRect().top)));
        expect(costs).toHaveLength(4);
        expect(new Set(costs).size).toBe(1);
        expect(await family.evaluate(card => card.scrollWidth <= card.clientWidth)).toBe(true);
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
        const layout = await page.locator('.building-card:visible').evaluateAll(cards => {
            const rows = new Map();
            const missingActions = [];
            let measured = 0;
            cards.forEach(card => {
                const form = card.querySelector('.building-rank:not([hidden]) .card-body > form');
                if (!form) return; // Les rangs verrouillés n’ont pas de formulaire.
                const payment = form.querySelector(':scope > .catalog-payment');
                const button = payment?.querySelector(':scope > button.catalog-build-action');
                if (!button || button.getClientRects().length === 0) {
                    missingActions.push(card.dataset.slug);
                    return;
                }
                measured++;
                const row = Math.round(card.getBoundingClientRect().top);
                const positions = rows.get(row) ?? [];
                const wait = payment.querySelector(':scope > .catalog-wait:not([hidden])');
                positions.push({
                    slug: card.dataset.slug,
                    paymentBottom: payment.getBoundingClientRect().bottom,
                    buttonBottom: button.getBoundingClientRect().bottom,
                    hasWait: Boolean(wait),
                });
                rows.set(row, positions);
            });
            const misaligned = values => values.length > 1 && Math.max(...values) - Math.min(...values) > 1;
            return {
                missingActions,
                measured,
                // Aligner les blocs complets, et toujours les vrais boutons
                // entre eux lorsqu’aucun détail n’ajoute une ligne dessous.
                misalignedRows: [...rows.values()].filter(positions =>
                    misaligned(positions.map(position => position.paymentBottom))
                    || misaligned(positions.filter(position => !position.hasWait).map(position => position.buttonBottom)),
                ),
            };
        });
        expect(layout.missingActions, `Actions visibles à ${width} px`).toEqual([]);
        expect(layout.measured, `Contrôle d’alignement actif à ${width} px`).toBeGreaterThan(0);
        expect(layout.misalignedRows, `Panneaux et boutons alignés à ${width} px`).toEqual([]);
    }
    await page.screenshot({ path: 'output/playwright/building-tabs-mobile.png', fullPage: true });
    await page.setViewportSize({ width: 1920, height: 1000 });
    await page.locator('#item-mine_metal-basic .card-benefits summary').click();
    const rowButtons = page.locator('.building-card').filter({ has: page.locator('#item-mine_metal-basic, #item-mine_nano-basic, #item-mine_hydrogen-basic') });
    const mineActions = rowButtons.locator('.building-rank:not([hidden]) .card-body > form > .catalog-payment > button.catalog-build-action');
    await expect(mineActions).toHaveCount(3);
    for (const button of await mineActions.all()) {
        await expect(button).toBeVisible();
        await expect(button).toBeEnabled();
    }
    const buttonBottoms = await mineActions.evaluateAll(buttons => buttons.map(button => button.getBoundingClientRect().bottom));
    expect(Math.max(...buttonBottoms) - Math.min(...buttonBottoms)).toBeLessThanOrEqual(1);
    await page.screenshot({ path: 'output/playwright/building-tabs-desktop.png', fullPage: true });
    await page.goto(`${path}?section=buildings&showLockedItems=0#item-power_plant-superior`);
    await expect(panel('superior')).toBeVisible();
    await expect(toggle).toHaveAttribute('aria-checked', 'true');
    const noScript = await browser.newContext({ javaScriptEnabled: false, storageState: await page.context().storageState() });
    const fallback = await noScript.newPage();
    fallback.setDefaultTimeout(15_000);
    fallback.setDefaultNavigationTimeout(25_000);
    await fallback.goto(`${path}?section=buildings&showLockedItems=0`);
    await expect(fallback.locator('#item-power_plant-superior')).toBeHidden();
    await fallback.getByRole('switch', { name: 'Afficher les éléments verrouillés' }).click();
    await expect(fallback.locator('#item-power_plant-superior')).toBeVisible();
    await expect(fallback.locator('#item-power_plant-superior .catalog-card-art img')).toHaveCSS('filter','grayscale(1)');
    await expect(fallback.locator('#item-power_plant-basic').getByRole('button',{name:/^Il manque :/})).toBeDisabled();
    await noScript.close();
    for (const theme of ['dark','light']) {
        sql(`UPDATE player SET preferences=JSON_SET(CASE WHEN JSON_TYPE(preferences)='OBJECT' THEN preferences ELSE JSON_OBJECT() END,'$.theme','${theme}') WHERE email='${email}'`);
        for (const width of [1440,390]) {
            await page.setViewportSize({width,height:1000});
            await page.goto(`${path}?section=buildings#item-power_plant-basic`);
            await page.reload();
            await expect(page.locator('body')).toHaveAttribute('data-theme',theme);
            await expect(panel('basic').getByRole('button',{name:/^Il manque :/})).toBeDisabled();
            expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
            await family.screenshot({path:`output/playwright/catalogue-bloque-${theme}-${width}.png`});
            await tab('superior').click();
            await expect(panel('superior').locator('.catalog-card-art img')).toHaveCSS('filter','none');
        }
    }
    // Le rang Supérieur conserve un prix en millions et la centrale historique reste acquise.
    sql(`UPDATE planet_building SET level=260 WHERE planet_id=${planet} AND slug='power_plant' AND tier='basic';
        INSERT INTO planet_building (planet_id,slug,tier,level) VALUES
        (${planet},'power_plant','intermediate',25),(${planet},'power_plant','superior',260)`);
    sql(`INSERT INTO player_technology (player_universe_id,slug,tier,level) SELECT owner_id,'engineering_foundations','superior',5 FROM planet WHERE id=${planet}`);
    await page.goto(`${path}?section=buildings#item-power_plant-superior`);
    await page.reload();
    await expect(panel('superior').locator('.catalog-card-art img')).toHaveCSS('filter','none');
    await expect(panel('superior').locator('.card-body>form')).toHaveCount(1);
    await expect(panel('superior').locator('.costs > [data-resource=metal]')).toHaveAttribute('aria-label', 'Métal : 66 398 671 · Manque 66 368 671 Métal');
    await expect(panel('superior').locator('.costs')).toContainText('66,40 M');
    await tab('basic').click();
    await expect(tab('basic')).toHaveAccessibleDescription(/Niveau maximum atteint/);
    await expect(panel('basic').locator('.catalogue-level-badge')).toHaveText('Max. 260');
    await expect(panel('basic').locator('.catalogue-family-mark')).toContainText('Niveau max');
    await expect(panel('basic').locator('.card-body>form')).toHaveCount(0);
    expect(errors).toEqual([]);
});

test('Recherche, chantier et défenses partagent les onglets et préservent leurs quantités et formulaires', async ({ page, browser }) => {
    test.setTimeout(180000);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    const id = crypto.randomUUID().slice(0, 8), email = `ranks-${id}@example.test`, password = 'Browser-test-2026!';
    await page.goto('/inscription');
    await page.getByLabel('Adresse email').fill(email);
    await page.getByLabel('Nom de commandant').fill(`Ranks-${id}`);
    await page.getByLabel('Mot de passe (12 caractères minimum)', { exact: true }).fill(password);
    await page.getByLabel('Confirmer le mot de passe').fill(password);
    await page.getByRole('button', { name: 'Créer mon compte' }).click();
    await expect(page).toHaveURL(/connexion/);
    await page.getByLabel('Adresse email').fill(email);
    await page.getByLabel('Mot de passe', { exact: true }).fill(password);
    await page.getByRole('button', { name: /Connexion/ }).click();
    await page.locator('article.universe-card').first().getByRole('button').click();
    await expect(page).toHaveURL(/planetes\/\d+$/);
    const path = new URL(page.url()).pathname, planet = Number(path.split('/').pop());
    const sql = query => runIsolatedSql(process.env.BROWSER_ROUTER, query);
    prepareOwnedColony(process.env.BROWSER_ROUTER, email, { stock: 150000, showLockedItems: true });
    sql(`INSERT INTO planet_building (planet_id,slug,tier,level) VALUES (${planet},'lab','basic',5),(${planet},'shipyard','basic',5),(${planet},'fortress','basic',5)`);
    sql(`INSERT INTO player_technology (player_universe_id,slug,tier,level) SELECT owner_id,'engineering_foundations','basic',5 FROM planet WHERE id=${planet} UNION ALL SELECT owner_id,'vector_propulsion','basic',5 FROM planet WHERE id=${planet}`);
    sql(`INSERT INTO fleet (player_universe_id,home_planet_id,status,mission,speed_ratio,cargo,reserved_fuel,orbit_fuel,orbit_duration_seconds,travel_seconds,dispatch_token) SELECT owner_id,id,'idle','idle',1,'{}',0,0,0,0,'' FROM planet WHERE id=${planet} AND NOT EXISTS (SELECT id FROM fleet WHERE home_planet_id=${planet} AND status='idle')`);
    sql(`INSERT INTO fleet_ship (fleet_id,slug,tier,quantity) SELECT id,'fighter','basic',125000 FROM fleet WHERE home_planet_id=${planet} AND status='idle' LIMIT 1`);
    sql(`INSERT INTO fleet_ship (fleet_id,slug,tier,quantity) SELECT id,'fighter','intermediate',1250000 FROM fleet WHERE home_planet_id=${planet} AND status='idle' LIMIT 1`);
    sql(`INSERT INTO planet_defense (planet_id,slug,tier,quantity) VALUES (${planet},'ground_turret_anti_light','basic',1250000)`);
    // Les unités conservées restent lisibles quand leur nouvelle construction n'est pas débloquée.
    await page.goto(`${path}?section=ships#item-fighter-intermediate`);
    await expect(page.locator('#building-tab-fighter-intermediate .building-rank-level')).toHaveText('1,25 M');
    await expect(page.locator('#building-tab-fighter-intermediate')).toHaveAccessibleDescription(/1 250 000 unités possédées.*Rang verrouillé/);
    await expect(page.locator('#item-fighter-intermediate .card-body>form')).toHaveCount(0);
    sql(`INSERT INTO planet_building (planet_id,slug,tier,level) VALUES (${planet},'shipyard','intermediate',1)`);
    for (const [group, slug, families] of [['technologies', 'engineering_foundations', 19], ['ships', 'fighter', 16], ['defenses', 'ground_turret_anti_light', 4]]) {
        await page.setViewportSize({ width: 1920, height: 1000 });
        if (group === 'defenses') {
            sql(`UPDATE player SET preferences=JSON_SET(CASE WHEN JSON_TYPE(preferences)='OBJECT' THEN preferences ELSE JSON_OBJECT() END,'$.theme','light') WHERE email='${email}'`);
        }
        await page.goto(`${path}?section=${group}`);
        if (group !== 'technologies') await expect(page.locator('body')).toHaveAttribute('data-theme', group === 'defenses' ? 'light' : 'dark');

        const costFrames = tier => panel(tier).locator('.building-costs > span:not([hidden])').evaluateAll(chips => chips.map(chip => {
            const style = getComputedStyle(chip);
            return style.borderTopStyle === 'solid' && style.borderTopWidth === '1px' && style.backgroundColor !== 'rgba(0, 0, 0, 0)';
        }));
        const family = page.locator(`.building-card[data-slug="${slug}"]`);
        const tab = tier => page.locator(`#building-tab-${slug}-${tier}`);
        const panel = tier => page.locator(`#item-${slug}-${tier}`);
        const toggle = page.getByRole('switch', { name: 'Afficher les éléments verrouillés' });
        await expect(page.locator('.building-card')).toHaveCount(families);
        await expect(tab('basic')).toHaveAttribute('aria-selected', 'true');
        await expect(panel('basic').locator('form [name="group"]')).toHaveValue(group);
        await expect(panel('basic').locator('form [name="tier"]')).toHaveValue('basic');
        await expect(family.locator('.card-stock-badge, .tier-label')).toHaveCount(0);
        if (group === 'technologies') await expect(panel('basic').locator('.catalogue-level-badge')).toHaveText('Niv. 5');
        else await expect(panel('basic').locator('.catalogue-level-badge')).toHaveCount(0);
        await expect(tab('basic').locator('.building-rank-level')).toHaveText(group === 'technologies' ? 'Niv. 5' : group === 'ships' ? '125 k' : '1,25 M');
        await expect(tab('basic')).toHaveAccessibleName(group === 'technologies' ? /^Bas(?:ique|\.) Niv\. 5$/ : group === 'ships' ? /^Bas(?:ique|\.) 125 k$/ : /^Bas(?:ique|\.) 1,25 M$/);
        await expect(tab('superior').locator('.building-rank-level')).toHaveText(group === 'technologies' ? 'Niv. 0' : '0');
        await expect(tab('superior').locator('.building-rank-level')).toHaveCSS('color', group === 'defenses' ? 'rgb(163, 41, 57)' : 'rgb(255, 163, 163)');
        if (group !== 'technologies') {
            await expect(tab('basic')).toHaveAccessibleDescription(group === 'ships' ? /125 000 unités possédées/ : /1 250 000 unités installées/);
            await panel('basic').getByLabel('Quantité', { exact: true }).fill('3');
            await tab('intermediate').click();
            if (group === 'ships') {
                await expect(tab('intermediate').locator('.building-rank-level')).toHaveText('1,25 M');
                await expect(panel('intermediate').getByLabel('Quantité', { exact: true })).toHaveValue('1');
            }
            await tab('basic').click();
            await expect(panel('basic').getByLabel('Quantité', { exact: true })).toHaveValue('3');
        }
        if (group !== 'technologies') {
            const frames = await costFrames('basic');
            expect(frames.length).toBeGreaterThan(0);
            expect(frames.every(Boolean), group + ' : cadres avant changement de rang').toBe(true);
        }
        await tab('superior').click();
        await expect(panel('superior')).toBeVisible();
        await expect(tab('superior').locator('.building-rank-cross, .building-rank-up')).toHaveCount(0);
        await expect(panel('superior').locator('img')).toHaveAttribute('alt', /\S/);
        await checkLockedArtwork(page,panel('superior'),tab('superior'));
        await toggle.click();
        await expect(tab('superior')).toBeHidden();
        await expect(panel('basic')).toBeVisible();
        await toggle.click();
        await tab('superior').click();
        for (const width of [1920, 1440, 390, 320]) {
            await page.setViewportSize({ width, height: 1000 });
            const overflowingTabs = await family.getByRole('tab').evaluateAll(tabs => tabs
                .filter(tab => tab.scrollWidth > tab.clientWidth)
                .map(tab => ({ text: tab.innerText, width: tab.clientWidth, actual: tab.scrollWidth })));
            expect(overflowingTabs, 'Onglets ' + group + ' à ' + width + ' px').toEqual([]);
            const tabHeights = await family.getByRole('tab').evaluateAll(tabs => tabs.map(tab => tab.getBoundingClientRect().height));
            expect(tabHeights).toEqual([44, 44, 44]);
            await expect(tab('basic').locator('.building-rank-level')).toBeVisible();
            const costRows = await panel('superior').locator('.building-costs > span').evaluateAll(costs => costs.map(cost => Math.round(cost.getBoundingClientRect().top)));
            if (group === 'ships') expect(costRows).toHaveLength(5);
            if (group !== 'technologies') {
                const frames = await costFrames('superior');
                expect(frames).toHaveLength(costRows.length);
                expect(frames.every(Boolean), group + ' : cadres après changement de rang à ' + width).toBe(true);
            }
            expect(new Set(costRows).size, `${group} : ressources sur une ligne à ${width} px`).toBe(1);
            expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
            if (group === 'ships') await family.screenshot({path:`output/playwright/couts-cinq-ressources-${width}.png`});
        }
        if (group === 'ships') {
            const preferences = page.locator('.catalog-preferences:not([open]) > summary');
            if (await preferences.isVisible()) await preferences.press('Enter');
            const condensedToggle = page.getByRole('switch', { name: 'Vue condensée' });
            await condensedToggle.click();
            await expect(condensedToggle).toHaveAttribute('aria-checked', 'true');
            const costValues = panel('superior').locator('.building-costs > span > span');
            const originalAmounts = await costValues.evaluateAll(values => values.map(value => value.firstChild.textContent));
            await costValues.evaluateAll(values => values.forEach(value => { value.firstChild.textContent = '999,99 M'; }));
            for (const width of [320, 390, 1440, 1920]) {
                await page.setViewportSize({ width, height: 1000 });
                const sizes = await costValues.evaluateAll(values => values.map(value => ({
                    amount: value.getBoundingClientRect().width,
                    column: value.parentElement.getBoundingClientRect().width,
                })));
                const costContainers = await costValues.evaluateAll(values => values.map(value => value.parentElement.getBoundingClientRect().toJSON()));
                for (const [index, cell] of costContainers.entries()) {
                    for (const other of costContainers.slice(index + 1)) {
                        expect(cell.right <= other.left + 1 || cell.bottom <= other.top + 1).toBe(true);
                    }
                }
                expect(sizes.every(size => size.amount <= size.column + 1), `Coûts longs sans chevauchement en vue condensée à ${width} px`).toBe(true);
            }
            await costValues.evaluateAll((values, amounts) => values.forEach((value, index) => { value.firstChild.textContent = amounts[index]; }), originalAmounts);
            await condensedToggle.click();
        }
        await tab('basic').click();
        await page.setViewportSize({ width: 1920, height: 1000 });
        await page.screenshot({ path: `output/playwright/catalogue-${group}-tabs.png`, fullPage: true });
        if (group === 'defenses') {
            const order = panel('basic').getByRole('button', { name: 'Construire : Canon laser anti-léger × 3', exact: true });
            await expect(order).toBeEnabled();
            await order.click();
            await expect.poll(() => queryIsolatedSql(process.env.BROWSER_ROUTER, `SELECT quantity FROM queue_item WHERE planet_id=${planet} AND item_slug='ground_turret_anti_light' AND tier='basic'`)).toBe('3');
        }
        await page.goto(`${path}?section=${group}&showLockedItems=0#item-${slug}-superior`);
        await expect(panel('superior')).toBeVisible();
        await expect(toggle).toHaveAttribute('aria-checked', 'true');
    }
    const fallbackContext = await browser.newContext({ javaScriptEnabled: false, storageState: await page.context().storageState() });
    const fallback = await fallbackContext.newPage();
    for (const [group, slug] of [['technologies', 'engineering_foundations'], ['ships', 'fighter'], ['defenses', 'ground_turret_anti_light']]) {
        await fallback.goto(`${path}?section=${group}&showLockedItems=0`);
        await expect(fallback.locator(`#item-${slug}-superior`)).toBeHidden();
        await fallback.getByRole('switch', { name: 'Afficher les éléments verrouillés' }).click();
        await expect(fallback.locator(`#item-${slug}-superior`)).toBeVisible();
    }
    await fallbackContext.close();
    expect(errors).toEqual([]);
});
