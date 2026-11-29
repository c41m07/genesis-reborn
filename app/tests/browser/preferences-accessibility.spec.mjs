import { test, expect } from './support/isolated-test.mjs';
import { queryIsolatedSql, runIsolatedSql } from './support/game-fixtures.mjs';

test('Préférences accessibles : affichage, fuseau et ordre des colonies', async ({ page, browser }, testInfo) => {
  const id = crypto.randomUUID().slice(0, 8);
  const email = 'preferences-ui-' + id + '@example.test';
  const password = 'Browser-test-2026!';
  await page.goto('/inscription');
  await page.getByLabel('Adresse email').fill(email);
  await page.getByLabel('Nom de commandant').fill('Preferences-' + id);
  await page.getByLabel('Mot de passe (12 caractères minimum)', { exact: true }).fill(password);
  await page.getByLabel('Confirmer le mot de passe').fill(password);
  await page.getByRole('button', { name: 'Créer mon compte' }).click();
  await expect(page).toHaveURL(/connexion/);
  await page.getByLabel('Adresse email').fill(email);
  await page.getByLabel('Mot de passe', { exact: true }).fill(password);
  await page.getByRole('button', { name: /Connexion/ }).click();
  await page.goto('/profil');
  await expect(page.getByRole('link', { name: 'Paramètres', exact: true })).toBeVisible();
  await page.getByRole('link', { name: 'Paramètres', exact: true }).click();
  await expect(page.locator('body')).toHaveAttribute('data-theme', 'dark');
  await expect(page.locator('link[href*=wireframe-theme]')).toHaveCount(0);
  await page.goto('/profil/preferences');
  await expect(page.getByRole('heading', { name: 'Préférences', exact: true })).toBeVisible();
  await expect(page.getByLabel('Accepter les ressources envoyées par')).toHaveValue('allies');
  await page.getByLabel('Accepter les ressources envoyées par').selectOption('none');
  await page.getByLabel('Thème de l’interface').selectOption('light');

  const timezone = page.getByLabel('Fuseau horaire de l’horloge');
  await timezone.selectOption('Europe/Paris');
  await page.getByLabel('Réduire les animations de l’interface').check();
  await page.getByLabel('Afficher les alertes de jeu en temps réel').uncheck();
  await page.getByRole('button', { name: 'Enregistrer les paramètres' }).click();
  await expect(page.getByRole('status')).toContainText('Préférences enregistrées');
  await expect(page.getByLabel('Accepter les ressources envoyées par')).toHaveValue('none');
  await expect(page.locator('body')).toHaveClass(/reduced-motion/);
  await expect(page.locator('body')).toHaveAttribute('data-theme', 'light');
  await expect(page.locator('link[href*=wireframe-theme]')).toHaveCount(1);
  await expect(page.locator('body')).toHaveAttribute('data-realtime-notifications', 'false');
  await expect(page.locator('.server-clock small')).toContainText('Europe/Paris');
  await expect(page.getByLabel('Réduire les animations de l’interface')).toBeChecked();
  await expect(page.getByLabel('Afficher les alertes de jeu en temps réel')).not.toBeChecked();
  await page.setViewportSize({ width: 390, height: 900 });
  await page.screenshot({ path: testInfo.outputPath('preferences-light-390.png'), fullPage: true, animations: 'disabled' });
  const layout = await page.evaluate(() => ({ width: document.documentElement.scrollWidth,
    offenders: [...document.querySelectorAll('body *')].map(element => {
      const bounds = element.getBoundingClientRect();
      return { tag: element.tagName, class: typeof element.className === 'string' ? element.className : '', right: bounds.right, width: bounds.width };
    }).filter(element => element.width > 0 && element.right > innerWidth + 1).slice(0, 12) }));
  expect(layout.width, JSON.stringify(layout.offenders)).toBeLessThanOrEqual(390);
  await page.getByLabel('Thème de l’interface').selectOption('dark');
  await page.getByRole('button', { name: 'Enregistrer les paramètres' }).click();
  await expect(page.locator('body')).toHaveAttribute('data-theme', 'dark');
  await expect(page.locator('link[href*=wireframe-theme]')).toHaveCount(0);

  await page.goto('/univers');
  await page.locator('article.universe-card').filter({has: page.getByRole('heading', {name:/Omega/})}).getByRole('button').click();
  await expect(page).toHaveURL(/planetes\/\d+$/);
  const home = Number(new URL(page.url()).pathname.split('/').pop());
  const project = process.env.BROWSER_ROUTER;
  const [member, universe] = queryIsolatedSql(project, `SELECT owner_id, universe_id FROM planet JOIN player_universe ON player_universe.id=planet.owner_id WHERE planet.id=${home}`).split(/\s+/).map(Number);
  const second = Number(queryIsolatedSql(project, `SELECT p.id FROM planet p JOIN solar_system s ON s.id=p.solar_system_id JOIN galaxy g ON g.id=s.galaxy_id WHERE g.universe_id=${universe} AND p.owner_id IS NULL AND p.npc_planet=0 ORDER BY p.id LIMIT 1`));
  runIsolatedSql(project, `UPDATE planet SET owner_id=${member}, name='Colonie de réserve', acquired_at=UTC_TIMESTAMP() + INTERVAL 1 SECOND WHERE id=${second}`);
  runIsolatedSql(project, `INSERT INTO resource_market (universe_id, enabled, stock, targets, pressure, last_occurrence) VALUES (${universe},1,'{}','{}','{}','') ON DUPLICATE KEY UPDATE enabled=1`);

  await page.goto('/profil/preferences');
  const order = page.getByRole('region', {name:'Ordre de mes colonies'});
  const rows = order.locator('li');
  const save = order.getByRole('button', {name:'Enregistrer l’ordre des colonies'});
  const firstName = await rows.first().locator('strong').textContent();
  await page.setViewportSize({width:1440,height:900});
  await rows.last().locator('.colony-order-handle').dragTo(rows.first());
  await expect(rows.first()).toContainText('Colonie de réserve');
  await save.click();
  await expect(order).toContainText('Ordre des colonies enregistré.');
  await page.reload();
  await expect(rows.first()).toContainText('Colonie de réserve');
  const sidebar = page.locator('#sidebar-colony');
  await expect(sidebar.locator('option').first()).toHaveAttribute('value', String(second));
  await expect(sidebar).toHaveValue(String(home));
  await page.goto('/bourse');
  await expect(page.locator('#market-origin option').first()).toHaveAttribute('value', String(second));
  await page.goto('/profil/preferences');
  await page.getByLabel('Thème de l’interface').selectOption('light');
  await page.getByRole('button', {name:'Enregistrer les paramètres'}).click();
  await page.setViewportSize({width:320,height:840});
  const up = order.getByRole('button', {name:'Monter ' + firstName,exact:true});
  await up.focus();
  await page.keyboard.press('Enter');
  await expect(rows.first()).toContainText(firstName);
  await expect(order.getByRole('button', {name:'Descendre ' + firstName,exact:true})).toBeFocused();
  await save.click();
  await expect(order).toContainText('Ordre des colonies enregistré.');
  await expect(sidebar.locator('option').first()).toHaveAttribute('value', String(home));
  await page.waitForLoadState('load');
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(320);

  const plain = await browser.newContext({javaScriptEnabled:false, storageState:await page.context().storageState()});
  try {
    const native = await plain.newPage();
    await native.goto('/profil/preferences');
    const positions = native.locator('#ordre-colonies input[type="number"]');
    await positions.first().fill('2');
    await positions.last().fill('1');
    await native.getByRole('button', {name:'Enregistrer l’ordre des colonies'}).click();
    await expect(native.locator('#sidebar-colony option').first()).toHaveAttribute('value', String(second));
    await page.reload();
    await expect(rows.first()).toContainText('Colonie de réserve');
    await expect(sidebar).toHaveValue(String(home));
  } finally {
    await plain.close();
  }
});
