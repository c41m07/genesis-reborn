import { test, expect } from './support/isolated-test.mjs';
import { queryIsolatedSql, runIsolatedSql } from './support/game-fixtures.mjs';

const root = '/admin/events/northpol';

async function login(page, email, password) {
    await page.goto('/connexion');
    await page.getByLabel('Adresse email').fill(email);
    await page.getByLabel('Mot de passe', { exact: true }).fill(password);
    await page.getByRole('button', { name: /Connexion/ }).click();
    await expect(page).toHaveURL(/univers$/);
}

test('Northpol admin : onglets, aperçu privé et enregistrement sans armer les vagues', async ({ page, browser, baseURL }, info) => {
    test.setTimeout(110000);
    const project = process.env.BROWSER_ROUTER;
    const suffix = crypto.randomUUID().slice(0, 8);
    const email = 'northpol-admin-' + suffix + '@example.test';
    const password = crypto.randomUUID() + 'aA1!';
    await page.goto('/inscription');
    await page.getByLabel('Adresse email').fill(email);
    await page.getByLabel('Nom de commandant').fill('NPA-' + suffix);
    await page.getByLabel('Mot de passe (12 caractères minimum)', { exact: true }).fill(password);
    await page.getByLabel('Confirmer le mot de passe').fill(password);
    await page.getByRole('button', { name: 'Créer mon compte' }).click();
    await expect(page).toHaveURL(/connexion/);
    await login(page, email, password);
    await page.goto(root);
    await expect(page).toHaveURL(/acces-refuse/);
    runIsolatedSql(project, "UPDATE player SET roles=JSON_ARRAY('ROLE_ADMIN') WHERE email='" + email + "'");
    await page.context().clearCookies();
    await login(page, email, password);

    const universe = String(queryIsolatedSql(project, "SELECT id FROM universe WHERE slug='omega-1'"));
    const system = String(queryIsolatedSql(project, 'SELECT MIN(s.id) FROM solar_system s JOIN galaxy g ON g.id=s.galaxy_id WHERE g.universe_id=' + Number(universe)));
    const day = new Date(Date.now() + 14 * 86400000).toISOString().slice(0, 10);
    await page.setViewportSize({ width: 1920, height: 1080 });
    await page.goto('/admin/events');
    const seasonal = page.getByRole('navigation', { name: 'Événements saisonniers' });
    await seasonal.getByRole('link', { name: 'Calendrier de l’Avent' }).click();
    await expect(page).toHaveURL(/\/admin\/events\/avent$/);
    await expect(seasonal.getByRole('link', { name: 'Calendrier de l’Avent' })).toHaveAttribute('aria-current', 'page');
    await seasonal.getByRole('link', { name: 'Défense de Northpol' }).click();

    await page.getByLabel('Univers', { exact: true }).selectOption(universe);
    await page.getByRole('button', { name: 'Afficher les systèmes' }).click();
    await page.getByLabel('Système de rendez-vous').selectOption(system);
    await page.getByLabel('Premier jour des vagues').fill(day);
    await page.getByRole('button', { name: 'Vérifier le calendrier' }).click();
    await expect(page).toHaveURL(/\/northpol\/apercu\/[a-f0-9]{32}$/);
    const old = page.url();
    await expect(page.locator('[data-northpol-wave]')).toHaveCount(12);
    await expect(page.getByRole('columnheader', { name: '12:30' })).toBeVisible();
    await expect(page.getByRole('columnheader', { name: '20:30' })).toBeVisible();
    await expect(page.getByRole('region', { name: 'Convoi de récompenses' })).toContainText('00:00');
    await expect(page.getByRole('button', { name: /publier/i })).toHaveCount(0);
    expect(Number(queryIsolatedSql(project, 'SELECT COUNT(*) FROM northpol_edition'))).toBe(0);
    await page.screenshot({ path: info.outputPath('admin-northpol-1920.png'), fullPage: true });

    await page.getByRole('link', { name: 'Modifier', exact: true }).click();
    await expect(page.getByLabel('Premier jour des vagues')).toHaveValue(day);
    await expect(page.getByLabel('Système de rendez-vous')).toHaveValue(system);
    await page.getByRole('button', { name: 'Vérifier le calendrier' }).click();
    await expect(page).not.toHaveURL(old);
    const preview = page.url();
    expect((await page.request.get(old, { maxRedirects: 0 })).status()).toBe(404);
    const rejected = await page.request.post(preview, { form: { _token: 'invalid' }, maxRedirects: 0 });
    expect(rejected.status()).toBe(302);
    expect(rejected.headers().location).toBe('/acces-refuse');
    expect(Number(queryIsolatedSql(project, 'SELECT COUNT(*) FROM northpol_edition'))).toBe(0);

    // Charger l’aperçu avec la même session, mais sans JavaScript, puis valider au clavier.
    const native = await browser.newContext({
        baseURL, javaScriptEnabled: false, viewport: { width: 390, height: 844 },
        storageState: await page.context().storageState(),
    });
    try {
        const mobile = await native.newPage();
        await mobile.goto(preview);
        await expect(mobile.locator('[data-northpol-wave]')).toHaveCount(12);
        await expect.poll(() => mobile.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390);
        await mobile.screenshot({ path: info.outputPath('admin-northpol-390.png'), fullPage: true });
        await mobile.getByRole('button', { name: 'Enregistrer le brouillon' }).press('Enter');
        await expect(mobile.getByText('Brouillon privé enregistré pour', { exact: false })).toContainText('Aucune vague n’a été programmée.');
        expect((await mobile.request.get(preview, { maxRedirects: 0 })).status()).toBe(404);
    } finally {
        await native.close();
    }

    expect(Number(queryIsolatedSql(project, 'SELECT COUNT(*) FROM northpol_edition WHERE published_at IS NULL AND reward_packages IS NULL'))).toBe(1);
    expect(Number(queryIsolatedSql(project, 'SELECT COUNT(*) FROM northpol_wave WHERE work_token IS NULL'))).toBe(12);
    expect(Number(queryIsolatedSql(project, "SELECT COUNT(*) FROM outbox_message WHERE kind LIKE 'northpol_%'"))).toBe(0);
    expect(Number(queryIsolatedSql(project, "SELECT COUNT(*) FROM admin_audit_log WHERE action='northpol_draft_prepared'"))).toBe(1);
});
