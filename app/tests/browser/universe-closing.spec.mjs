import { test, expect } from './support/isolated-test.mjs';
import AxeBuilder from '@axe-core/playwright';
import { runIsolatedSql, queryIsolatedSql } from './support/game-fixtures.mjs';

test.use({ timezoneId: 'Pacific/Honolulu' });
test('Fermeture : vues joueur, date serveur, actualisation, échéance, mobile et droits', async ({ page }, testInfo) => {
  test.setTimeout(150000);
  await page.goto('/univers/1/fermeture');
  await expect(page).toHaveURL(/connexion/);
  await page.addInitScript(() => { Date.now = () => 0; });
  const id = crypto.randomUUID().slice(0, 8), email = `closing-${id}@example.test`;
  await page.goto('/inscription');
  await page.getByLabel('Adresse email').fill(email);
  await page.getByLabel('Nom de commandant').fill(`Closing-${id}`);
  await page.getByLabel('Mot de passe (12 caractères minimum)', { exact: true }).fill('Browser-test-2026!');
  await page.getByLabel('Confirmer le mot de passe').fill('Browser-test-2026!');
  await page.getByRole('button', { name: 'Créer mon compte' }).click();
  await expect(page).toHaveURL(/connexion/);
  await page.getByLabel('Adresse email').fill(email);
  await page.getByLabel('Mot de passe', { exact: true }).fill('Browser-test-2026!');
  await page.getByRole('button', { name: /Connexion/ }).click();
  await page.goto('/univers');
  await page.locator('.universe-card').filter({ has: page.getByRole('button') }).first().getByRole('button').click();
  await expect(page).toHaveURL(/planetes\/\d+$/);
  const home = page.url(), project = process.env.BROWSER_ROUTER;
  const universe = Number(queryIsolatedSql(project, `SELECT pu.universe_id FROM player_universe pu JOIN player p ON p.id=pu.player_id WHERE p.email='${email}'`));
  const update = value => runIsolatedSql(project, `UPDATE universe SET ends_at=${value} WHERE id=${universe}`);
  update('DATE_ADD(UTC_TIMESTAMP(), INTERVAL 2 HOUR)');
  await page.goto(home);
  const banner = page.locator('.universe-closing');
  await expect(banner).toBeVisible();
  await expect(banner).toContainText('Fermeture dans');
  await expect(banner.getByRole('timer')).toContainText(/1 h 59 min/);
  await expect(banner).toContainText('Europe/Paris');
  const response = await page.evaluate(async url => {
    const response = await fetch(url);
    return { cache: response.headers.get('cache-control'), data: await response.json() };
  }, `/univers/${universe}/fermeture`);
  expect(response.cache).toContain('no-store');
  expect(response.data.endsAt).toMatch(/(?:Z|[+-]\d{2}:\d{2})$/);
  expect(await page.evaluate(async () => (await fetch('/univers/99999999/fermeture')).status)).toBe(404);
  for (const theme of ['dark', 'light']) {
    runIsolatedSql(project, `UPDATE player SET preferences=JSON_SET(CASE WHEN JSON_TYPE(preferences)='OBJECT' THEN preferences ELSE JSON_OBJECT() END, '$.theme', '${theme}') WHERE email='${email}'`);
    await page.goto(home);
    for (const width of [1440, 768, 390]) {
      await page.setViewportSize({ width, height: 900 });
      await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
    }
    expect((await new AxeBuilder({ page }).include('.universe-closing').analyze()).violations).toEqual([]);
    await page.screenshot({ path: testInfo.outputPath(`closing-${theme}-mobile.png`), fullPage: true });
  }
  await page.goto('/univers');
  const card = page.locator('.universe-card').filter({ has: page.locator(`[data-universe-closing-url-value="/univers/${universe}/fermeture"]`) });
  await expect(card.locator('.universe-closing')).toBeVisible();
  const closingPath = `/univers/${universe}/fermeture`;
  const closingError = banner.locator('[data-universe-closing-target="error"]');
  const currentDeadline = () => {
    const value = queryIsolatedSql(project, `SELECT COALESCE(DATE_FORMAT(ends_at, '%Y-%m-%dT%H:%i:%s'), '') FROM universe WHERE id=${universe}`);
    return value ? `${value}Z` : null;
  };
  // Observe la vraie réponse dans le document qui la reçoit, sans interception
  // réseau. Une navigation invalide le corps côté protocole Chromium.
  await page.addInitScript(path => {
    const nativeFetch = window.fetch;
    const readings = window.__testClosingReadings = [];
    window.fetch = async (input, options) => {
      if (typeof input !== 'string' || new URL(input, location.href).pathname !== path
        || options?.headers?.Accept !== 'application/json' || options.cache !== 'no-store') {
        return nativeFetch.call(window, input, options);
      }
      const reading = {};
      readings.push(reading);
      try {
        const response = await nativeFetch.call(window, input, options);
        reading.status = response.status;
        reading.contentType = response.headers.get('content-type');
        response.clone().json().then(
          state => { reading.state = state; reading.settled = true; },
          error => { reading.error = String(error); reading.settled = true; },
        );
        return response;
      } catch (error) {
        reading.error = String(error);
        reading.settled = true;
        throw error;
      }
    };
  }, closingPath);

  const waitForClock = async (label, index, expectedDeadline) => {
    await expect.poll(() => page.evaluate(i => window.__testClosingReadings?.[i]?.settled, index),
      { message: `${label} : la lecture du contrôleur doit aboutir`, timeout: 10000 }).toBe(true);
    const reading = await page.evaluate(i => window.__testClosingReadings[i], index);
    expect(reading.error, `${label} : erreur réseau ou JSON`).toBeUndefined();
    expect(reading.status, `${label} : statut HTTP sur ${closingPath}`).toBe(200);
    expect(reading.contentType, `${label} : réponse JSON`).toContain('application/json');
    const { state } = reading;
    expect(state.status, `${label} : statut de l’univers`).toBe('active');
    expect(state.endsAt === null ? null : Date.parse(state.endsAt), `${label} : échéance servie comparée à MariaDB`)
      .toBe(expectedDeadline === null ? null : Date.parse(expectedDeadline));
    await expect(closingError, `${label} : actualisation visible réussie`).toHaveJSProperty('hidden', true);
  };
  const expectedInitialDeadline = currentDeadline();
  await page.goto(home);
  await waitForClock('Connexion du contrôleur', 0, expectedInitialDeadline);
  const refresh = async label => {
    const expectedDeadline = currentDeadline();
    const index = await page.evaluate(() => {
      const index = window.__testClosingReadings.length;
      document.dispatchEvent(new Event('visibilitychange'));
      return index;
    });
    await waitForClock(label, index, expectedDeadline);
  };

  update('DATE_ADD(UTC_TIMESTAMP(), INTERVAL 3 SECOND)');
  await refresh('Échéance imminente');
  await expect(banner).toContainText('Échéance de fermeture atteinte', { timeout: 10000 });
  await expect(banner.getByRole('timer')).toHaveText('');
  update('NULL');
  await refresh('Sans échéance');
  await expect(banner).toBeHidden();
  update('DATE_ADD(UTC_TIMESTAMP(), INTERVAL 2 DAY)');
  await refresh('Hors de la fenêtre d’affichage');
  await expect(banner).toBeHidden();
  update('DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR)');
  await refresh('Retour de l’échéance');
  await expect(banner).toBeVisible();
  await page.route('**/univers/*/fermeture', route => route.abort());
  await Promise.all([
    page.waitForEvent('requestfailed', { predicate: request =>
      new URL(request.url()).pathname === closingPath, timeout: 10000 }),
    page.evaluate(() => document.dispatchEvent(new Event('visibilitychange'))),
  ]);
  await expect(banner).toContainText('Actualisation indisponible');
  await expect(banner.getByRole('timer')).not.toHaveText('');
});
