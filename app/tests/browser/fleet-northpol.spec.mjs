import { test, expect } from './support/isolated-test.mjs';
import { queryIsolatedSql, runIsolatedSql } from './support/game-fixtures.mjs';

const waiting = 'Arrivée à Northpol. En attente de la résolution de la vague.';

async function joinTestUniverse(page) {
    const suffix = crypto.randomUUID().slice(0, 8);
    const email = 'northpol-' + suffix + '@example.test';
    const password = crypto.randomUUID() + '!Aa1';
    await page.goto('/inscription');
    await page.getByLabel('Adresse email').fill(email);
    await page.getByLabel('Nom de commandant').fill('Northpol-' + suffix);
    await page.getByLabel('Mot de passe (12 caractères minimum)', { exact: true }).fill(password);
    await page.getByLabel('Confirmer le mot de passe').fill(password);
    await page.getByRole('button', { name: 'Créer mon compte' }).click();
    await expect(page).toHaveURL(/connexion/);
    await page.getByLabel('Adresse email').fill(email);
    await page.getByLabel('Mot de passe', { exact: true }).fill(password);
    await page.getByRole('button', { name: /Connexion/ }).click();
    await page.locator('article.universe-card').filter({ has: page.getByRole('heading', { name: /Omega/ }) }).getByRole('button').click();
    await expect(page).toHaveURL(/planetes\/\d+$/);
    return Number(new URL(page.url()).pathname.split('/').pop());
}

function preparePublishedBoard(project, origin) {
    // L'intégration PHP teste la publication. Ici, une édition future synthétique
    // rend le parcours navigateur reproductible sans attendre le jour de l'événement.
    runIsolatedSql(project, `
        UPDATE planet_resource
        SET current_stock = 5000, last_updated_at = UTC_TIMESTAMP()
        WHERE planet_id = ${origin} AND resource_type = 'hydrogen'
    `);
    runIsolatedSql(project, `
        INSERT INTO fleet (player_universe_id, home_planet_id, status, mission, speed_ratio,
                           cargo, reserved_fuel, orbit_fuel, orbit_duration_seconds, travel_seconds, dispatch_token)
        SELECT p.owner_id, p.id, 'idle', 'idle', 1, '{}', 0, 0, 0, 0, ''
        FROM planet p WHERE p.id = ${origin}
          AND NOT EXISTS (SELECT 1 FROM fleet f WHERE f.home_planet_id = p.id AND f.status = 'idle')
    `);
    runIsolatedSql(project, `
        INSERT INTO fleet_ship (fleet_id, slug, tier, quantity)
        SELECT id, 'fighter', 'basic', 320 FROM fleet
        WHERE home_planet_id = ${origin} AND status = 'idle'
        ON DUPLICATE KEY UPDATE quantity = 320
    `);
    runIsolatedSql(project, `
        INSERT INTO northpol_edition (published_at, starts_at, dispatch_at, delivery_at, universe_id, destination_system_id)
        SELECT UTC_TIMESTAMP(), UTC_DATE() + INTERVAL 2 DAY + INTERVAL 690 MINUTE,
               UTC_DATE() + INTERVAL 8 DAY + INTERVAL 8 HOUR, UTC_DATE() + INTERVAL 8 DAY + INTERVAL 23 HOUR,
               m.universe_id, p.solar_system_id
        FROM planet p JOIN player_universe m ON m.id = p.owner_id WHERE p.id = ${origin}
    `);
    const edition = Number(queryIsolatedSql(project, `
        SELECT e.id FROM northpol_edition e JOIN planet p ON p.solar_system_id = e.destination_system_id
        WHERE p.id = ${origin}
    `));
    expect(edition).toBeGreaterThan(0);

    const times = Array.from({ length: 12 }, (_, i) => {
        const starts = 'starts_at + INTERVAL ' + (Math.floor(i / 2) * 24 + i % 2 * 8) + ' HOUR';
        return `SELECT id, ${i + 1}, ${starts}, ${starts} + INTERVAL 10 MINUTE, UUID() FROM northpol_edition WHERE id = ${edition}`;
    });
    runIsolatedSql(project, `
        INSERT INTO northpol_wave (edition_id, wave_number, starts_at, ends_at, work_token)
        ${times.join(' UNION ALL ')}
    `);
    return edition;
}

function makeArrivalDue(project, fleet) {
    // Avancer en une fois les horloges techniques de ce seul départ. Le relais
    // et Messenger traitent ensuite le vrai jeton, sans fabriquer l'état d'attente.
    runIsolatedSql(project, `
        UPDATE fleet f JOIN northpol_flight receipt ON receipt.fleet_id = f.id
        SET f.departure_at = UTC_TIMESTAMP() - INTERVAL (f.travel_seconds + 2) SECOND,
            f.arrival_at = UTC_TIMESTAMP() - INTERVAL 2 SECOND,
            receipt.due_at = UTC_TIMESTAMP() - INTERVAL 2 SECOND
        WHERE f.id = ${fleet} AND f.mission = 'northpol_defense' AND f.status = 'traveling'
    `);
    runIsolatedSql(project, `
        UPDATE outbox_message SET due_at = UTC_TIMESTAMP() - INTERVAL 2 SECOND
        WHERE kind = 'northpol_fleet' AND target_id = ${fleet}
    `);
    runIsolatedSql(project, `
        INSERT INTO outbox_message (kind, target_id, token, due_at)
        SELECT 'northpol_fleet', f.id, f.dispatch_token, f.arrival_at FROM fleet f
        WHERE f.id = ${fleet} AND f.status = 'traveling'
          AND NOT EXISTS (SELECT 1 FROM outbox_message m
                          WHERE m.kind = 'northpol_fleet' AND m.target_id = f.id AND m.token = f.dispatch_token)
    `);
}

async function expectNoPageOverflow(page) {
    await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBeLessThanOrEqual(2);
}

test('Northpol : devis au clavier sur mobile, départ unique et arrivée visible', async ({ page, browser, baseURL }, info) => {
    const project = process.env.BROWSER_ROUTER;
    const origin = await joinTestUniverse(page);
    const edition = preparePublishedBoard(project, origin);
    const boardPath = '/evenements/northpol/' + edition;
    const flightPath = boardPath + '/flotte';

    await page.setViewportSize({ width: 1920, height: 1080 });
    runIsolatedSql(project, `UPDATE northpol_wave SET work_plan=JSON_OBJECT('raiders',
        JSON_ARRAY(JSON_OBJECT('slug','fighter','tier','basic','quantity',12)), 'seed',347123)
        WHERE edition_id = ${edition} AND wave_number = 1`);
    await page.goto('/evenements');
    await expect(page.getByRole('link', { name: 'Ouvrir le tableau de défense', exact: true })).toBeVisible();
    await page.locator('.event-drawer summary').press('Enter');
    await page.getByRole('link', {name:'Voir la flotte pirate', exact:true}).press('Enter');
    await expect(page.locator('#northpol-detection')).toContainText('12 × Chasseur de patrouille');
    await expect(page.getByRole('heading', { level: 1, name: 'Défense de Northpol' })).toBeVisible();
    await expect(page.locator('.northpol-wave')).toHaveCount(12);
    await expect(page.getByRole('region', { name: 'Progression de la défense' })).toContainText('Objectif : 9 victoires');
    await expectNoPageOverflow(page);
    await page.screenshot({ path: info.outputPath('northpol-1920.png'), fullPage: true, animations: 'disabled' });

    const context = await browser.newContext({
        baseURL, javaScriptEnabled: false, viewport: { width: 390, height: 844 },
        storageState: await page.context().storageState(),
    });
    try {
        const mobile = await context.newPage();
        await mobile.goto(boardPath);
        await expectNoPageOverflow(mobile);
        await mobile.screenshot({ path: info.outputPath('northpol-390.png'), fullPage: true, animations: 'disabled' });
        await mobile.getByRole('link', { name: 'Préparer une flotte', exact: true }).press('Enter');
        await expect(mobile.getByRole('heading', { level: 1, name: 'Préparer une flotte' })).toBeVisible();
        const ship = mobile.locator('input[name="ships[fighter][basic]"]');
        await expect(ship).toHaveAccessibleName(/Quantité · .* · Basique/);
        await ship.press('ArrowUp');
        await expect(ship).toHaveValue('1');
        const duration = mobile.getByLabel('Durée d’orbite (heures)');
        await duration.fill('3');
        await mobile.getByRole('button', { name: 'Vérifier le trajet', exact: true }).press('Enter');
        await expect(mobile.getByRole('region', { name: 'Confirmer le départ' })).toContainText('Fin de l’orbite de 3 h');
        await mobile.getByRole('button', {name:'Modifier la composition ou le trajet'}).press('Enter');
        await expect(ship).toHaveValue('1');
        await expect(duration).toHaveValue('3');
        await duration.fill('0');
        await mobile.getByRole('button', { name: 'Vérifier le trajet', exact: true }).press('Enter');
        const review = mobile.getByRole('region', { name: 'Confirmer le départ' });
        await expect(review).toBeVisible();
        await expect(review).toContainText('Carburant aller-retour');
        await expect(review).toContainText('Basique × 1');
        await expectNoPageOverflow(mobile);
        await mobile.screenshot({ path: info.outputPath('northpol-devis-390.png'), fullPage: true, animations: 'disabled' });

        const idleFighters = () => queryIsolatedSql(project, `
            SELECT fs.quantity FROM fleet_ship fs JOIN fleet f ON f.id = fs.fleet_id
            WHERE f.home_planet_id = ${origin} AND f.status = 'idle' AND fs.slug = 'fighter' AND fs.tier = 'basic'
        `);
        expect(idleFighters()).toBe('320');
        const countFlights = () => queryIsolatedSql(project, 'SELECT COUNT(*) FROM northpol_flight');
        expect(countFlights()).toBe('0');
        const [departure] = await Promise.all([
            mobile.waitForResponse(response => response.request().method() === 'POST'
                && new URL(response.url()).pathname === flightPath),
            review.getByRole('button', { name: 'Envoyer la flotte', exact: true }).press('Enter'),
        ]);
        expect(departure.status()).toBe(303);
        await expect(mobile.getByText('Flotte envoyée pour défendre Northpol. Carburant aller-retour réservé.', { exact: true })).toBeVisible();
        expect(countFlights()).toBe('1');

        const repeated = await context.request.post(flightPath, {
            data: departure.request().postData(),
            headers: { 'content-type': 'application/x-www-form-urlencoded' },
            maxRedirects: 0,
        });
        expect(repeated.status()).toBe(303);
        expect(countFlights()).toBe('1');
        expect(idleFighters()).toBe('319');
        const fleet = Number(queryIsolatedSql(project, 'SELECT fleet_id FROM northpol_flight'));
        expect(fleet).toBeGreaterThan(0);

        await mobile.goto('/flottes?fleet=' + fleet);
        const card = mobile.locator('#fleet-' + fleet);
        await expect(card).toHaveAttribute('data-status', 'traveling');
        await expect(card).toContainText('Défense de Northpol');
        makeArrivalDue(project, fleet);
        await expect.poll(() => queryIsolatedSql(project, 'SELECT status FROM fleet WHERE id = ' + fleet), { timeout: 25000 })
            .toBe('northpol_waiting');
        await mobile.reload();
        await expect(card).toHaveAttribute('data-status', 'northpol_waiting');
        await expect(card).toContainText(waiting);
        await expect(card.locator('[data-controller~="countdown"], .fleet-recall-link')).toHaveCount(0);

        await page.goto('/planetes/' + origin);
        await expect(page.locator('[data-live-region="active-flights"] #fleet-' + fleet)).toContainText(waiting);

        await page.setViewportSize({ width: 390, height: 844 });
        await page.goto(flightPath);
        await page.getByText('Rapport de détection · Vague 1', {exact:true}).click();
        await expect(page.locator('.northpol-formation')).toContainText('12 × Chasseur de patrouille');
        const orbitShips = page.locator('input[name="ships[fighter][basic]"]');
        await orbitShips.fill('291');
        await expect(orbitShips).toHaveValue('291');
        await page.getByRole('button', { name: /Max :.*Chasseur de patrouille · Basique/ }).press('Enter');
        await expect(orbitShips).toHaveValue('319');
        await expectNoPageOverflow(page);
        const headers = page.locator('.event-ship-table thead th');
        expect(await headers.evaluateAll(cells => cells.every(cell => cell.scrollWidth <= cell.clientWidth + 1))).toBe(true);
        expect(await orbitShips.evaluate(input => {
            const style = getComputedStyle(input);
            const context = document.createElement('canvas').getContext('2d');
            context.font = style.fontSize + ' ' + style.fontFamily;
            const available = input.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);
            return available >= context.measureText(input.value).width;
        })).toBe(true);
        await orbitShips.fill('1');
        const nextStep = page.getByRole('button', {name:'Choisir la destination'});
        await nextStep.press('Enter');
        await page.getByRole('button', {name:'Retour à la composition'}).press('Enter');
        await expect(orbitShips).toHaveValue('1');
        await nextStep.press('Enter');
        await page.getByLabel('Durée d’orbite (heures)').fill('72');
        await page.getByRole('button', { name: 'Vérifier le trajet' }).click();
        const orbit = page.getByRole('region', { name: 'Confirmer le départ' });
        await expect(orbit).toContainText('Vagues pendant votre orbite : 1');
        await orbit.getByRole('button', { name: 'Envoyer la flotte' }).click();
        await expect(page.getByText('Flotte envoyée vers Northpol. Carburant du trajet et de l’orbite réservé.')).toBeVisible();
        const orbiter = Number(queryIsolatedSql(project, 'SELECT MAX(fleet_id) FROM northpol_flight'));
        expect(orbiter).toBeGreaterThan(fleet);
        makeArrivalDue(project, orbiter);
        await expect.poll(() => queryIsolatedSql(project, 'SELECT status FROM fleet WHERE id = ' + orbiter), { timeout: 25000 }).toBe('orbiting');
        await page.goto('/flottes?fleet=' + orbiter);
        await expect(page.locator('#fleet-' + orbiter)).toContainText('EN ORBITE');
    } finally {
        await context.close();
    }
});
