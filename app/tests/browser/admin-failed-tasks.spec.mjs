import { test, expect } from './support/isolated-test.mjs';
import { runIsolatedSql } from './support/game-fixtures.mjs';

for (const width of [390, 1920]) {
  test(`Exploitation · retrait individuel au clavier à ${width} px`, async ({ page }) => {
    await page.setViewportSize({ width, height: width === 390 ? 900 : 1080 });
    const suffix = crypto.randomUUID().slice(0, 8);
    const reference = Number.parseInt(suffix.slice(0, 7), 16) + 1;
    const email = `failed-${suffix}@example.test`;
    const password = 'Browser-test-2026!';
    await page.goto('/inscription');
    await page.getByLabel('Adresse email').fill(email);
    await page.getByLabel('Nom de commandant').fill('Ops-' + suffix);
    await page.getByLabel('Mot de passe (12 caractères minimum)', { exact: true }).fill(password);
    await page.getByLabel('Confirmer le mot de passe').fill(password);
    const terms = page.getByRole('checkbox', { name: /J’accepte/ });
    if (await terms.count()) await terms.check();
    await page.getByRole('button', { name: 'Créer mon compte' }).click();
    await expect(page).toHaveURL(/connexion/);
    const project = process.env.BROWSER_ROUTER;
    runIsolatedSql(project, `UPDATE player SET roles='["ROLE_ADMIN"]' WHERE email='${email}'`);
    runIsolatedSql(project, `INSERT INTO failed_task(receipt,status,message_type,source,reference_id,failed_at,recorded_at)
      VALUES ('${suffix}', 'pending','QueueItemFinished','async',${reference},UTC_TIMESTAMP(),UTC_TIMESTAMP())`);
    await page.getByLabel('Adresse email').fill(email);
    await page.getByLabel('Mot de passe', { exact: true }).fill(password);
    await page.getByRole('button', { name: /Connexion/ }).click();
    await expect(page).toHaveURL(/univers$/);
    await page.goto('/admin');
    await page.locator('a[href="/admin/rubriques/ops"]:visible').first().click();
    await page.locator('a[href="/admin/exploitation/messages-en-echec"]:visible').last().click();
    await expect(page.getByRole('heading', { name: 'Messages en échec', exact: true })).toBeVisible();
    await page.getByLabel('Référence métier').fill(String(reference));
    await page.getByRole('button', { name: 'Filtrer' }).click();
    const card = page.locator('article').filter({ hasText: 'QueueItemFinished' }).first();
    await expect(card).toContainText('Diagnostic indisponible');
    await expect(page.getByRole('button', { name: /Retenter/ })).toHaveCount(0);
    await card.locator('summary').focus();
    await page.keyboard.press('Enter');
    await card.getByLabel('Motif').selectOption('cancelled');
    await card.getByRole('checkbox').focus();
    await page.keyboard.press('Space');
    await card.getByRole('button', { name: 'Archiver' }).click();
    await page.getByLabel('Statut', { exact: true }).selectOption('archived');
    await page.getByLabel('Référence métier').fill(String(reference));
    await page.getByRole('button', { name: 'Filtrer' }).click();
    await expect(page.locator('article').first()).toContainText('Au retrait');
    await page.reload();
    await expect(page.locator('article').first()).toContainText('Archivé');
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
  });
}
