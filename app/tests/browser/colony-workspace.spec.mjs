import { openFirstStepsGuide } from './support/first-steps-guide.mjs';
import { test, expect } from './support/isolated-test.mjs';
import { prepareOwnedColony, revealVirginPlanet, queryIsolatedSql, runIsolatedSql } from './support/game-fixtures.mjs';
import AxeBuilder from '@axe-core/playwright';

async function enter(page) {
  const suffix = crypto.randomUUID().slice(0, 8);
  const email = `colonies-a-${suffix}@example.test`;
  const password = crypto.randomUUID() + 'aA1!';
  await page.goto('/inscription');
  await page.getByLabel('Adresse email').fill(email);
  await page.getByLabel('Nom de commandant').fill('Colonies-' + suffix);
  await page.getByLabel('Mot de passe (12 caractères minimum)', { exact: true }).fill(password);
  await page.getByLabel('Confirmer le mot de passe').fill(password);
  await page.getByRole('button', { name: 'Créer mon compte' }).click();
  await page.getByLabel('Adresse email').fill(email);
  await page.getByLabel('Mot de passe', { exact: true }).fill(password);
  await page.getByRole('button', { name: /Connexion/ }).click();
  await page.locator('.universe-card').filter({ has: page.getByRole('heading', { name: /Omega/ }) }).getByRole('button').click();
  await expect(page).toHaveURL(/planetes\/\d+$/);
  const project = process.env.BROWSER_ROUTER;
  const planet = Number(page.url().split('/').pop());
  const member = Number(queryIsolatedSql(project, `SELECT current_player_universe_id FROM player WHERE email='${email}'`));
  return { project, planet, member, email };
}

async function assertGuideBelowAction(page, control) {
  const guide = await openFirstStepsGuide(page);
  await expect(guide.locator('.first-steps-popup-mount')).toBeVisible();
  // Les actualisations du tableau peuvent remplacer le lien entre le focus et le défilement.
  // Reprendre l’interaction complète avec le locateur, sans relâcher la vérification visuelle.
  await expect(async () => {
    await control.scrollIntoViewIfNeeded({ timeout: 1000 });
    const result = await control.evaluate(el => {
      const popup = document.querySelector('.first-steps-popup-enhanced[open]');
      const panel = popup?.querySelector('[data-first-steps-guide-fragment]');
      if (!popup || !panel?.checkVisibility()) return { below: false, reachable: false };
      const action = el.getBoundingClientRect();
      const help = popup.getBoundingClientRect();
      const target = document.elementFromPoint(action.x + action.width / 2, action.y + action.height / 2);
      return {
        below: help.height > 0 && help.y >= action.bottom,
        reachable: el.contains(target),
      };
    });
    expect(result).toEqual({ below: true, reachable: true });
  }).toPass({ timeout: 5000 });
}

async function capture(page, info, key, theme, width, audit = true) {
  await expect(page.locator('.page-contents')).toHaveCount(0);
  await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
  for (const panel of await page.locator('.colony-redesign .panel:visible').all()) {
    expect(await panel.evaluate(el => el.scrollWidth <= el.clientWidth + 1), `${key} ${theme} ${width} ${await panel.getAttribute('class')}`).toBe(true);
  }
  if (audit && width === 390) expect((await new AxeBuilder({ page }).include('.colony-redesign').analyze()).violations).toEqual([]);
  if (width !== 320) {
    await page.evaluate(() => { document.activeElement?.blur(); window.scrollTo({ top: 0, behavior: 'instant' }); });
    await page.screenshot({ path: info.outputPath(`jeu-L7A-A-${key}-${theme}-${width}.png`), fullPage: true, animations: 'disabled' });
    if (width === 390) await page.screenshot({ path: info.outputPath(`jeu-L7A-A-${key}-${theme}-390-ecran.png`), animations: 'disabled' });
  }
}

test('L7A A : colonies, renommage, stocks et bilan complets sur quatre formats', async ({ page, browser, baseURL }, info) => {
  test.setTimeout(240000);
  const errors = [];
  page.on('pageerror', error => errors.push(error.message));
  const user = await enter(page);
  const other = revealVirginPlanet(user.project, user.email);
  runIsolatedSql(user.project, `UPDATE planet SET owner_id=${user.member},name='Orion',acquired_at=NULL WHERE id=${other.id}`);
  runIsolatedSql(user.project, `UPDATE planet SET name='Horizon' WHERE id=${user.planet}`);
  prepareOwnedColony(user.project, user.email, { stock: 9000 });
  runIsolatedSql(user.project, `INSERT INTO player_technology(player_universe_id,slug,tier,level) VALUES (${user.member},'colonial_expansion','basic',1) ON DUPLICATE KEY UPDATE level=GREATEST(level,1)`);
  runIsolatedSql(user.project, `INSERT INTO planet_building(planet_id,slug,tier,level) VALUES (${user.planet},'mine_metal','basic',4) ON DUPLICATE KEY UPDATE level=4`);
  runIsolatedSql(user.project, `INSERT INTO planet_defense(planet_id,slug,tier,quantity) VALUES (${user.planet},'ground_turret_anti_light','basic',3)`);
  runIsolatedSql(user.project, `INSERT INTO fleet(player_universe_id,home_planet_id,status,mission,speed_ratio,cargo,reserved_fuel,orbit_fuel,orbit_duration_seconds,travel_seconds,dispatch_token) VALUES (${user.member},${user.planet},'idle','idle',1,'{"metal":200,"hydrogen":50}',0,0,0,0,'')`);
  const fleet = Number(queryIsolatedSql(user.project, `SELECT MAX(id) FROM fleet WHERE home_planet_id=${user.planet}`));
  runIsolatedSql(user.project, `INSERT INTO fleet_ship(fleet_id,slug,tier,quantity) VALUES (${fleet},'fighter','basic',5)`);
  runIsolatedSql(user.project, `INSERT INTO queue_item(planet_id,player_universe_id,queue_type,item_slug,tier,item_level,quantity,duration_seconds,started_at,queued_at,dispatch_token,paid_costs) VALUES (${user.planet},${user.member},'building','mine_metal','basic',5,1,86400,UTC_TIMESTAMP(),UTC_TIMESTAMP(),'${crypto.randomUUID()}','{"metal":500}')`);
  const abandon = `/planetes/${user.planet}/abandonner`;
  for (const theme of ['dark', 'light']) {
    runIsolatedSql(user.project, `UPDATE player SET preferences=JSON_SET(CASE WHEN JSON_TYPE(preferences)='OBJECT' THEN preferences ELSE JSON_OBJECT() END,'$.theme','${theme}') WHERE email='${user.email}'`);
    for (const width of [1440, 768, 390, 320]) {
      await page.setViewportSize({ width, height: 900 });
      await page.goto('/planetes');
      await expect(page.locator('.planet-index-card')).toHaveCount(2);
      const card = page.locator('#planet-' + user.planet);
      await expect(card.locator('.registre-points')).toContainText(/Points de bâtiments [1-9]/);
      await expect(page.locator('#planet-' + other.id + ' .registre-points')).toHaveText('Points de bâtiments 0');
      await expect(card.getByRole('link', { name: 'Bâtiments', exact: true })).toHaveAttribute('href', `/planetes/${user.planet}?section=buildings`);
      await expect(card.getByRole('link', { name: 'Chantier', exact: true })).toHaveAttribute('href', `/planetes/${user.planet}?section=ships`);
      await expect(card.getByRole('link', { name: 'Flotte', exact: true })).toHaveAttribute('href', `/flottes/preparer?origin=${user.planet}`);
      await expect(page.locator('#planet-' + other.id)).toContainText('Ancienneté approximative');
      await expect(page.locator('.registre-hero h1')).toHaveText('Planètes');
      await expect(card.locator('.registre-vignette')).toBeVisible();
      const [identity, sector, actions] = await Promise.all(['.registre-identite', '.registre-secteur', '.registre-actions'].map(selector => card.locator(selector).boundingBox()));
      expect(sector.x).toBeGreaterThanOrEqual(identity.x + identity.width - 1);
      if (width > 800) expect(actions.x).toBeGreaterThanOrEqual(sector.x + sector.width - 1);
      else expect(actions.y).toBeGreaterThanOrEqual(identity.y + identity.height - 1);
      const [first, second] = await Promise.all((await page.locator('.planet-index-card').all()).map(row => row.boundingBox()));
      expect(second.y).toBeGreaterThan(first.y + first.height);
      expect(Math.abs(second.x - first.x)).toBeLessThan(2);
      await capture(page, info, 'planetes', theme, width);
      await card.locator('.registre-options > summary').click();
      await card.locator('.planet-rename summary').click();
      await expect(card.getByLabel('Nouveau nom')).toHaveValue('Horizon');
      await expect(card.getByLabel('Nouveau nom')).toHaveAttribute('maxlength', '80');
      await capture(page, info, 'renommage', theme, width);
      await card.locator('.planet-production summary').click();
      await expect(card.locator('.planet-production')).toContainText('Effets de la position orbitale');
      await expect(card.locator('.planet-production dl')).not.toBeEmpty();
      await page.goto('/planetes?view=table&resource=metal');
      await expect(page.locator('.colony-comparison tbody tr')).toHaveCount(2);
      await expect(page.locator('.colony-comparison-cards')).toHaveCount(0);
      await expect(page.locator('.colony-comparison').getByRole('link', {name:'Orion',exact:true})).toHaveAttribute('href', '/planetes/' + other.id);
      if (width === 1440) {
        await assertGuideBelowAction(page, page.locator('.colony-comparison tbody td[data-comparison-queue="shipyard"]').last());
      }
      await expect(page.locator('.colony-comparison tbody tr').first().locator('td[data-resource]:visible')).toHaveCount(5);
      await expect(page.locator('.colony-storage-estimate')).toHaveCount(10);
      const horizonWork = page.locator('.colony-comparison tbody tr')
        .filter({ has: page.getByRole('link', { name: 'Horizon', exact: true }) })
        .locator('[data-comparison-queue="building"]');
      await expect(horizonWork).toContainText('Mine à ciel ouvert');
      await expect(horizonWork).toContainText('Niveau 5');
      await expect(horizonWork).toContainText('En cours');
      await expect(horizonWork.locator('time')).toHaveAttribute('datetime', /T/);
      await capture(page, info, 'comparaison', theme, width);
      await page.goto(abandon);
      for (const title of ['Un abandon définitif', 'Bilan des pertes', 'Ressources', 'Bâtiments', 'Défenses', 'Vaisseaux présents', 'Ressources embarquées présentes', 'Commandes annulées sans remboursement', 'Confirmer l’abandon']) {
        await expect(page.getByRole('heading', { name: title, exact: true })).toBeVisible();
      }
      await expect(page.locator('.colony-abandon-panel')).toContainText(`Flotte ${fleet}`);
      await expect(page.locator('.colony-abandon-panel')).toContainText('Mine à ciel ouvert');
      await expect(page.locator('.colony-abandon-panel')).toContainText('Chasseur de patrouille');
      await expect(page.locator('.abandon-loss-grid dl > div')).toHaveCount(5);
      await expect(page.locator('.abandon-confirmation input[type="hidden"]')).toHaveCount(4);
      const losses = await page.locator('.colony-abandon-panel').boundingBox();
      const confirmation = await page.locator('.colony-abandon-confirmation').boundingBox();
      if (width === 1440) expect(confirmation.x).toBeGreaterThanOrEqual(losses.x + losses.width);
      else expect(confirmation.y).toBeGreaterThanOrEqual(losses.y + losses.height);
      await capture(page, info, 'abandon', theme, width);
    }
  }
  await page.setViewportSize({ width: 390, height: 900 });
  // Le nom long et le dépassement de capacité sont des états existants, créés dans la seule base jetable.
  const longName = 'Étoile'.repeat(13);
  runIsolatedSql(user.project, `UPDATE planet SET name='${longName}' WHERE id=${user.planet}`);
  runIsolatedSql(user.project, `UPDATE planet_resource SET current_stock=100000000,last_updated_at=UTC_TIMESTAMP() WHERE planet_id=${user.planet} AND resource_type='metal'`);
  await page.goto('/planetes');
  await capture(page, info, 'nom-long', 'light', 390);
  await page.goto('/planetes?view=table&resource=metal');
  await expect(page.locator('.storage-warning').first()).toBeVisible();
  await capture(page, info, 'capacite-depassee', 'light', 390);
  await page.goto(abandon);
  await capture(page, info, 'abandon-nom-long', 'light', 390);
  await page.goto('/planetes/' + user.planet);
  await expect(page.locator('.pont-indicateurs')).toContainText('2/2');
  const deadline = page.locator('.core-empire-watch').getByRole('link', { name: /Mine à ciel ouvert/ });
  await deadline.focus();
  await expect(deadline).toBeFocused();
  await assertGuideBelowAction(page, deadline);

  const native = await browser.newContext({
    baseURL, javaScriptEnabled: false, storageState: await page.context().storageState(),
    viewport: { width: 390, height: 844 },
  });
  try {
    const fallback = await native.newPage();
    await fallback.goto('/planetes?view=table&resource=metal');
    await expect(fallback.locator('th[data-resource]:visible')).toHaveCount(5);
    await expect(fallback.locator('.colony-storage-percent').first()).toContainText('% du stockage');
    await expect(fallback.locator('.colony-comparison tbody tr')).toHaveCount(2);
    await expect(fallback.locator('[data-comparison-queue="building"]').filter({ hasText: 'Mine à ciel ouvert' })).toHaveCount(1);
  } finally {
    await native.close();
  }
  expect(errors).toEqual([]);
});

test('L7A A : clavier, toucher, historique et formulaires sans JavaScript', async ({ page, browser }, info) => {
  test.setTimeout(180000);
  page.setDefaultTimeout(15000);
  const user = await enter(page);
  await page.goto('/planetes');
  const card = page.locator('#planet-' + user.planet);
  const trigger = card.locator('.empire-name');
  await trigger.focus();
  const details = page.getByRole('region', { name: /Vaisseaux et ressources de/ });
  await expect(details).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(details).toBeHidden();
  await expect(trigger).toBeFocused();
  await card.locator('.registre-options > summary').press('Enter');
  const rename = card.locator('.planet-rename summary');
  await rename.focus();
  await page.keyboard.press('Enter');
  await page.keyboard.press('Tab');
  await expect(card.getByLabel('Nouveau nom')).toBeFocused();
  await card.getByLabel('Nouveau nom').fill('Horizon renommé');
  await page.keyboard.press('Tab');
  const save = card.getByRole('button', { name: /Enregistrer le nom de/ });
  await expect(save).toBeFocused();
  expect(await save.evaluate(el => el.matches(':focus-visible') && getComputedStyle(el).outlineStyle !== 'none')).toBe(true);
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL(new RegExp(`/planetes#planet-${user.planet}$`));
  await expect(page.locator('#planet-' + user.planet + ' h2')).toHaveText('Horizon renommé');
  await page.getByRole('link', { name: 'Suivi des colonies', exact: true }).click();
  await page.setViewportSize({ width: 768, height: 900 });
  const table = page.locator('.colony-comparison');
  await expect(table.locator('td[data-resource]:visible')).toHaveCount(5);
  await expect(page.getByLabel('Ressource à comparer')).toHaveCount(0);
  await expect(table.locator('.colony-storage-percent')).toHaveCount(5);
  await page.reload();
  await expect(table.locator('td[data-resource]:visible')).toHaveCount(5);
  const link = page.locator('.colony-comparison th[scope="row"] a');
  await link.focus();
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL(new RegExp(`/planetes/${user.planet}$`));
  await page.goBack();
  await expect(page).toHaveURL(/view=table/);
  const touchContext = await browser.newContext({ storageState: await page.context().storageState(), viewport: { width: 390, height: 900 }, hasTouch: true, isMobile: true });
  try {
    const touch = await touchContext.newPage();
    await touch.goto('/planetes');
    await touch.locator('.empire-name').tap();
    await expect(touch.getByRole('region', { name: /Vaisseaux et ressources de/ })).toBeVisible();
    await touch.keyboard.press('Escape');
    await touch.locator('.registre-options > summary').tap();
    await touch.locator('.planet-production summary').tap();
    await expect(touch.locator('.planet-production dl')).toBeVisible();
  } finally {
    await touchContext.close();
  }
  const context = await browser.newContext({ storageState: await page.context().storageState(), javaScriptEnabled: false, viewport: { width: 390, height: 900 }, hasTouch: true });
  try {
    const plain = await context.newPage();
    plain.setDefaultTimeout(15000);
    await plain.goto('/planetes?view=table&resource=metal');
    await expect(plain.locator('.colony-comparison td[data-resource="electricity"]')).toBeVisible();
    const cards = plain.getByRole('navigation', { name: 'Présentation des colonies' }).getByRole('link', { name: 'Mes colonies', exact: true });
    await expect(cards).toHaveAttribute('href', '/planetes');
    await cards.tap();
    await expect(cards).toHaveAttribute('aria-current', 'page');
    await plain.locator('.registre-options > summary').tap();
    await plain.locator('.planet-rename summary').tap();
    await plain.getByLabel('Nouveau nom').fill('Horizon sans script');
    await plain.getByRole('button', { name: /Enregistrer le nom de/ }).tap();
    await expect(plain.locator('.registre-identite h2')).toHaveText('Horizon sans script');
    await plain.locator('.registre-options > summary').tap();
    await plain.getByRole('link', { name: /Préparer l’abandon de/ }).tap();
    await expect(plain.getByRole('alert')).toContainText('au moins une planète');
    await expect(plain.locator('.abandon-confirmation')).toHaveCount(0);
    // Axe injecte du JavaScript ; ce parcours de repli vérifie les formulaires et libellés natifs.
    await plain.waitForLoadState('load');
    await capture(plain, info, 'derniere-colonie-sans-script', 'dark', 390, false);
    await plain.getByRole('link', { name: 'Retour aux planètes', exact: true }).tap();
    await expect(plain).toHaveURL(/\/planetes$/);
  } finally {
    await context.close();
  }
});


test('Stocks des colonies : remplissage, solde net et décompte au rythme actuel', async ({ page }) => {
  const user = await enter(page);
  const sql = statement => runIsolatedSql(user.project, statement);
  sql(`UPDATE planet_building SET level=0 WHERE planet_id=${user.planet} AND slug IN ('power_plant','mine_antimatter','mine_hydrogen')`);
  sql(`INSERT INTO planet_building(planet_id,slug,tier,level) VALUES(${user.planet},'mine_metal','basic',2)
    ON DUPLICATE KEY UPDATE level=VALUES(level)`);
  sql(`UPDATE planet_resource SET current_stock=5000,last_updated_at=UTC_TIMESTAMP() WHERE planet_id=${user.planet}`);
  await page.goto('/planetes?view=table');
  const cell = slug => page.locator(`.colony-comparison td[data-resource="${slug}"]`);
  await expect(cell('metal').locator('.colony-storage-percent')).toContainText('% du stockage');
  await expect(cell('metal').locator('.colony-comparison-rate')).toHaveAttribute('data-trend', '1');
  await expect(cell('electricity').locator('.colony-comparison-rate')).toHaveAttribute('data-trend', '-1');
  await expect(cell('electricity').getByRole('timer')).toContainText('Vide dans');
  await expect(cell('antimatter').getByRole('timer')).toHaveText('Stock stable');
  const timer = cell('metal').getByRole('timer');
  await expect(timer).toContainText('Plein dans');
  for (const width of [1920, 1617, 768, 390, 320]) {
    await page.setViewportSize({ width, height: 900 });
    const fits = await page.locator('.colony-storage-estimate').evaluateAll(timers => timers.every(timer => {
      const range = document.createRange();
      range.selectNodeContents(timer);
      const lines = range.getClientRects();
      const cell = timer.closest('td').getBoundingClientRect();
      return lines.length === 1 && lines[0].left >= cell.left && lines[0].right <= cell.right;
    }));
    expect(fits).toBe(true);
    await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
  }
  const initial = await timer.textContent();
  await expect(timer).not.toHaveText(initial);
  const capacity = Number(await cell('metal').getAttribute('data-resource-cap-value'));
  sql(`UPDATE planet_resource SET current_stock=${capacity},last_updated_at=UTC_TIMESTAMP() WHERE planet_id=${user.planet} AND resource_type='metal'`);
  await page.reload();
  await expect(cell('metal').locator('.colony-storage-percent')).toHaveText('100 % du stockage');
  await expect(timer).toHaveText('Stockage plein');
});

test('Suivi des colonies : trois files privées lisibles au clavier et sans JavaScript', async ({ page, browser, baseURL }) => {
  const user = await enter(page);
  const other = await revealVirginPlanet(user.project, user.email);
  runIsolatedSql(user.project, `UPDATE planet SET owner_id=${user.member},name='Boréal comparaison' WHERE id=${other.id}`);
  runIsolatedSql(user.project, `UPDATE planet SET name='Aster comparaison' WHERE id=${user.planet}`);
  runIsolatedSql(user.project, `INSERT INTO queue_item(planet_id,player_universe_id,queue_type,item_slug,tier,item_level,quantity,duration_seconds,started_at,queued_at,dispatch_token) VALUES
    (${user.planet},${user.member},'building','mine_metal','basic',2,1,3600,UTC_TIMESTAMP(),UTC_TIMESTAMP(),'compare-build'),
    (${user.planet},${user.member},'building','mine_metal','basic',3,1,7200,NULL,UTC_TIMESTAMP(),'compare-wait'),
    (${other.id},${user.member},'research','engineering_foundations','basic',2,1,3600,UTC_TIMESTAMP(),UTC_TIMESTAMP(),'compare-research'),
    (${user.planet},${user.member},'research','signature_reduction','basic',2,1,7200,UTC_TIMESTAMP(),UTC_TIMESTAMP(),'compare-research-parallel'),
    (${other.id},${user.member},'shipyard','ground_turret_anti_light','basic',NULL,7,600,NULL,UTC_TIMESTAMP(),'compare-defense')`);
  const plain = await browser.newContext({
    baseURL,
    storageState: await page.context().storageState(),
    javaScriptEnabled: false,
    viewport: { width: 390, height: 844 },
  });
  try {
    const mobile = await plain.newPage();
    await mobile.goto('/planetes?view=table&resource=hydrogen');
    const region = mobile.getByRole('region', { name: 'Stocks et activités des colonies, défilement horizontal' });
    const table = region.getByRole('table');
    for (const name of ['Bâtiments', 'Recherche', 'Chantier spatial']) {
      await expect(table.getByRole('columnheader', { name, exact: true })).toBeVisible();
    }
    const aster = table.getByRole('row').filter({ hasText: 'Aster comparaison' });
    const boreal = table.getByRole('row').filter({ hasText: 'Boréal comparaison' });
    await expect(aster.locator('[data-comparison-queue="building"]')).toContainText('Niveau 2');
    await expect(aster.locator('[data-comparison-queue="building"]')).toContainText('+1 en attente');
    await expect(aster.locator('[data-comparison-queue="building"] time')).toHaveAttribute('datetime', /T/);
    await expect(aster.locator('[data-comparison-queue="research"]')).toContainText('Commune à cet empire');
    await expect(boreal.locator('[data-comparison-queue="research"]')).toContainText('départ de cette colonie');
    await expect(table.locator('td[data-comparison-queue="research"] time')).toHaveCount(1);
    await expect(boreal.locator('[data-comparison-queue="shipyard"]')).toContainText('× 7');
    await expect(boreal.locator('[data-comparison-queue="shipyard"] time')).toHaveCount(0);
    expect(await mobile.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390);
    await region.focus();
    await expect(region).toBeFocused();
    await mobile.keyboard.press('ArrowRight');
    await expect.poll(() => region.evaluate(element => element.scrollLeft)).toBeGreaterThan(0);
    await expect(table.locator('th[data-resource]:visible')).toHaveCount(5);
  } finally {
    await plain.close();
  }
  await page.goto('/planetes?view=table');
  await expect(page.locator('td[data-comparison-queue="research"] time')).toHaveCount(1);
  await expect(page.locator('th[data-resource]')).toHaveCount(5);
  runIsolatedSql(user.project, `INSERT INTO vacation_period(membership_id,started_at,scheduled_end_at) VALUES
    (${user.member},DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 MINUTE),DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 HOUR))`);
  await page.reload();
  await expect(page.locator('.colony-storage-estimate').first()).toHaveText('Production suspendue');
  const pausedResearch = page.locator('td[data-comparison-queue="research"]').filter({ hasText: 'départ de cette colonie' });
  await expect(pausedResearch).toContainText('Suspendue');
  await expect(pausedResearch).toContainText('+1 déjà lancée');
  await expect(pausedResearch.locator('time')).toHaveCount(0);
});
