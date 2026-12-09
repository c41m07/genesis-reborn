import { test, expect } from './support/isolated-test.mjs';
import { execFileSync } from 'node:child_process';
import { prepareOwnedColony, revealNpcPlanet, grantSecondColony, accelerateTravelingMission, queryIsolatedSql } from './support/game-fixtures.mjs';

async function enter(page) {
  const id = crypto.randomUUID().slice(0, 8);
  const email = 'combat-ui-' + id + '@example.test';
  const password = 'Browser-test-2026!';
  await page.goto('/inscription');
  await page.getByLabel('Adresse email').fill(email);
  await page.getByLabel('Nom de commandant').fill('Combat-UI-' + id);
  await page.getByLabel('Mot de passe (12 caractères minimum)', { exact: true }).fill(password);
  await page.getByLabel('Confirmer le mot de passe').fill(password);
  await page.getByRole('button', { name: 'Créer mon compte' }).click();
  await expect(page).toHaveURL(/connexion/);
  await page.getByLabel('Adresse email').fill(email);
  await page.getByLabel('Mot de passe', { exact: true }).fill(password);
  await page.getByRole('button', { name: /Connexion/ }).click();
  await page.locator('article.universe-card').first().getByRole('button').click();
  await expect(page).toHaveURL(/planetes\/\d+$/);
  return email;
}

function sql(project, query) {
  execFileSync('docker', ['compose', '--project-name', project, '--env-file', '.env.local', 'exec', '-T', 'app', 'php', 'bin/console', 'dbal:run-sql', query], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] });
}

for (const conquestOrder of ['colonize', 'destroy']) {
  test('Conquête PNJ (' + conquestOrder + ') : rapport détaillé, résultat, responsive et confidentialité', async ({ page, browser }, testInfo) => {
    await checkConquest(page, browser, testInfo, conquestOrder);
  });
}

async function checkConquest(page, browser, testInfo, conquestOrder) {
  test.setTimeout(180000);
  const email = await enter(page);
  const project = process.env.BROWSER_ROUTER;
  expect(project).toMatch(/^genesis-browser-test-[0-9]+-[0-9]+$/);
  prepareOwnedColony(project,email);
  if (conquestOrder === 'colonize') grantSecondColony(project,email);
  const target = revealNpcPlanet(project,email);

  // Une inscription neuve ne crée pas de flotte tant qu'aucune unité n'est construite.
  const createFleet = "INSERT INTO fleet (status, mission, speed_ratio, cargo, reserved_fuel, orbit_fuel, orbit_duration_seconds, travel_seconds, dispatch_token, player_universe_id, home_planet_id) SELECT 'idle', 'idle', 1, '{}', 0, 0, 0, 0, '00000000-0000-4000-8000-000000000001', pu.id, planet.id FROM player_universe pu INNER JOIN player p ON p.id=pu.player_id INNER JOIN planet ON planet.owner_id=pu.id WHERE p.email='" + email + "' LIMIT 1";
  sql(project, createFleet);
  // Le fixture isolé crédite une flotte puissante; les écrans de production sont couverts par les scénarios de chantier.
  const ships = conquestOrder === 'destroy' ? [['fighter', 10]] : [['fighter', 10], ['colony_ship', 1]];
  for (const [slug, quantity] of ships) {
    const insert = "INSERT INTO fleet_ship (fleet_id, slug, quantity) SELECT f.id, '" + slug + "', " + quantity + " FROM fleet f INNER JOIN player_universe pu ON pu.id=f.player_universe_id INNER JOIN player p ON p.id=pu.player_id WHERE p.email='" + email + "' AND f.status='idle' LIMIT 1 ON DUPLICATE KEY UPDATE quantity=VALUES(quantity)";
    sql(project, insert);
  }

  await page.goto('/flottes/preparer');
  const form = page.locator('.fleet-form form').first();
  await form.locator('[name="ships[fighter]"]').fill('10');
  if (conquestOrder === 'colonize') await form.locator('[name="ships[colony_ship]"]').fill('1');
  await form.getByRole('button', { name: /Choisir la destination/ }).click();
  const mission = form.locator('[name="mission"]');
  const settlement = form.locator('[data-fleet-wizard-target="settlement"]');
  const warning = form.locator('[data-fleet-wizard-target="conquestWarning"]');
  await mission.selectOption('colonize');
  await expect(warning).toBeHidden();
  await expect(settlement).toContainText('À l’arrivée sur la planète vierge');
  await mission.selectOption('attack');
  await expect(settlement).toBeHidden();
  await mission.selectOption('conquer');
  await expect(warning).toBeVisible();
  const order = form.getByLabel('Ordre de conquête');
  await expect(order).toHaveValue('colonize');
  await order.focus();
  await page.keyboard.press('End');
  await expect(order).toHaveValue('destroy');
  await expect(form.locator('[data-fleet-wizard-target="recapMission"]')).toContainText('rendre la planète vierge');
  await expect(warning).toContainText('Attention · Conquête JcE');
  await expect(warning).toContainText('dès la victoire');
  await expect(settlement).toBeHidden();
  const desktop = page.viewportSize();
  await page.setViewportSize({ width: 390, height: 844 });
  await expect(warning).toBeVisible();
  await expect(form.locator('.core-fleet-recap h2 + [role="status"]')).toContainText('Conquête JcE');
  await expect(order).toBeVisible();
  await order.selectOption(conquestOrder);
  await warning.screenshot({ path: testInfo.outputPath('conquete-avertissement-mobile.png') });
  await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390);
  await page.setViewportSize(desktop);
  const targetId = target.id;
  await form.getByLabel('Destination personnalisée', { exact: true }).check();await form.locator('[name="coordinates"]').fill(target.coordinates);
  await form.locator('[name="ratio"]').selectOption('0.1');
  await form.getByRole('button', { name: /Vérifier la mission/ }).click();
  await expect(warning).toBeVisible();
  await form.getByRole('button', { name: 'Estimer le trajet' }).click();
  await expect(form.locator('.flight-estimate')).toContainText('Carburant aller-retour');
  await form.getByRole('button', { name: /Envoyer la flotte/ }).click();

  accelerateTravelingMission(project, email, 'conquer');
  await expect.poll(async () => {
    await page.reload();
    return page.locator('[data-status="attacking"]').count();
  }, { timeout: 45000, intervals: [1000] }).toBe(1);

  // Dépasser les dix rounds d'une minute, même si le combat ne finit pas dès les premiers rounds.
  const expireCombat = "UPDATE combat_event SET started_at=UTC_TIMESTAMP()-INTERVAL 11 MINUTE, resolve_at=UTC_TIMESTAMP()-INTERVAL 2 SECOND WHERE status='pending' AND planet_id=" + targetId;
  sql(project, expireCombat);
  const dispatchCombatNow = "INSERT INTO outbox_message (kind, target_id, token, due_at) SELECT 'combat', id, dispatch_token, UTC_TIMESTAMP()-INTERVAL 2 SECOND FROM combat_event WHERE status='pending' AND planet_id=" + targetId;
  sql(project, dispatchCombatNow);
  const reportLink = page.locator('a[href*="/rapports/combat/"]').first();
  await expect.poll(async () => {
    await page.goto('/rapports');
    return reportLink.count();
  }, { timeout: 45000, intervals: [1000] }).toBe(1);

  await page.goto('/rapports?type=economy');
  await expect(page.locator('a[href*="/rapports/combat/"]')).toHaveCount(0);
  await expect(page.getByRole('heading', { name: 'Aucun rapport économique' })).toBeVisible();
  await page.goto('/rapports?type=combat');
  await expect(reportLink).toBeVisible();
  await page.screenshot({ path: testInfo.outputPath('reports-combat.png'), fullPage: true, animations: 'disabled' });
  const reportName = (await reportLink.textContent()).trim();
  await reportLink.click();
  const reportUrl = page.url();
  await expect(page.locator('.rr-result h1')).toHaveText(/Victoire|Défaite|Égalité|Position maintenue/);
  const losses = page.getByRole('heading', {name:'Tes pertes'});
  await expect(losses).toBeVisible();
  expect(await page.locator('.rr-unit').count()).toBeGreaterThan(0);
  await expect(page.getByRole('heading', { name: 'Conquête JcE', exact: true })).toBeVisible();

  if (conquestOrder === 'destroy') {
    await expect(page.locator('main')).toContainText('Cette position est à nouveau colonisable');
  } else await expect(page.locator('main')).toContainText(/Vous avez conquis cette planète PNJ|La conquête a échoué|la limite de colonies empêche|déjà été revendiquée|aucun vaisseau colonie n’a survécu/i);
  await expect(page.getByRole('link', { name: 'Retour aux rapports' })).toBeVisible();
  for (const width of [1440, 768, 390]) {
    await page.setViewportSize({ width, height: 900 });
    await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
  }
  await page.screenshot({ path: testInfo.outputPath('combat-detail-390.png'), fullPage: true, animations: 'disabled' });
  await page.goto(reportUrl);
  await page.evaluate(() => window.scrollTo(0, 0));

  expect(reportName).toBeTruthy();

  const outsiderContext = await browser.newContext();
  try {
    const outsider = await outsiderContext.newPage();
    const outsiderEmail = await enter(outsider);
    const outsiderId = Number(queryIsolatedSql(project, `SELECT current_player_universe_id FROM player WHERE email='${outsiderEmail}'`));
    const attackerId = Number(queryIsolatedSql(project, `SELECT current_player_universe_id FROM player WHERE email='${email}'`));
    expect(outsiderId).toBeGreaterThan(0);
    expect(outsiderId).not.toBe(attackerId);
    if (conquestOrder === 'destroy') {
      // Rendre le cas indépendant du choix aléatoire du monde de départ.
      sql(project, `UPDATE planet SET owner_id=${outsiderId}, acquired_at=UTC_TIMESTAMP()
        WHERE id=${targetId} AND owner_id IS NULL AND npc_planet=0`);
      expect(queryIsolatedSql(project, `SELECT owner_id FROM planet WHERE id=${targetId}`)).toBe(String(outsiderId));
    }
    const deniedReport = await outsider.goto(reportUrl);
    expect(deniedReport?.status()).toBe(404);
    await outsider.goto('/rapports?type=combat');
    await expect(outsider.locator(`a[href^="${new URL(reportUrl).pathname}?"], a[href="${new URL(reportUrl).pathname}"]`)).toHaveCount(0);
  } finally {
    await outsiderContext.close();
  }
}
