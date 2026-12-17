import { test, expect } from './support/isolated-test.mjs';
import { planetCoordinates, queryIsolatedSql, runIsolatedSql } from './support/game-fixtures.mjs';
import AxeBuilder from '@axe-core/playwright';

async function seed(page) {
    const suffix = crypto.randomUUID().slice(0, 8);
    const email = 'ranks-' + suffix + '@example.test';
    const password = crypto.randomUUID() + 'aA1!';
    await page.goto('/inscription');
    await page.getByLabel('Adresse email').fill(email);
    await page.getByLabel('Nom de commandant').fill('Rangs-' + suffix);
    await page.getByLabel('Mot de passe (12 caractères minimum)', { exact: true }).fill(password);
    await page.getByLabel('Confirmer le mot de passe').fill(password);
    await page.getByRole('button', { name: 'Créer mon compte' }).click();
    await page.getByLabel('Adresse email').fill(email);
    await page.getByLabel('Mot de passe', { exact: true }).fill(password);
    await page.getByRole('button', { name: /Connexion/ }).click();
    await page.locator('.universe-card').filter({ has: page.getByRole('heading', { name: /Omega/ }) }).getByRole('button').click();
    await expect(page).toHaveURL(/planetes\/\d+$/);

    const project = process.env.BROWSER_ROUTER;
    const origin = Number(new URL(page.url()).pathname.split('/').at(-1));
    const owner = Number(queryIsolatedSql(project, 'SELECT owner_id FROM planet WHERE id=' + origin));
    const target = Number(queryIsolatedSql(project, 'SELECT id FROM planet WHERE solar_system_id=(SELECT solar_system_id FROM planet WHERE id=' + origin + ') AND owner_id IS NULL AND npc_planet=0 LIMIT 1'));
    expect(target).toBeGreaterThan(0);
    runIsolatedSql(project, "UPDATE universe JOIN player_universe pu ON pu.universe_id=universe.id SET universe.game_settings=JSON_SET(CASE WHEN JSON_TYPE(universe.game_settings)='OBJECT' THEN universe.game_settings ELSE JSON_OBJECT() END,'$.limits',JSON_OBJECT('max_fleet_size',7)) WHERE pu.id=" + owner);
    runIsolatedSql(project, 'UPDATE planet SET owner_id=' + owner + ' WHERE id=' + target);
    runIsolatedSql(project, "INSERT INTO fleet (player_universe_id,home_planet_id,status,mission,speed_ratio,cargo,reserved_fuel,orbit_fuel,orbit_duration_seconds,travel_seconds,dispatch_token) VALUES (" + owner + ',' + origin + ",'idle','idle',1,'{}',0,0,0,0,'')");
    const fleet = Number(queryIsolatedSql(project, "SELECT id FROM fleet WHERE home_planet_id=" + origin + " AND status='idle'"));
    runIsolatedSql(project, "INSERT INTO fleet_ship(fleet_id,slug,tier,quantity) VALUES (" + fleet + ",'fighter','basic',12),(" + fleet + ",'fighter','intermediate',6),(" + fleet + ",'fighter','superior',4),(" + fleet + ",'probe','basic',3)");
    return { coordinates: planetCoordinates(project, target), fleet, owner, project, email };
}

function ship(table, tier) {
    return table.locator('[name="ships[fighter][' + tier + ']"]');
}

test('Flottes : les trois rangs restent alignés et arrivent ensemble au devis, avec et sans JavaScript', async ({ page, browser, baseURL }) => {
    test.setTimeout(120000);
    const { coordinates, fleet, owner, project, email } = await seed(page);
    const prepare = '/flottes/preparer?mission=station';
    await page.goto(prepare);
    const form = page.locator('.fleet-form form');
    const table = form.locator('.fleet-ship-group');
    for (const group of await table.all()) {
        await expect(group.getByRole('columnheader')).toHaveText(['Élément', 'Basique', 'Intermédiaire', 'Supérieur']);
    }
    await expect(table.locator('th[scope=row]')).toHaveCount(2);
    await expect(table.locator('summary strong')).toHaveText(['Légers', 'Espionnage']);
    const lightShips = table.filter({ hasText: 'Légers' });
    await lightShips.locator('summary').press('Enter');
    await expect(lightShips.getByRole('table')).toBeHidden();
    await lightShips.locator('summary').press('Enter');
    await expect(lightShips.getByRole('table')).toBeVisible();
    const background = locator => locator.evaluate(el => getComputedStyle(el).backgroundColor);
    for (const theme of ['light', 'dark']) {
        runIsolatedSql(project, `UPDATE player SET preferences=JSON_SET(CASE WHEN JSON_TYPE(preferences)='OBJECT' THEN preferences ELSE JSON_OBJECT() END,'$.theme','${theme}') WHERE email='${email}'`);
        await page.goto(prepare);
        await expect(page.locator('body')).toHaveAttribute('data-theme', theme);
        const unavailable = table.locator('input[data-ship-type="probe"][data-ship-tier="intermediate"]');
        const unavailableMax = unavailable.locator('+ button');
        await expect(unavailable).toBeDisabled();
        await expect(unavailable).not.toHaveAttribute('name');
        await expect(unavailableMax).toBeDisabled();
        await expect(ship(table, 'intermediate')).toBeEnabled();
        const disabledBackground = await background(unavailable);
        expect(disabledBackground).toBe(await background(unavailableMax));
        expect(disabledBackground).not.toBe(await background(ship(table, 'intermediate')));
    }

    await expect(table.getByRole('row', { name: /Chasseur de patrouille/ }).locator('[data-fleet-stock-value]')).toHaveText(['(12)', '(6)', '(4)']);
    const absent = table.getByRole('row', { name: /Sonde/ }).locator('td').nth(1);
    await expect(absent.locator('[data-fleet-stock-value]')).toHaveText('(0)');
    await expect(absent.getByRole('spinbutton', { name: /Intermédiaire/ })).toBeDisabled();
    await expect(absent.locator('input:not([name])')).toHaveCount(1);
    const absentMax = absent.getByRole('button', { name: /^Max :.*Intermédiaire/ });
    const absentReset = absent.getByRole('button', { name: /remettre à zéro.*Intermédiaire/ });
    await expect(absentMax).toBeDisabled();
    await expect(absentReset).toBeDisabled();
    for (const width of [1440, 390, 360]) {
        await page.setViewportSize({ width, height: 900 });
        for (const [family, image] of [[/Sonde/, /probe__basic.webp$/], [/Chasseur de patrouille/, /fighter__basic.webp$/]]) {
            const art = table.getByRole('rowheader', { name: family }).locator('img');
            await expect(art).toBeVisible();
            await expect(art).toHaveAttribute('src', image);
        }
        const sizes = await table.locator('.fleet-composition-control').evaluateAll(controls => controls.map(control => {
            const field = control.querySelector('input').getBoundingClientRect();
            const arrow = control.querySelector('button').getBoundingClientRect();
            return {
                fits: Math.abs(field.top - arrow.top) < 0.5 && Math.abs(field.bottom - arrow.bottom) < 0.5,
                hitArea: arrow.height >= 44 && arrow.width >= 24,
            };
        }));
        expect(sizes).toEqual(Array.from({ length: 6 }, () => ({ fits: true, hitArea: true })));
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
    }
    const firstSteps = page.locator('details[data-controller~="first-steps-guide"][open] summary');
    if (await firstSteps.count()) await firstSteps.click();
    const basic = ship(table, 'basic');
    await form.getByRole('button', { name: 'Tout sélectionner' }).press('Enter');
    await expect(basic).toHaveValue('7');
    await expect(form.locator('[data-fleet-quantity-target="points"]')).toHaveText('210');
    await basic.fill('2');
    await ship(table, 'intermediate').fill('2');
    const maximum = table.getByRole('button', { name: /maximum de Chasseur d’assaut orbital · Supérieur/ });
    await ship(table, 'superior').focus();
    await page.keyboard.press('Tab');
    await expect(maximum).toBeFocused();
    expect(await maximum.evaluate(el => el.matches(':focus-visible') && getComputedStyle(el).outlineStyle !== 'none')).toBe(true);
    await page.keyboard.press('Enter');
    await expect(ship(table, 'superior')).toHaveValue('3');
    await expect(basic).toHaveValue('2');
    await expect(ship(table, 'intermediate')).toHaveValue('2');
    expect((await new AxeBuilder({ page }).include('.fleet-composition-table').analyze()).violations).toEqual([]);

    const recap = form.getByRole('complementary', { name: 'Récapitulatif de mission' });
    const capacity = recap.locator('[data-fleet-preview-target="freightCapacity"]');
    await expect(capacity).toHaveText('1 839 avant devis');
    await expect(recap.getByRole('button', { name: /Choisir la destination/ })).toBeVisible();
    await expect(form.getByRole('button', { name: /Choisir la destination/ })).toHaveCount(1);
    await form.getByRole('button', { name: /Choisir la destination/ }).click();
    const destination = form.getByRole('heading', { name: 'Choisissez la destination' });
    await expect(destination).toBeFocused();
    await form.getByLabel('Destination personnalisée', { exact: true }).check();
    const quoteFromJs = page.waitForResponse(async response => {
        if (new URL(response.url()).pathname !== '/flottes/estimer' || !response.ok()) return false;
        const quote = await response.json();
        return quote.composition.fighter?.superior === 3;
    });
    await form.locator('[name="coordinates"]').fill(coordinates);
    const quoted = await (await quoteFromJs).json();
    expect(quoted.composition).toEqual({ fighter: { basic: 2, intermediate: 2, superior: 3 } });
    expect(quoted.ship_adjusted).toBe(false);
    const quotedCapacity = new Intl.NumberFormat('fr-FR').format(Math.floor(quoted.freight_capacity)).replaceAll(' ', ' ');
    await expect(capacity).toHaveText(quotedCapacity);
    const duration = recap.locator('[data-fleet-preview-target="duration"]');
    const arrival = recap.locator('[data-fleet-preview-target="arrival"]');
    await expect(recap.getByRole('heading', { name: 'Estimation du trajet' })).toBeHidden();
    const timezone = await page.locator('body').getAttribute('data-timezone');
    const formatArrival = instant => new Intl.DateTimeFormat('fr-FR', {
        dateStyle: 'short', timeStyle: 'medium', timeZone: timezone,
    }).format(new Date(instant)) + ' · ' + timezone;
    await expect(duration).toHaveText(`${Math.floor(quoted.seconds / 3600)} h ${Math.floor(quoted.seconds % 3600 / 60)} min ${quoted.seconds % 60} s`);
    await expect(arrival).toHaveText(formatArrival(quoted.arrival_at));
    await form.locator('[name="coordinates"]').fill('');
    await expect(duration).toHaveText('—');
    await expect(capacity).toHaveText('1 839 avant devis');
    await expect(arrival).toHaveText('—');
    await form.locator('[name="coordinates"]').fill(coordinates);
    await expect(duration).not.toHaveText('—');
    await form.getByRole('button', { name: /Vérifier la mission/ }).click();
    await expect(form.getByRole('heading', { name: 'Confirmez votre mission' })).toBeFocused();
    const reviewTable = form.locator('[data-fleet-wizard-target="summary"]').getByRole('table', { name: 'Composition', exact: true });
    await expect(recap.locator('[data-fleet-quantity-target="points"]')).toBeVisible();
    await expect(reviewTable).toBeVisible();
    await expect(reviewTable.getByRole('columnheader')).toHaveText(['Unité', 'Rang', 'Quantité']);
    await expect(reviewTable.getByRole('row')).toHaveCount(4);
    for (const [name, rank, quantity] of [
        ['Chasseur de patrouille', 'Basique', '2'],
        ['Chasseur multirôle', 'Intermédiaire', '2'],
        ['Chasseur d’assaut orbital', 'Supérieur', '3'],
    ]) {
        const row = reviewTable.getByRole('row').filter({ has: page.getByRole('rowheader', { name, exact: true }) });
        await expect(row.getByRole('cell')).toHaveText([rank, quantity]);
    }

    await expect(recap.getByRole('button', { name: /Envoyer la flotte/ })).toBeVisible();
    await expect(recap.getByRole('heading', { name: 'Estimation du trajet' })).toBeVisible();

    const native = await browser.newContext({ baseURL, javaScriptEnabled: false, storageState: await page.context().storageState() });
    try {
        const plain = await native.newPage();
        async function nativeQuote(superior) {
            await plain.goto(prepare);
            const nativeForm = plain.locator('.fleet-form form');
            const nativeTable = nativeForm.getByRole('table', { name: /Légers/ });
            for (const [tier, quantity] of [['basic', '2'], ['intermediate', '2'], ['superior', superior]]) {
                await ship(nativeTable, tier).fill(quantity);
            }
            await plain.getByLabel('Destination personnalisée', { exact: true }).check();
            await plain.locator('[name="coordinates"]').fill(coordinates);
            await expect(nativeForm).toHaveAttribute('action', '/flottes/envoyer');
            // Garder l'encodage et le bouton HTML natifs, mais soumettre uniquement à l'estimation.
            // L'action mutatrice n'est jamais appelée par cette recette.
            await nativeForm.evaluate(element => element.setAttribute('action', '/flottes/estimer'));
            const [response] = await Promise.all([
                plain.waitForResponse(result => new URL(result.url()).pathname === '/flottes/estimer', { timeout: 12000 }),
                nativeForm.getByRole('button', { name: /Envoyer la flotte/ }).click(),
            ]);
            expect(response.ok()).toBe(true);
            const values = new URLSearchParams(response.request().postData());
            expect([...values.keys()].filter(key => key.startsWith('ships[')).sort()).toEqual([
                'ships[fighter][basic]', 'ships[fighter][intermediate]', 'ships[fighter][superior]', 'ships[probe]',
            ]);
            return response.json();
        }
        const ranks = { fighter: { basic: 2, intermediate: 2, superior: 3 } };
        expect(await nativeQuote('3')).toMatchObject({ composition: ranks, ship_adjusted: false });
        expect(await nativeQuote('4')).toMatchObject({ composition: ranks, ship_adjusted: true });
    } finally {
        await native.close();
    }

    runIsolatedSql(project, "UPDATE fleet_ship SET quantity=0 WHERE fleet_id=" + fleet + " AND slug='fighter' AND tier='superior'");
    runIsolatedSql(project, "INSERT INTO fleet_ship(fleet_id,slug,tier,quantity) VALUES (" + fleet + ",'probe','intermediate',2)");
    const quoteAfterLoss = page.waitForResponse(async response => {
        if (new URL(response.url()).pathname !== '/flottes/estimer' || !response.ok()) return false;
        const quote = await response.json();
        return quote.ship_available.fighter.superior === 0 && quote.ship_available.probe.intermediate === 2;
    });
    await form.getByRole('button', { name: 'Estimer le trajet', exact: true }).click();
    await quoteAfterLoss;
    await form.getByRole('button', { name: 'Modifier la destination', exact: true }).click();
    await form.getByRole('button', { name: 'Retour à la composition', exact: true }).click();
    const depleted = table.locator('input[data-ship-type="fighter"][data-ship-tier="superior"]');
    await expect(depleted).toBeDisabled();
    await expect(depleted).not.toHaveAttribute('name', /.+/);
    await expect(maximum).toBeDisabled();
    await expect(table.getByRole('row', { name: /Chasseur de patrouille/ }).locator('[data-fleet-stock-value]').last()).toHaveText('(0)');
    await expect(basic).toHaveValue('2');
    await expect(ship(table, 'intermediate')).toHaveValue('2');
    await expect(absent.locator('[data-fleet-stock-value]')).toHaveText('(2)');
    await expect(absent.getByRole('spinbutton')).toBeEnabled();
    await expect(absent.getByRole('spinbutton')).toHaveAttribute('name', 'ships[probe][intermediate]');
    await expect(absentMax).toBeEnabled();
    const probeBasic = table.locator('input[data-ship-type="probe"][data-ship-tier="basic"]');
    await expect(probeBasic).toHaveAttribute('name', 'ships[probe][basic]');
    await probeBasic.fill('1');
    // Une ancienne estimation peut répondre pendant le clic sur Max. Filtrer
    // sur les champs de la requête avant de lire la réponse du devis attendu.
    const quoteWithBothProbeRanks = page.waitForResponse(response => {
        const request = response.request();
        if (new URL(response.url()).pathname !== '/flottes/estimer' || request.method() !== 'POST' || !response.ok()) {
            return false;
        }
        const payload = request.postData() ?? '';
        return /Content-Disposition: form-data; name="ships\[probe\]\[basic\]"\r\n\r\n1\r\n/.test(payload)
            && /Content-Disposition: form-data; name="ships\[probe\]\[intermediate\]"\r\n\r\n2\r\n/.test(payload);
    }, { timeout: 12000 }).then(response => response.json());
    const [reactivated] = await Promise.all([quoteWithBothProbeRanks, absentMax.click()]);
    expect(reactivated.composition).toEqual({ probe: { basic: 1, intermediate: 2 }, fighter: { basic: 2, intermediate: 2 } });
    await expect(absent.getByRole('spinbutton')).toHaveValue('2');

    runIsolatedSql(project, "UPDATE fleet_ship SET quantity=0 WHERE fleet_id=" + fleet + " AND slug='probe' AND tier='intermediate'");
    await form.getByRole('button', { name: /Choisir la destination/ }).click();
    await form.getByRole('button', { name: /Vérifier la mission/ }).click();
    const quoteWithoutSibling = page.waitForResponse(async response => {
        if (new URL(response.url()).pathname !== '/flottes/estimer' || !response.ok()) return false;
        const quote = await response.json();
        return quote.ship_available.probe.intermediate === 0 && quote.composition.probe?.basic === 1;
    }, { timeout: 12000 });
    await form.getByRole('button', { name: 'Estimer le trajet', exact: true }).click();
    expect((await (await quoteWithoutSibling).json()).composition.probe).toEqual({ basic: 1 });
    await form.getByRole('button', { name: 'Modifier la destination', exact: true }).click();
    await form.getByRole('button', { name: 'Retour à la composition', exact: true }).click();
    await expect(absent.getByRole('spinbutton')).toBeDisabled();
    await expect(absent.getByRole('spinbutton')).not.toHaveAttribute('name', /.+/);
    await expect(probeBasic).toHaveAttribute('name', 'ships[probe]');
    await expect(probeBasic).toHaveValue('1');
    const payload = await form.evaluate(element => Object.fromEntries(new FormData(element)));
    expect(payload['ships[probe]']).toBe('1');
    expect(Object.hasOwn(payload, 'ships[probe][intermediate]')).toBe(false);
    expect(Number(queryIsolatedSql(project, 'SELECT COUNT(*) FROM fleet WHERE player_universe_id=' + owner + " AND status<>'idle'"))).toBe(0);
});

test('Le récapitulatif suit la composition sous la barre de ressources', async ({ page }) => {
    const { fleet, project } = await seed(page);
    await page.setViewportSize({ width: 1920, height: 915 });
    runIsolatedSql(project, `INSERT INTO fleet_ship (fleet_id,slug,tier,quantity) VALUES (${fleet},'transport','basic',5)`);
    await page.goto('/flottes/preparer');
    await expect(page.locator('.first-steps-popup-enhanced > summary')).toHaveAttribute('aria-expanded', 'false');
    const recap = page.getByRole('complementary', { name: 'Récapitulatif de mission' });
    const gap = () => recap.evaluate(panel => panel.getBoundingClientRect().top
        - document.querySelector('.resource-event-stack').getBoundingClientRect().bottom);
    await page.evaluate(() => window.scrollTo({ top: document.documentElement.scrollHeight, behavior: 'instant' }));
    await expect.poll(gap).toBeCloseTo(16, 0);
    await expect(recap.getByRole('heading')).toBeInViewport({ ratio: 1 });
    await expect(recap.getByRole('button', { name: /Choisir la destination/ })).toBeInViewport({ ratio: 1 });
    await page.screenshot({ path: test.info().outputPath('recapitulatif-bas-de-page.png'), animations: 'disabled' });

    const families = ['interceptor', 'corvette', 'frigate', 'destroyer', 'cruiser', 'battleship', 'bomber', 'capital', 'colony_ship'];
    const stocks = families.map(slug => `(${fleet},'${slug}','basic',12)`);
    runIsolatedSql(project, 'INSERT INTO fleet_ship (fleet_id,slug,tier,quantity) VALUES ' + stocks.join(','));
    await page.goto('/flottes/preparer');

    for (const [width, height] of [[1920, 1080], [768, 900], [390, 844], [320, 680]]) {
        await page.setViewportSize({ width, height });
        await expect(recap).toBeVisible();
        const totals = await recap.locator('.core-fleet-recap-total').evaluate(panel => {
            const count = panel.firstElementChild.getBoundingClientRect();
            const points = panel.lastElementChild.getBoundingClientRect();
            const style = getComputedStyle(panel);
            return {
                gap: points.left - count.right,
                centerOffset: (points.top + points.bottom - count.top - count.bottom) / 2,
                rightInset: panel.getBoundingClientRect().right - points.right,
                padding: parseFloat(style.paddingRight) + parseFloat(style.borderRightWidth),
            };
        });
        expect(totals.gap).toBeGreaterThan(0);
        expect(Math.abs(totals.centerOffset)).toBeLessThan(1);
        expect(totals.rightInset).toBeCloseTo(totals.padding, 0);
        const start = await page.locator('.core-fleet-composition-layout').evaluate(layout =>
            layout.getBoundingClientRect().top + window.scrollY);
        for (const distance of [80, 240]) {
            await page.evaluate(y => window.scrollTo({ top: y, behavior: 'instant' }), start + distance);
            await expect.poll(gap).toBeCloseTo(width >= 1200 ? 16 : 8, 0);
        }
        if (width <= 390) {
            const toggle = page.locator('.resource-toggle');
            // Cliquer à l’écran sans demander au navigateur de défiler vers le bouton sticky.
            const box = await toggle.boundingBox();
            for (const expanded of ['true', 'false']) {
                await page.mouse.click(box.x + box.width / 2, box.y + box.height / 2);
                await expect(toggle).toHaveAttribute('aria-expanded', expanded);
                await expect.poll(gap).toBeCloseTo(8, 0);
            }
        }
        const next = recap.getByRole('button', { name: /Choisir la destination/ });
        await next.focus();
        await expect(next).toBeFocused();
        await next.click({ trial: true });
    }
});

test('Flotte de l’empire : effectifs cumulés par famille et par rang en lecture seule', async ({ page }) => {
    const { fleet, project, owner } = await seed(page);
    const second = Number(queryIsolatedSql(project, 'SELECT id FROM planet WHERE owner_id=' + owner + ' AND id<>(SELECT home_planet_id FROM fleet WHERE id=' + fleet + ') LIMIT 1'));
    runIsolatedSql(project, `INSERT INTO fleet (player_universe_id,home_planet_id,status,mission,speed_ratio,cargo,reserved_fuel,orbit_fuel,orbit_duration_seconds,travel_seconds,dispatch_token) VALUES (${owner},${second},'returning','transport',1,'{}',0,0,0,60,'recap')`);
    const returning = Number(queryIsolatedSql(project, "SELECT id FROM fleet WHERE dispatch_token='recap'"));
    runIsolatedSql(project, `INSERT INTO fleet_ship(fleet_id,slug,tier,quantity) VALUES (${returning},'stealth_fighter','basic',1),(${returning},'interceptor','basic',1),(${returning},'fighter','basic',9)`);
    await page.goto('/planetes?view=table');
    const link = page.getByRole('link', { name: 'Flotte de l’empire', exact: true });
    await link.focus();
    await page.keyboard.press('Enter');
    await expect(page).toHaveURL(/\/planetes\/flotte$/);
    await expect(link).toHaveAttribute('aria-current', 'page');
    await expect(page.locator('.sidebar nav a.active')).toHaveText('Planètes');
    await expect(page.locator('.mobile-bottom-nav a[aria-current="page"]')).toHaveText('Planètes');
    await expect(page.getByRole('navigation', { name: 'Navigation des flottes' })).toHaveCount(0);
    const table = page.getByRole('table', { name: 'Effectifs par rang' });
    for (const width of [1920, 768, 390, 320]) {
        await page.setViewportSize({ width, height: 900 });
        await expect(table).toBeVisible();
        await expect(table.locator('th[scope=rowgroup]')).toHaveText(['Légers', 'Espionnage']);
        await expect(table.locator('th[scope=row]')).toHaveText(['Chasseur de patrouille', 'Intercepteur atmosphérique', 'Chasseur furtif', 'Sonde de reconnaissance']);
        await expect(table.getByRole('row', { name: /Chasseur de patrouille/ }).getByRole('cell')).toHaveText(['21', '6', '4']);
        await expect(table.locator('input, button')).toHaveCount(0);
        const clipped = await table.locator('th, td').evaluateAll(cells =>
            cells.filter(cell => cell.scrollWidth > cell.clientWidth + 1).map(cell => cell.textContent.trim())
        );
        expect(clipped, `Cellules trop étroites à ${width} px`).toEqual([]);
        await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth), `Largeur de la page à ${width} px`).toBeLessThanOrEqual(width);
    }
    await page.reload();
    await expect(page.getByText('36 unités au total')).toBeVisible();
    await page.goBack();
    await expect(page).toHaveURL(/\/planetes\?view=table$/);
    await page.setViewportSize({ width: 1920, height: 1080 });
    await link.click();
    await expect(page).toHaveURL(/\/planetes\/flotte$/);
    await expect(page.locator('body')).toHaveClass(/\bnav-ready\b/);
    await page.getByLabel('Choisir une colonie').selectOption(String(second));
    await expect(page).toHaveURL(new RegExp('/planetes/flotte\\?colony=' + second + '$'));
    await expect(page.getByLabel('Choisir une colonie')).toHaveValue(String(second));
    await expect(page.getByText('36 unités au total')).toBeVisible();
    await page.goto('/flottes');
    await expect(page.locator('nav[aria-label="Navigation des flottes"] a', { hasText: 'Flotte de l’empire' })).toHaveCount(0);
});
