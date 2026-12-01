import { test, expect } from './support/isolated-test.mjs';
import { runIsolatedSql } from './support/game-fixtures.mjs';
import AxeBuilder from '@axe-core/playwright';

async function verifyBannerLayers(banner) {
    const image = banner.locator('.pont-paysage');
    const action = banner.getByRole('link', {name:/Explorer la galaxie/});
    const narrow = banner.page().viewportSize().width <= 650;
    await expect(image).toHaveCSS('position',narrow ? 'static' : 'absolute');
    if (narrow) {
        const box = await image.boundingBox();
        expect((await banner.locator('.pont-legende').boundingBox()).y).toBeGreaterThanOrEqual(box.y + box.height);
    }
    expect(await image.evaluate(el => el.complete && el.naturalWidth > 0)).toBe(true);
    expect(await banner.evaluate(el => getComputedStyle(el,'::before').backgroundImage)).toContain('linear-gradient');
    await action.scrollIntoViewIfNeeded();
    expect(await action.evaluate(el => {
        const r = el.getBoundingClientRect();
        return el.contains(document.elementFromPoint(r.x+r.width/2,r.y+r.height/2));
    })).toBe(true);

}

test('La Vue générale validée regroupe les accès et actualise les alertes sans perdre le focus', async ({ page, browser, baseURL }, info) => {
    test.setTimeout(180000);
    const id = Date.now();
    const email = `empire-${id}@example.test`;
    const password = 'EmpireTest!2048';
    await page.goto('/inscription');
    await page.getByLabel('Adresse email').fill(email);
    await page.getByLabel('Nom de commandant').fill(`Empire-${id}`);
    await page.getByLabel('Mot de passe (12 caractères minimum)', { exact: true }).fill(password);
    await page.getByLabel('Confirmer le mot de passe').fill(password);
    await page.getByRole('button', { name: 'Créer mon compte' }).click();
    await page.getByLabel('Adresse email').fill(email);
    await page.getByLabel('Mot de passe', { exact: true }).fill(password);
    await page.getByRole('button', { name: /Connexion/ }).click();
    await page.locator('article.universe-card').first().getByRole('button').click();
    await expect(page).toHaveURL(/planetes\/\d+$/);
    const colonyUrl = page.url();
    await expect(page.locator('[data-resource-strip-target="protectionLabel"]')).toHaveText('Protégé du pillage');
    await expect(page.locator('[data-resource-strip-target="protectionTime"]')).toContainText(/j.*h.*m.*s/);
    await page.goto('/classement');
    await expect(page.locator('tr[aria-current="true"] .player-protection-shield')).toBeVisible();
    await page.goto(colonyUrl);
    const banner = page.locator('.pont-panorama');
    const scores = page.locator('.pont-empire-bloc .overview-score-detail');
    await expect(scores.locator('.empire-points')).not.toBeVisible();
    const metrics = page.locator('.pont-indicateurs');
    await expect(metrics.locator('.metric-card')).toHaveCount(4);
    await expect(metrics.locator('.metric-card small')).toHaveText(['Planètes', 'Points d’empire', 'Classement', 'Guilde']);
    await expect(page.locator('.pont-local [data-live-region="active-flights"] .badge').first()).toHaveText('0');
    const colony = Number(new URL(colonyUrl).pathname.split('/').at(-1));
    const project = process.env.BROWSER_ROUTER;
    const resourceStocks = stock => runIsolatedSql(project, `UPDATE planet_resource SET current_stock=${stock},last_updated_at=UTC_TIMESTAMP() WHERE planet_id=${colony}`);
    for (const theme of ['dark', 'light']) {
      runIsolatedSql(project, `UPDATE player SET preferences=JSON_SET(CASE WHEN JSON_TYPE(preferences)='OBJECT' THEN preferences ELSE JSON_OBJECT() END,'$.theme','${theme}') WHERE email='${email}'`);
      for (const width of [1920, 390]) {
        await page.setViewportSize({ width, height: width === 1920 ? 1080 : 844 });
        await page.goto(colonyUrl);
        await expect(page.locator('[data-live-region="overview-deadlines"]')).toContainText('Aucune échéance confirmée');
        await verifyBannerLayers(banner);
        const title = banner.locator('#pont-colonie');
        const titleSize = await title.boundingBox();
        const bannerHeight = (await banner.boundingBox()).height;
        if (width === 1920) await scores.locator('summary').click();
        else await scores.locator('summary').press('Enter');
        await expect(scores.locator('.empire-points dt')).toHaveText(['Bâtiments', 'Recherche', 'Flotte']);
        const panel = scores.locator('.overview-score-body');
        await expect(panel).toBeVisible();
        const panelBounds = await panel.boundingBox();
        const empireBounds = await page.locator('.pont-empire-bloc').boundingBox();
        expect(panelBounds.y).toBeGreaterThanOrEqual(empireBounds.y);
        expect(panelBounds.y + panelBounds.height).toBeLessThanOrEqual(empireBounds.y + empireBounds.height);
        await panel.scrollIntoViewIfNeeded();
        await expect(panel).toBeInViewport({ ratio: 1 });
        await expect(scores.locator('.empire-points dd')).toHaveCount(3);
        expect((await banner.boundingBox()).height).toBe(bannerHeight);
        expect((await title.boundingBox()).height).toBe(titleSize.height);
        await panel.screenshot({path: info.outputPath(`points-${theme}-${width}.png`), animations: 'disabled'});
        await scores.locator('summary').press('Enter');
        await expect(panel).toBeHidden();
        await page.screenshot({ path: info.outputPath(`vue-voile-calme-${theme}-${width}.png`), animations: 'disabled' });
      }
    }
    resourceStocks(999999);
    for (const theme of ['dark', 'light']) {
      runIsolatedSql(project, `UPDATE player SET preferences=JSON_SET(CASE WHEN JSON_TYPE(preferences)='OBJECT' THEN preferences ELSE JSON_OBJECT() END,'$.theme','${theme}') WHERE email='${email}'`);
      for (const width of [1920, 1440, 768, 390, 320]) {
        await page.setViewportSize({ width, height: width === 1920 ? 1080 : 1000 });
        await page.goto(colonyUrl);
        await expect(page.locator('body')).toHaveAttribute('data-theme', theme);
        const attention = page.locator('.overview-attention');
        await expect(attention).toContainText('Stockages pleins');
        const attentionBounds = await attention.boundingBox();
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
        const heroBounds = await banner.boundingBox();
        const watchBounds = await page.locator('.core-empire-watch').boundingBox();
        expect(attentionBounds.y).toBeGreaterThanOrEqual(watchBounds.y);
        expect(watchBounds.y).toBeGreaterThanOrEqual(heroBounds.y + heroBounds.height);
        const bounds = await metrics.boundingBox();
        expect(bounds.y).toBeGreaterThan(heroBounds.y + heroBounds.height);
        if (width >= 1250) expect(watchBounds.x).toBeGreaterThanOrEqual(bounds.x + bounds.width);
        for (const card of await metrics.locator('.metric-card').all()) {
            const box = await card.boundingBox();
            expect(box.y + box.height).toBeLessThanOrEqual(bounds.y + bounds.height);
            expect(box.x + box.width).toBeLessThanOrEqual(bounds.x + bounds.width);
        }
        for (const selector of ['.overview-attention', '.pont-panorama', '.scene-operations', '.pont-local', '.dashboard-journal']) {
          expect(await page.locator(selector).evaluate(el => el.scrollWidth <= el.clientWidth + 1), selector).toBe(true);
        }
        const incoming = page.locator('.pont-local .incoming-attacks');
        const flights = page.locator('.pont-local [data-live-region="active-flights"]');
        expect((await incoming.boundingBox()).y).toBeLessThan((await flights.boundingBox()).y);
        await expect(page.locator('.pont-files .operation-type')).toHaveText(['Bâtiment', 'Vaisseaux & défenses', 'Recherche commune']);
        for (const section of ['buildings', 'technologies', 'ships', 'defenses']) {
          await expect(page.locator(`.overview-queue-links a[href="/planetes/${colony}?section=${section}"]`)).toBeVisible();
        }
        if (width === 390) {
          expect((await new AxeBuilder({ page }).include('.overview-page').analyze()).violations).toEqual([]);
        }
        if (width !== 320) {
          await page.screenshot({ path: info.outputPath(`jeu-vue-generale-${theme}-${width}.png`), fullPage: true, animations: 'disabled' });
          if (width === 390) await page.screenshot({ path: info.outputPath(`jeu-vue-generale-${theme}-390-ecran.png`), animations: 'disabled' });
        }
      }
    }
    await page.setViewportSize({ width: 1440, height: 1000 });
    await page.goto(colonyUrl);
    const focused = page.locator('.overview-attention a').first();
    await focused.focus();
    expect(await focused.evaluate(el => el.matches(':focus-visible'))).toBe(true);
    resourceStocks(0);
    const refreshed = page.waitForResponse(response => response.url() === colonyUrl && response.request().headers()['x-genesis-live'] === '1');
    await page.evaluate(() => window.dispatchEvent(new CustomEvent('genesis:refresh')));
    const response = await refreshed;
    const regions = (await response.json()).regions;
    expect(regions['overview-attention']).not.toContain('Stockages pleins');
    await expect(focused).toBeFocused();
    await expect(page.locator('.overview-attention')).toBeVisible();
    await page.locator('h1').click();
    await expect(page.locator('.overview-attention')).toHaveCount(0);
    resourceStocks(999999);
    await page.evaluate(() => window.dispatchEvent(new CustomEvent('genesis:refresh')));
    await expect(page.locator('.overview-attention')).toContainText('Stockages pleins');

    await page.getByRole('link', { name: 'Ouvrir les bâtiments' }).click();
    await page.locator('#item-mine_metal-basic').getByRole('button', { name: /Améliorer .* niveau 1/ }).click();
    // Allonger uniquement la commande de cette base jetable pour vérifier un état occupé stable.
    runIsolatedSql(project, `UPDATE queue_item SET started_at=UTC_TIMESTAMP(),duration_seconds=86400 WHERE planet_id=${colony} AND queue_type='building'`);
    for (const [type, slug, level, quantity] of [['shipyard', 'battleship', 'NULL', 3], ['research', 'engineering_foundations', 2, 1]]) {
        runIsolatedSql(project, `INSERT INTO queue_item (planet_id, player_universe_id, queue_type, item_slug, tier, item_level, quantity, duration_seconds, queued_at, started_at, dispatch_token, paid_costs)
            SELECT id, owner_id, '${type}', '${slug}', 'basic', ${level}, ${quantity}, 172800, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UUID(), '{}' FROM planet WHERE id=${colony}`);
    }
    runIsolatedSql(project, `UPDATE player SET preferences=JSON_SET(preferences,'$.theme','dark') WHERE email='${email}'`);
    for (const theme of ['dark', 'light']) {
      runIsolatedSql(project, `UPDATE player SET preferences=JSON_SET(preferences,'$.theme','${theme}') WHERE email='${email}'`);
      for (const width of [1920, 390]) {
        await page.setViewportSize({ width, height: width === 1920 ? 1080 : 844 });
        await page.goto(colonyUrl);
        const queues = page.locator('.pont-files [data-queue-type]');
        await expect(queues).toHaveCount(3);
        for (const queue of await queues.all()) {
            await expect(queue.locator('.operation-name')).toBeVisible();
            await expect(queue.getByRole('progressbar')).toBeVisible();
            await expect(queue.locator('.queue-details summary')).toBeVisible();
            expect(await queue.evaluate(card => card.scrollWidth <= card.clientWidth + 1)).toBe(true);
        }
        await page.locator('.pont-files').screenshot({ path: info.outputPath(`files-${theme}-${width}.png`), animations: 'disabled' });
        await expect(page.locator('.core-empire-deadlines')).toContainText('Mine à ciel ouvert');
        await expect(page.locator('.core-empire-watch')).toContainText('Stockages pleins');
        await verifyBannerLayers(banner);
        if (width === 390) {
            expect((await new AxeBuilder({ page }).include('.pont-panorama').analyze()).violations).toEqual([]);
        }
        await page.screenshot({ path: info.outputPath(`vue-voile-echeance-${theme}-${width}.png`), animations: 'disabled' });
      }
    }
    // La recette historique de la file active reprend dans son thème initial.
    runIsolatedSql(project, `UPDATE player SET preferences=JSON_SET(preferences,'$.theme','dark') WHERE email='${email}'`);
    await page.goto(colonyUrl);
    const queue = page.locator('[data-queue-type="building"]');
    await expect(queue.locator('.operation-name')).toContainText('Mine à ciel ouvert');
    await queue.locator('.queue-details summary').press('Enter');
    await expect(queue.getByRole('link', { name: /Préparer l’annulation/ })).toBeVisible();
    for (const width of [1440, 390]) {
      await page.setViewportSize({ width, height: 1000 });
      expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
      expect(await queue.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
      await page.evaluate(() => { document.activeElement?.blur(); window.scrollTo({ top: 0, behavior: 'instant' }); });
      await page.screenshot({ path: info.outputPath(`jeu-vue-generale-file-active-${width}.png`), fullPage: true, animations: 'disabled' });
    }
    expect((await new AxeBuilder({ page }).include('.overview-page').analyze()).violations).toEqual([]);

    // Les raccourcis sont des liens natifs : accès direct et retour fonctionnent aussi sans JavaScript.
    const context = await browser.newContext({ baseURL, javaScriptEnabled: false, storageState: await page.context().storageState() });
    try {
      const plain = await context.newPage();
      await plain.goto(colonyUrl);
      await plain.getByRole('link', { name: 'Ouvrir les bâtiments' }).click();
      await expect(plain).toHaveURL(new RegExp(`/planetes/${colony}\\?section=buildings$`));
      await expect(plain.getByRole('heading', { name: 'Bâtiments.', exact: true })).toBeVisible();
      await plain.goBack();
      await expect(plain.locator('.dashboard-journal')).toBeVisible();
      await plain.reload();
      await expect(plain.locator('.overview-queue-links')).toHaveCount(3);
    } finally {
      await context.close();
    }
});
