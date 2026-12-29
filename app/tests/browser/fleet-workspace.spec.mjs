import { execFileSync } from 'node:child_process';
import { openFirstStepsGuide } from './support/first-steps-guide.mjs';
import { test, expect } from './support/isolated-test.mjs';
import { prepareOwnedColony, revealVirginPlanet, runIsolatedSql, queryIsolatedSql } from './support/game-fixtures.mjs';
import AxeBuilder from '@axe-core/playwright';

async function prepare(page, withCargo = false) {
  const suffix = crypto.randomUUID().slice(0, 8);
  const email = 'fleet-design-' + suffix + '@example.test';
  const password = crypto.randomUUID() + 'aA1!';
  await page.goto('/inscription');
  await page.getByLabel('Adresse email').fill(email);
  await page.getByLabel('Nom de commandant').fill('Orion-' + suffix);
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
  prepareOwnedColony(project, email);
  const target = revealVirginPlanet(project, email);
  const member = Number(queryIsolatedSql(project, `SELECT owner_id FROM planet WHERE id=${origin}`));
  runIsolatedSql(project, `UPDATE planet SET owner_id=${member}, name='Avant-poste des Constellations Oubliées', acquired_at=UTC_TIMESTAMP() WHERE id=${target.id}`);
  runIsolatedSql(project, `INSERT INTO fleet (player_universe_id,home_planet_id,status,mission,speed_ratio,cargo,reserved_fuel,orbit_fuel,orbit_duration_seconds,travel_seconds,dispatch_token) VALUES (${member},${origin},'idle','idle',1,'{}',0,0,0,0,'')`);
  for (const slug of ['probe', 'fighter', 'transport', 'heavy_fighter', 'colony_ship']) {
    runIsolatedSql(project, `INSERT INTO fleet_ship (fleet_id,slug,tier,quantity) SELECT MAX(id),'${slug}','basic',12 FROM fleet WHERE home_planet_id=${origin} AND status='idle'`);
  }
  // Un véritable envoi fournit les données de navigation exigées par le devis de rappel.
  await page.goto('/flottes/preparer');
  const form = page.locator('.fleet-form form').first();
  await form.locator('[name="ships[transport]"]').fill('1');
  await form.getByRole('button', { name: /Choisir la destination/ }).click();
  await form.locator('[name="mission"]').selectOption('transport');
  await form.locator('[name="ratio"]').selectOption('0.1');
  await form.locator('[name="owned_destination"]').selectOption(String(target.id));
  if (withCargo) await form.locator('[name="cargo[metal]"]').fill('120');
  await form.getByRole('button', { name: /Vérifier la mission/ }).click();
  const send = form.getByRole('button', { name: /Envoyer la flotte/ });
  await expect(send).toBeEnabled();
  await send.click();
  await expect(page).toHaveURL(/flottes$/);
  const sentId = Number(queryIsolatedSql(project, `SELECT MAX(id) FROM fleet WHERE player_universe_id=${member} AND status='traveling'`));
  expect(sentId).toBeGreaterThan(0);
  const flights = [sentId];
  // L'échéance est repoussée seulement pour stabiliser les captures ; le rappel réel est testé séparément.
  runIsolatedSql(project, `UPDATE fleet SET arrival_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 DAY),cargo=JSON_SET(cargo,'$.metal',120) WHERE id=${sentId}`);
  // Ces états stables servent uniquement à la recette visuelle dans la base jetable.
  for (const [status, mission] of [['returning', 'explore'], ['attacking', 'attack']]) {
    runIsolatedSql(project, `INSERT INTO fleet (player_universe_id,home_planet_id,destination_id,destination_system_id,status,mission,speed_ratio,cargo,reserved_fuel,orbit_fuel,orbit_duration_seconds,travel_seconds,departure_at,arrival_at,dispatch_token) SELECT ${member},${origin},id,solar_system_id,'${status}','${mission}',0.1,'{"metal":120,"hydrogen":10000}',10000,0,0,86400,DATE_SUB(UTC_TIMESTAMP(),INTERVAL 30 SECOND),DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 DAY),'design-${status}' FROM planet WHERE id=${target.id}`);
    const id = Number(queryIsolatedSql(project, `SELECT MAX(id) FROM fleet WHERE player_universe_id=${member}`));
    runIsolatedSql(project, `INSERT INTO fleet_ship (fleet_id,slug,tier,quantity) VALUES (${id},'transport','basic',3)`);
    flights.push(id);
  }
  return { project, email, password, origin, target, flights };
}

async function checkLayout(page, width) {
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
  for (const selector of ['.fleet-form', '.fleet-recall-panel', '[data-active-fleet]']) {
    for (const element of await page.locator(selector).all()) {
      expect(await element.evaluate(node => node.scrollWidth <= node.clientWidth + 1)).toBe(true);
    }
  }
  if (width === 390) {
    expect((await new AxeBuilder({ page }).include('.fleet-redesign').analyze()).violations).toEqual([]);
  }
}

async function capture(page, info, name, theme, width) {
  if (width === 320) return;
  await page.screenshot({ path: info.outputPath(`jeu-L2A-A-${name}-${theme}-${width}.png`), fullPage: true, animations: 'disabled' });
  if (width === 390) {
    await page.screenshot({ path: info.outputPath(`jeu-L2A-A-${name}-${theme}-390-ecran.png`), animations: 'disabled' });
  }
}

test('L2A A : missions en lignes, trois étapes, devis et rappel sur ordinateur et mobile', async ({ page }, testInfo) => {
  test.setTimeout(300000);
  const data = await prepare(page);
  for (const theme of ['light', 'dark']) {
    runIsolatedSql(data.project, `UPDATE player SET preferences=JSON_SET(CASE WHEN JSON_TYPE(preferences)='OBJECT' THEN preferences ELSE JSON_OBJECT() END,'$.theme','${theme}') WHERE email='${data.email}'`);
    for (const width of [1920, 390, 1440, 768, 320]) {
      await page.setViewportSize({ width, height: width === 1920 ? 1080 : 900 });
      await page.goto('/flottes');
      await expect(page.locator('[data-active-fleet]')).toHaveCount(3);
      await expect(page.locator('.flight-details-action')).toHaveCount(3);
      await expect(page.locator('.fleet-recall-link')).toHaveCount(1);
      await expect(page.locator('.incoming-empty-message')).toBeVisible();
      await checkLayout(page, width);
      await capture(page, testInfo, 'missions', theme, width);

      await page.goto('/flottes/preparer');
      const form = page.locator('.fleet-form form').first();
      await form.locator('[name="ships[transport]"]').fill('8');
      const recap = form.locator('.core-fleet-recap');
      await expect(recap.locator('[data-fleet-wizard-target="recapCount"]')).toHaveText('8');
      await expect(recap).toContainText('8 Basique');
      await page.evaluate(() => window.scrollTo({ top: 0, behavior: 'instant' }));
      const recapBox = await recap.boundingBox();
      const tableBox = await form.locator('.fleet-composition-table').filter({has:form.page().locator('[name="ships[transport]"]')}).boundingBox();
      if (width >= 1200) expect(recapBox.x).toBeGreaterThanOrEqual(tableBox.x + tableBox.width);
      else expect(recapBox.y + recapBox.height).toBeLessThanOrEqual(tableBox.y);
      if (width === 1920) {
        expect((await new AxeBuilder({ page }).include('.core-fleet-recap').analyze()).violations).toEqual([]);
      }
      await checkLayout(page, width);
      await capture(page, testInfo, 'composition', theme, width);
      await form.getByRole('button', { name: /Choisir la destination/ }).click();
      await expect(form.getByRole('heading', { name: 'Choisissez la destination' })).toBeFocused();
      await form.locator('[name="mission"]').selectOption('transport');
      await form.locator('[name="owned_destination"]').selectOption(String(data.target.id));
      const cargo = form.locator('details[data-fleet-fields-target="cargo"]');
      await expect(cargo).toHaveAttribute('open', '');
      await expect(cargo.locator('input').first()).toBeVisible();
      const order = await page.locator('.resource-strip [data-compact-resource]').evaluateAll(items => items.map(item => item.dataset.compactResource));
      expect(order).toEqual(['metal', 'nano', 'hydrogen', 'antimatter', 'electricity']);
      expect(await cargo.locator('input[data-resource]').evaluateAll(inputs => inputs.map(input => input.dataset.resource))).toEqual(order);
      await form.locator('[name="cargo[metal]"]').fill('1000');
      await checkLayout(page, width);
      await capture(page, testInfo, 'destination', theme, width);
      await form.getByRole('button', { name: /Vérifier la mission/ }).click();
      await expect(form.getByRole('heading', { name: 'Confirmez votre mission' })).toBeFocused();
      await expect(form.locator('[data-fleet-preview-target="result"]')).toContainText('Carburant aller-retour');
      await expect(form.getByRole('button', { name: /Envoyer la flotte/ })).toBeEnabled();
      const review = form.locator('[data-fleet-wizard-target="summary"]');
      const units = review.getByRole('table', { name: 'Composition' });
      await expect(units.getByRole('columnheader')).toHaveText(['Unité', 'Rang', 'Quantité']);
      await expect(units.getByRole('row').filter({ hasText: 'Cargo de ligne' }).getByRole('cell')).toHaveText(['Basique', '8']);
      const freight = review.locator('.fleet-review-cargo');
      await expect(freight.locator('dt')).toHaveText(['Métal', 'Nano', 'Hydrogène', 'Antimatière', 'Électricité']);
      await expect(freight.locator('dd')).toHaveText([/1\s*000/, '0', '0', '0', '0']);
      if (width === 1920) {
        await page.evaluate(async () => {
          await document.fonts.ready;
          window.scrollTo({ top: 0, behavior: 'instant' });
        });
        const send = form.getByRole('button', { name: /Envoyer la flotte/ });
        await expect(send).toBeInViewport({ ratio: 1 });
        await page.screenshot({ path: testInfo.outputPath(`confirmation-${theme}-1920x1080.png`), fullPage: false, scale: 'css' });
      }
      await checkLayout(page, width);
      await capture(page, testInfo, 'confirmation', theme, width);
      if ([1920, 390].includes(width)) {
        // Le guide est ouvert à la demande et la confirmation reste atteignable.
        const guide = await openFirstStepsGuide(page);
        const send = form.getByRole('button', { name: /Envoyer la flotte/ });
        await expect(guide.locator('.first-steps-popup-panel:visible')).toBeVisible();
        await form.getByRole('button', { name: 'Estimer le trajet', exact: true }).focus();
        await page.keyboard.press('Tab');
        await expect(send).toBeFocused();
        await send.scrollIntoViewIfNeeded();
        const panel = await guide.locator('.first-steps-popup-panel:visible').boundingBox();
        const action = await send.boundingBox();
        const overlaps = action.x < panel.x + panel.width && panel.x < action.x + action.width
          && action.y < panel.y + panel.height && panel.y < action.y + action.height;
        expect(overlaps).toBe(false);
        expect(await send.evaluate(button => {
          const box = button.getBoundingClientRect();
          return button.contains(document.elementFromPoint(box.x + box.width / 2, box.y + box.height / 2));
        })).toBe(true);
      }
      await form.getByRole('button', { name: /Modifier la destination/ }).click();
      await expect(form.locator('[name="cargo[metal]"]')).toHaveValue('1000');
      await form.getByRole('button', { name: /Retour à la composition/ }).click();
      await expect(form.locator('[name="ships[transport]"]')).toHaveValue('8');

      const response = await page.goto('/flottes/' + data.flights[0] + '/rappel');
      expect(response.status()).toBe(200);
      await expect(page.getByRole('button', { name: 'Confirmer le rappel', exact: true })).toBeVisible();
      await checkLayout(page, width);
      await capture(page, testInfo, 'rappel', theme, width);
    }
  }
  await page.goto('/flottes/preparer');
  const form = page.locator('.fleet-form form').first();
  await form.getByRole('button', { name: /Choisir la destination/ }).click();
  await expect(form.getByRole('alert')).toHaveText('Choisissez au moins un vaisseau pour poursuivre.');
  await expect(form.locator('[data-fleet-wizard-target="quantity"]').first()).toBeFocused();
  const input = form.locator('[name="ships[transport]"]');
  await input.fill('2');
  await input.focus();
  const refresh = page.waitForResponse(response => new URL(response.url()).pathname === '/flottes/preparer' && response.request().headers()['x-genesis-live'] === '1');
  await page.evaluate(() => window.dispatchEvent(new CustomEvent('genesis:refresh')));
  await refresh;
  await expect(input).toHaveValue('2');
  await expect(input).toBeFocused();
  await page.goto('/flottes');
  const detail = page.locator(`[data-active-fleet="${data.flights[0]}"]`);
  const trigger = detail.getByRole('button', { name: /Composition et fret/ });
  await trigger.focus();
  await page.keyboard.press('Space');
  await expect(detail.locator('.empire-details')).toBeVisible();
  await expect(detail.locator('.empire-details')).toContainText('120');
  await page.keyboard.press('Escape');
  await expect(detail.locator('.empire-details')).toBeHidden();
  const menu = page.locator('.space-navigation-menu');
  await expect(menu).not.toHaveAttribute('open');
  await menu.locator('summary').focus();
  await page.keyboard.press('Enter');
  await expect(menu.getByRole('link', { name: 'Préparer une mission', exact: true })).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(menu.locator('summary')).toBeFocused();
  await menu.locator('summary').click();
  await menu.getByRole('link', { name: 'Préparer une mission', exact: true }).click();
  await page.reload();
  await expect(page.locator('h1')).toHaveText('Préparer une mission');
  await page.goBack();
  await expect(page).toHaveURL(/flottes$/);
});

test('Reprise du transport par le relais et le worker après interruption', async ({ page }) => {
  test.setTimeout(180000);
  const { project, email, password, flights, target, origin } = await prepare(page, true);
  expect(project).toMatch(/^genesis-browser-test-[0-9]+-[0-9]+$/);
  const compose = (...args) => execFileSync('docker', ['compose', '-p', project, '--env-file', '.env.local',
    '-f', 'compose.yaml', '-f', 'compose.browser-test.yaml', ...args], { encoding: 'utf8', stdio: 'pipe' });
  const id = flights[0];
  const report = Number(queryIsolatedSql(project, 'SELECT id FROM transport_report WHERE fleet_id=' + id));
  await page.goto('/admin/flottes/' + id);
  await expect(page).toHaveURL(/acces-refuse/);
  compose('exec', '-T', 'app', 'php', 'bin/console', 'app:admin:grant', email);
  await page.context().clearCookies();
  await page.goto('/connexion');
  await page.getByLabel('Adresse email').fill(email);
  await page.getByLabel('Mot de passe', { exact: true }).fill(password);
  await page.getByRole('button', { name: /Connexion/ }).click();
  await expect(page).toHaveURL(/univers$/);
  await page.locator('.universe-card').filter({ has: page.getByRole('heading', { name: /Omega/ }) }).getByRole('button').click();
  await expect(page).toHaveURL(/planetes/);
  compose('stop', '--timeout', '3', 'relay', 'worker');
  try {
    runIsolatedSql(project, `INSERT INTO planet_resource (planet_id,resource_type,current_stock,production_rate,last_updated_at)
      SELECT ${target.id},resource_type,0,0,UTC_TIMESTAMP() FROM planet_resource WHERE planet_id=${origin}
      ON DUPLICATE KEY UPDATE current_stock=0,production_rate=0,last_updated_at=UTC_TIMESTAMP()`);
    runIsolatedSql(project, "UPDATE fleet SET departure_at=TIMESTAMPADD(SECOND,-travel_seconds-360,UTC_TIMESTAMP()), arrival_at=UTC_TIMESTAMP()-INTERVAL 6 MINUTE WHERE id=" + id);
    runIsolatedSql(project, "DELETE FROM outbox_message WHERE kind='fleet' AND target_id=" + id);
    for (const width of [1920, 390]) {
      await page.setViewportSize({ width, height: width === 1920 ? 1080 : 900 });
      await page.goto('/admin/exploitation');
      const link = page.getByRole('link', { name: 'Flotte n° ' + id, exact: true }).first();
      await link.focus();
      await page.keyboard.press('Enter');
      await expect(page).toHaveURL(new RegExp('/admin/flottes/' + id + '$'));
      await page.locator('.admin-mission-intervention summary').focus();
      await page.keyboard.press('Enter');
      await page.locator('#fleet-intervention').selectOption('recover');
      expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
    }
    await page.locator('#fleet-reason').fill('Reprise après interruption du relais de test');
    await page.locator('input[name=confirmed]').check();
    await page.getByRole('button', { name: 'Appliquer l’intervention' }).press('Enter');
    await expect.poll(() => queryIsolatedSql(project, "SELECT COUNT(*) FROM outbox_message o JOIN fleet f ON f.id=o.target_id AND f.dispatch_token=o.token WHERE o.kind='fleet' AND f.id=" + id)).toBe('1');
    expect(queryIsolatedSql(project, "SELECT COUNT(*) FROM admin_audit_log WHERE action='admin_fleet_recover'")).toBe('1');
  } finally {
    compose('start', 'worker', 'relay');
  }
  await expect.poll(() => queryIsolatedSql(project, 'SELECT status FROM transport_report WHERE id=' + report), { timeout: 30000 }).toBe('delivered');
  await page.goto('/rapports/transport/' + report);
  await expect(page.getByRole('heading', { name: 'Livraison effectuée' })).toBeVisible();
  expect(Number(queryIsolatedSql(project, "SELECT JSON_VALUE(snapshot,'$.delivered.metal') FROM transport_report WHERE id=" + report))).toBe(120);
});

test('Étapes de l’occupation dans les missions personnelles', async ({ page }) => {
  test.setTimeout(150000);
  const { project, flights, target } = await prepare(page);
  const id = flights[0];
  runIsolatedSql(project, `
    UPDATE planet SET owner_id=NULL,npc_planet=1 WHERE id=${target.id};
    UPDATE fleet SET mission='conquer',status='occupying' WHERE id=${id};
    INSERT INTO combat_event (planet_id,status,started_at,resolve_at,seed,dispatch_token,current_round,combat_snapshot)
      VALUES (${target.id},'resolved',UTC_TIMESTAMP()-INTERVAL 1 DAY,UTC_TIMESTAMP(),5,UUID(),10,'{}');
    INSERT INTO planet_occupation (planet_id,occupant_id,fleet_id,origin_combat_id,status,started_at,capture_at,dispatch_token,final_enabled,wait_reason)
      SELECT destination_id,player_universe_id,id,LAST_INSERT_ID(),'active',UTC_TIMESTAMP(),arrival_at,UUID(),1,'waiting' FROM fleet WHERE id=${id}`);
  for (const [reason, label, width] of [
    ['waiting', 'Occupation en cours', 1920], ['hostile_returns', 'Attente d’un retour hostile', 390],
    ['final', 'Combat final', 1920], ['late_return', 'Retard de traitement', 390],
  ]) {
    runIsolatedSql(project, `UPDATE planet_occupation SET wait_reason='${reason}' WHERE fleet_id=${id}`);
    await page.setViewportSize({ width, height: 900 });
    await page.goto('/flottes');
    const card = page.locator(`[data-active-fleet="${id}"]`);
    await expect(card).toContainText(label);
    await card.getByRole('button', { name: /Composition et fret/ }).press('Space');
    await expect(card.locator('.empire-details')).toBeVisible();
    await page.keyboard.press('Escape');
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
  }
});
