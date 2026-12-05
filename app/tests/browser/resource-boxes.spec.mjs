import { test, expect } from './support/isolated-test.mjs';
import { execFileSync } from 'node:child_process';
import AxeBuilder from '@axe-core/playwright';
import { runIsolatedSql, queryIsolatedSql, grantSecondColony } from './support/game-fixtures.mjs';

async function enter(page, admin = false, universe = '') {
  const suffix = crypto.randomUUID().slice(0, 8);
  const email = `signals-${suffix}@example.test`, username = `Signals-${suffix}`, password = 'Browser-test-2026!';
  await page.goto('/inscription');
  await page.getByLabel('Adresse email').fill(email);
  await page.getByLabel('Nom de commandant').fill(username);
  await page.getByLabel('Mot de passe (12 caractères minimum)', { exact: true }).fill(password);
  await page.getByLabel('Confirmer le mot de passe').fill(password);
  await page.getByRole('button', { name: 'Créer mon compte' }).click();
  await expect(page).toHaveURL(/connexion/);
  if (admin) execFileSync('docker', ['compose', '-p', process.env.BROWSER_ROUTER, '--env-file', '.env.local', 'exec', '-T', 'app', 'php', 'bin/console', 'app:admin:grant', email], { stdio: 'pipe' });
  await page.getByLabel('Adresse email').fill(email);
  await page.getByLabel('Mot de passe', { exact: true }).fill(password);
  await page.getByRole('button', { name: /Connexion/ }).click();
  const cards = page.locator('article.universe-card');
  await (universe ? cards.filter({ has: page.getByRole('heading', { name: new RegExp(universe) }) }) : cards.first()).getByRole('button').click();
  await expect(page).toHaveURL(/planetes\/\d+$/);
  const project = process.env.BROWSER_ROUTER;
  const playerId = Number(queryIsolatedSql(project, `SELECT id FROM player WHERE email='${email}'`));
  const memberId = Number(queryIsolatedSql(project, `SELECT current_player_universe_id FROM player WHERE id=${playerId}`));
  const planetId = Number(queryIsolatedSql(project, `SELECT id FROM planet WHERE owner_id=${memberId} LIMIT 1`));
  const universeId = Number(queryIsolatedSql(project, `SELECT universe_id FROM player_universe WHERE id=${memberId}`));
  return { playerId, memberId, planetId, universeId };
}

async function post(page, url, form) {
  return page.evaluate(async ({url,form}) => (await fetch(url,{method:'POST',body:new URLSearchParams(form)})).status,{url,form});
}

function addBox(project,user,key='ui-box') {
  const payload={format:'small',label:'Petite boîte de ressources',resources:{metal:4000,nano:1000,hydrogen:1000,antimatter:200,electricity:2000}};
  runIsolatedSql(project,`INSERT INTO player_boost (player_universe_id,source_type,source_key,status,earned_at,kind,payload) VALUES (${user.memberId},'event','${key}-${user.memberId}','available',UTC_TIMESTAMP(),'resource_box','${JSON.stringify(payload)}')`);
  return Number(queryIsolatedSql(project,`SELECT id FROM player_boost WHERE source_key='${key}-${user.memberId}'`));
}

test('Boîte : contenu annoncé, choix de colonie, protection et ouverture unique',async({page,browser},testInfo)=>{
  test.setTimeout(150000);const peer=await browser.newPage();const other=await enter(peer);const own=await enter(page);const project=process.env.BROWSER_ROUTER;
  const email=queryIsolatedSql(project,`SELECT email FROM player WHERE id=${own.playerId}`);grantSecondColony(project,email);
  const second=Number(queryIsolatedSql(project,`SELECT p.id FROM planet p INNER JOIN solar_system s ON s.id=p.solar_system_id INNER JOIN galaxy g ON g.id=s.galaxy_id WHERE g.universe_id=${own.universeId} AND p.owner_id IS NULL AND p.npc_planet=0 ORDER BY p.id LIMIT 1`));
  runIsolatedSql(project,`UPDATE planet SET owner_id=${own.memberId},name='Colonie des boites' WHERE id=${second}`);
  runIsolatedSql(project,`INSERT INTO planet_resource (planet_id,resource_type,current_stock,production_rate,last_updated_at) SELECT ${second},resource_type,1000,0,UTC_TIMESTAMP() FROM planet_resource WHERE planet_id=${own.planetId} ON DUPLICATE KEY UPDATE current_stock=1000,production_rate=0,last_updated_at=UTC_TIMESTAMP()`);
  const id=addBox(project,own);await page.goto('/inventaire/boites');const card=page.locator(`.resource-box-card[data-box-id='${id}']`);await expect(card).toContainText('4 000,00');
  for(const theme of ['dark','light']) {
    runIsolatedSql(project,`UPDATE player SET preferences=JSON_SET(CASE WHEN JSON_TYPE(preferences)='OBJECT' THEN preferences ELSE JSON_OBJECT() END,'$.theme','${theme}') WHERE id=${own.playerId}`);
    for(const width of [1440,390]) {await page.setViewportSize({width,height:900});await page.reload();await expect(page.locator('body')).toHaveAttribute('data-theme',theme);expect(await page.evaluate(()=>document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);expect((await new AxeBuilder({page}).withTags(['wcag2a','wcag2aa','wcag21aa']).analyze()).violations).toEqual([]);await page.screenshot({path:testInfo.outputPath(`box-${theme}-${width}.png`),fullPage:true});}
  }
  await card.getByRole('button').click();expect(queryIsolatedSql(project,`SELECT status FROM player_boost WHERE id=${id}`)).toBe('available');
  const colonyIds = await page.locator('#sidebar-colony option').evaluateAll(options => options.map(option => option.value));
  expect(await card.locator('select[name="planet_id"] option[value]:not([value=""])').evaluateAll(options => options.map(option => option.value))).toEqual(colonyIds);
  await card.getByLabel('Colonie de destination').selectOption(String(second));const form=card.locator('form');const action=await form.getAttribute('action');const data=await form.evaluate(f=>Object.fromEntries(new FormData(f)));
  expect(await post(page,action,{...data,_token:'invalid'})).toBe(403);
  await post(page,action,{...data,planet_id:String(other.planetId)});expect(queryIsolatedSql(project,`SELECT status FROM player_boost WHERE id=${id}`)).toBe('available');
  const stock=planet=>Number(queryIsolatedSql(project,`SELECT current_stock FROM planet_resource WHERE planet_id=${planet} AND resource_type='metal'`));const home=stock(own.planetId),before=stock(second);
  await form.getByRole('button').click();
  await expect(page.getByRole('dialog')).toContainText('Colonie des boites');
  await expect(page.getByRole('dialog')).toContainText('4 000,00');
  await page.getByRole('dialog').getByRole('button',{name:'Revenir à l’inventaire'}).click();
  await expect(form.getByRole('button')).toBeFocused();
  expect(stock(second)).toBe(before);
  expect(queryIsolatedSql(project,`SELECT status FROM player_boost WHERE id=${id}`)).toBe('available');
  await form.getByRole('button').click();await expect(page.getByRole('dialog')).toContainText('Colonie des boites');await page.getByRole('dialog').getByRole('button',{name:'Ouvrir cette boîte'}).click();await expect(page.locator('.flash.success')).toContainText('Boîte ouverte');expect(stock(own.planetId)).toBe(home);const after=stock(second);expect(after).toBeGreaterThanOrEqual(before+4000);expect(after).toBeLessThan(before+4010);
  await post(page,action,data);expect(stock(second)).toBe(after);expect(queryIsolatedSql(project,`SELECT status FROM player_boost WHERE id=${id}`)).toBe('used');await peer.close();
});

test('La confirmation du convoi pirate affiche les grandes quantités et la destination', async ({page}) => {
  const {memberId, planetId} = await enter(page);
  const payload = {
    format:'convoy', label:'Boîte du convoi pirate', expires_at:Math.floor(Date.now() / 1000) + 86400,
    resources:{metal:1610000, nano:631980, antimatter:145590, hydrogen:1150000},
  };
  runIsolatedSql(process.env.BROWSER_ROUTER, `INSERT INTO player_boost (player_universe_id,source_type,source_key,status,earned_at,kind,payload)
    VALUES (${memberId},'pirate_convoy','pirate-box-preview','available',UTC_TIMESTAMP(),'resource_box','${JSON.stringify(payload)}')`);
  await page.goto('/inventaire/boites');
  const card = page.locator('.resource-box-card').filter({hasText:payload.label});
  await expect(card).not.toContainText('data-review-confirm');
  const colony = card.getByLabel('Colonie de destination');
  await colony.selectOption(String(planetId));
  const destination = await colony.locator('option:checked').innerText();
  for (const width of [1440, 390]) {
    await page.setViewportSize({width, height:900});
    await card.getByRole('button', {name:'Ouvrir cette boîte'}).press('Enter');
    const dialog = page.getByRole('dialog');
    await expect(dialog).toContainText(`Métal : 1,61 M ; Nano : 631,98 k ; Antimatière : 145,59 k ; Hydrogène : 1,15 M. Destination : ${destination}.`);
    await expect(dialog.getByRole('button', {name:'Ouvrir cette boîte'})).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(dialog).not.toBeVisible();
  }
});

test('Boîte : stockage insuffisant et vacances conservent objet et ressources',async({page})=>{
  test.setTimeout(90000);const own=await enter(page);const project=process.env.BROWSER_ROUTER;const id=addBox(project,own);
  runIsolatedSql(project,`UPDATE planet_resource SET current_stock=200000,last_updated_at=UTC_TIMESTAMP() WHERE planet_id=${own.planetId} AND resource_type='metal'`);
  await page.goto('/inventaire/boites');const card=page.locator('.resource-box-card');await card.getByLabel('Colonie de destination').selectOption(String(own.planetId));
  const data=await card.locator('form').evaluate(f=>Object.fromEntries(new FormData(f)));const action=await card.locator('form').getAttribute('action');
  const before=queryIsolatedSql(project,`SELECT current_stock FROM planet_resource WHERE planet_id=${own.planetId} ORDER BY resource_type`);
  await card.getByRole('button').click();await page.getByRole('dialog').getByRole('button',{name:'Ouvrir cette boîte'}).click();await expect(card.locator('.resource-box-warning')).toContainText('Métal · 4 000');expect(queryIsolatedSql(project,`SELECT status FROM player_boost WHERE id=${id}`)).toBe('available');expect(queryIsolatedSql(project,`SELECT current_stock FROM planet_resource WHERE planet_id=${own.planetId} ORDER BY resource_type`)).toBe(before);
  runIsolatedSql(project,`INSERT INTO vacation_period (membership_id,started_at,scheduled_end_at,ended_at) VALUES (${own.memberId},UTC_TIMESTAMP()-INTERVAL 1 MINUTE,UTC_TIMESTAMP()+INTERVAL 1 DAY,NULL)`);
  await page.reload();await expect(card).toContainText('Ouverture bloquée pendant les vacances');await expect(card.getByRole('button')).toHaveCount(0);
  await post(page,action,data);expect(queryIsolatedSql(project,`SELECT status FROM player_boost WHERE id=${id}`)).toBe('available');expect(queryIsolatedSql(project,`SELECT current_stock FROM planet_resource WHERE planet_id=${own.planetId} ORDER BY resource_type`)).toBe(before);
});

test('Boîte : accepter le surplus remplit la colonie et consomme une seule boîte', async ({page}) => {
  const own = await enter(page);
  const project = process.env.BROWSER_ROUTER;
  const id = addBox(project, own);
  runIsolatedSql(project, `UPDATE planet_resource SET current_stock=IF(resource_type='metal',200000,0),last_updated_at=UTC_TIMESTAMP() WHERE planet_id=${own.planetId}`);
  await page.goto('/inventaire/boites');
  const card = page.locator(`.resource-box-card[data-box-id="${id}"]`);
  await card.getByLabel('Colonie de destination').selectOption(String(own.planetId));
  await card.getByRole('button', {name:'Ouvrir cette boîte'}).click();
  await page.getByRole('dialog').getByRole('button', {name:'Ouvrir cette boîte'}).click();
  const warning = card.locator('.resource-box-warning');
  await expect(warning).toContainText('Métal · 4 000');
  await warning.getByRole('button', {name:'Ouvrir et perdre le surplus'}).click();
  await expect(page.locator('.flash.success')).toContainText('Boîte ouverte');
  expect(queryIsolatedSql(project, `SELECT status FROM player_boost WHERE id=${id}`)).toBe('used');
  expect(Number(queryIsolatedSql(project, `SELECT current_stock FROM planet_resource WHERE planet_id=${own.planetId} AND resource_type='nano'`))).toBeGreaterThanOrEqual(1000);
});

test('Admin : formats plafonnés, saisie conservée et modification journalisée',async({page},testInfo)=>{
  test.setTimeout(90000);const own=await enter(page,true);const project=process.env.BROWSER_ROUTER;await page.goto(`/admin/universes/${own.universeId}/boites`);
  const metal=page.locator('[name="templates[small][metal]"]');await expect(metal).toHaveValue('4000');await metal.fill('20001');await page.getByLabel('Motif du changement').fill('Essai de plafond');await page.getByRole('checkbox').check();await page.getByRole('button',{name:'Enregistrer les modèles de boîtes'}).click();
  await expect(page.locator('.flash.error')).toContainText('dépasse le plafond');await expect(metal).toHaveValue('20001');await metal.fill('4500');await page.getByRole('checkbox').check();await page.getByRole('button',{name:'Enregistrer les modèles de boîtes'}).click();
  await expect(page.locator('.flash.success')).toContainText('Modèles et plafonds enregistrés');await expect(metal).toHaveValue('4500');expect(Number(queryIsolatedSql(project,`SELECT COUNT(*) FROM admin_audit_log WHERE action='resource_box_settings' AND target_id=${own.universeId}`))).toBe(1);
  await page.setViewportSize({width:390,height:900});expect(await page.evaluate(()=>document.documentElement.scrollWidth)).toBeLessThanOrEqual(390);expect((await new AxeBuilder({page}).withTags(['wcag2a','wcag2aa','wcag21aa']).analyze()).violations).toEqual([]);await page.screenshot({path:testInfo.outputPath('box-settings-390.png'),fullPage:true});
});

test('Admin boîtes A : trois formats, thèmes et formulaire natif avec refus serveur', async ({ page, browser }, testInfo) => {
  test.setTimeout(180000);
  const own = await enter(page, true);
  const project = process.env.BROWSER_ROUTER;
  const url = `/admin/universes/${own.universeId}/boites`;
  const box = addBox(project, own, 'preserved-box');
  const payloadBefore = queryIsolatedSql(project, `SELECT payload FROM player_boost WHERE id=${box}`);
  const state = () => queryIsolatedSql(project, `SELECT id,game_settings FROM universe ORDER BY id`);
  const before = state();
  runIsolatedSql(project, `UPDATE universe SET name='${'UniversInterstellaireSansEspace'.repeat(4).slice(0, 100)}' WHERE id=${own.universeId}`);
  for (const theme of ['dark', 'light']) {
    runIsolatedSql(project, `UPDATE player SET preferences=JSON_OBJECT('theme','${theme}') WHERE id=${own.playerId}`);
    for (const width of [1440, 768, 390]) {
      await page.setViewportSize({ width, height: 900 });
      expect((await page.goto(url)).status()).toBe(200);
      await expect(page.locator('body')).toHaveAttribute('data-theme', theme);
      await expect(page.locator('h1')).toHaveCount(1);
      await expect(page.locator('.page-contents, .page-editor')).toHaveCount(0);
      await expect(page.locator('.resource-box-settings input[type="number"]')).toHaveCount(20);
      const fields = ['metal', 'nano', 'hydrogen', 'antimatter', 'electricity'];
      expect(await page.locator('.admin-box-caps input').evaluateAll(inputs => inputs.map(input => input.name))).toEqual(fields.map(slug => `caps[${slug}]`));
      for (const template of await page.locator('.admin-box-templates fieldset').all()) {
        expect(await template.locator('input').evaluateAll(inputs => inputs.map(input => input.name.split('[').at(-1).slice(0, -1)))).toEqual(fields);
      }
      await expect(page.locator('.resource-box-settings fieldset')).toHaveCount(5);
      expect(await page.locator('.admin-box-templates').evaluate(element => getComputedStyle(element).gridTemplateColumns.split(' ').length)).toBe(width === 1440 ? 3 : 1);
      expect(await page.locator('.admin-box-caps').evaluate(element => getComputedStyle(element).gridTemplateColumns.split(' ').length)).toBe(width === 1440 ? 5 : width === 768 ? 2 : 1);
      await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
      expect((await new AxeBuilder({ page }).include('#admin-main').analyze()).violations).toEqual([]);
      await page.screenshot({ path: testInfo.outputPath(`boites-${theme}-${width}.png`), fullPage: true, animations: 'disabled' });
    }
  }
  expect(state()).toBe(before);
  const sections = page.getByRole('navigation', { name: 'Réglages des boîtes de ressources' });
  await sections.getByRole('link', { name: 'Modèles', exact: true }).scrollIntoViewIfNeeded();
  await sections.getByRole('link', { name: 'Modèles', exact: true }).focus();
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL(/#box-templates$/);
  await expect(page.locator('.admin-box-templates')).toBeInViewport();
  await expect(page.locator('.resource-box-settings input[type="number"]').first()).toBeEnabled();

  const context = await browser.newContext({ storageState: await page.context().storageState(), javaScriptEnabled: false, viewport: { width: 390, height: 900 } });
  const native = await context.newPage();
  await native.goto(url);
  const form = native.locator('.resource-box-settings');
  const metal = form.locator('[name="templates[small][metal]"]');
  await metal.fill('20001');
  await native.getByLabel('Motif du changement').fill('Recette des modèles A');
  await native.getByRole('checkbox').check();
  await native.getByRole('button', { name: 'Enregistrer les modèles de boîtes' }).click();
  await expect(native.locator('.flash.error')).toContainText('dépasse le plafond');
  await expect(metal).toHaveValue('20001');
  await expect(native.getByLabel('Motif du changement')).toHaveValue('Recette des modèles A');
  await expect(native.getByRole('checkbox')).toBeChecked();
  expect(state()).toBe(before);

  const values = await form.evaluate(element => Object.fromEntries(new FormData(element)));
  values['templates[small][metal]'] = '4000';
  // Les envois directs vérifient les refus serveur, indépendamment des contraintes HTML.
  const request = changes => native.evaluate(async ({ url, values }) => {
    const response = await fetch(url, { method: 'POST', body: new URLSearchParams(values) });
    return { status: response.status, html: await response.text() };
  }, { url, values: { ...values, ...changes } });
  const emptyBox = Object.fromEntries(Object.keys(values).filter(key => key.startsWith('templates[small]')).map(key => [key, '0']));
  for (const [changes, message] of [
    [{ 'caps[metal]': '-1' }, 'Quantité invalide pour Métal'],
    [{ 'templates[small][metal]': '1.234' }, 'Quantité invalide pour Métal'],
    [emptyBox, 'Une boîte doit contenir au moins une ressource'],
    [{ reason: '' }, 'Le motif est obligatoire'],
    [{ confirmed: '0' }, 'Confirmez les nouveaux modèles'],
  ]) {
    const response = await request(changes);
    expect(response.status).toBe(422);
    expect(response.html).toContain(message);
    expect(state()).toBe(before);
  }
  expect((await request({ _token: 'invalid' })).status).toBe(403);
  expect(state()).toBe(before);
  await metal.fill('4500');
  await native.getByRole('button', { name: 'Enregistrer les modèles de boîtes' }).click();
  await expect(native.locator('.flash.success')).toContainText('Modèles et plafonds enregistrés');
  await expect(metal).toHaveValue('4500');
  await native.reload();
  await expect(metal).toHaveValue('4500');
  const after = JSON.parse(queryIsolatedSql(project, `SELECT game_settings FROM universe WHERE id=${own.universeId}`));
  expect(after.resource_boxes.templates.small.metal).toBe(4500);
  expect(queryIsolatedSql(project, `SELECT payload FROM player_boost WHERE id=${box}`)).toBe(payloadBefore);
  expect(Number(queryIsolatedSql(project, `SELECT COUNT(*) FROM admin_audit_log WHERE action='resource_box_settings' AND target_id=${own.universeId}`))).toBe(1);
  const otherRows = value => value.split('\n').filter(row => !row.startsWith(`${own.universeId}\t`));
  expect(otherRows(state())).toEqual(otherRows(before));
  await native.getByRole('link', { name: '← Retour aux univers', exact: true }).click();
  await expect(native).toHaveURL(/\/admin\/univers$/);
  await native.goBack();
  await expect(metal).toHaveValue('4500');
  await context.close();
  const anonymous = await browser.newContext();
  const anonymousPage = await anonymous.newPage();
  await anonymousPage.goto(url);
  await expect(anonymousPage).toHaveURL(/connexion/);
  await anonymous.close();
});


test('Inventaire sans JavaScript : ouverture native et contrôles serveur conservés', async ({ page, browser }) => {
  const own = await enter(page);
  const project = process.env.BROWSER_ROUTER;
  const id = addBox(project, own, 'no-js-box');
  runIsolatedSql(project, `INSERT INTO player_boost (player_universe_id,source_type,source_key,status,earned_at) VALUES (${own.memberId},'event','no-js-boost','available',UTC_TIMESTAMP())`);
  runIsolatedSql(project, `INSERT INTO queue_item (planet_id,player_universe_id,queue_type,item_slug,tier,item_level,quantity,duration_seconds,started_at,queued_at,dispatch_token,paid_costs) VALUES (${own.planetId},${own.memberId},'building','mine_metal','basic',1,1,3600,UTC_TIMESTAMP(),UTC_TIMESTAMP(),UUID(),'{}')`);
  const queueId = Number(queryIsolatedSql(project, `SELECT id FROM queue_item WHERE player_universe_id=${own.memberId}`));
  runIsolatedSql(project, `UPDATE planet_resource SET current_stock=0,last_updated_at=UTC_TIMESTAMP() WHERE planet_id=${own.planetId}`);
  const context = await browser.newContext({ javaScriptEnabled: false, storageState: await page.context().storageState() });
  try {
    const fallback = await context.newPage();
    await fallback.goto('/inventaire/boites');
    const card = fallback.locator(`.resource-box-card[data-box-id="${id}"]`);
    await card.getByLabel('Colonie de destination').selectOption(String(own.planetId));
    await card.getByRole('button', { name: 'Ouvrir cette boîte' }).click();
    await expect(fallback.locator('.flash.success')).toContainText('Boîte ouverte');
    expect(queryIsolatedSql(project, `SELECT status FROM player_boost WHERE id=${id}`)).toBe('used');
    await fallback.getByRole('navigation',{name:'Navigation de l’inventaire'}).getByRole('link',{name:/^Boosts/}).click();
    await expect(fallback.locator('#inventory-operation')).toBeHidden();
    await fallback.locator(`form[action$="/queue/${queueId}"]`).getByRole('button').click();
    await expect(fallback.locator('.flash.success')).toContainText('Boost appliqué');
    expect(queryIsolatedSql(project, "SELECT status FROM player_boost WHERE source_key='no-js-boost'")).toBe('used');
  } finally { await context.close(); }
});

test('Northpol : retraits choisis sur deux colonies et disparition de la boîte vide', async ({page}) => {
  const own = await enter(page);
  const project = process.env.BROWSER_ROUTER;
  const second = Number(queryIsolatedSql(project, `SELECT p.id FROM planet p JOIN solar_system s ON s.id=p.solar_system_id JOIN galaxy g ON g.id=s.galaxy_id WHERE g.universe_id=${own.universeId} AND p.owner_id IS NULL AND p.npc_planet=0 ORDER BY p.id LIMIT 1`));
  runIsolatedSql(project, `UPDATE planet SET owner_id=${own.memberId}, name='Seconde colonie' WHERE id=${second}`);
  runIsolatedSql(project, `INSERT INTO planet_resource (planet_id,resource_type,current_stock,production_rate,last_updated_at)
    SELECT ${second},resource_type,0,0,UTC_TIMESTAMP() FROM planet_resource WHERE planet_id=${own.planetId}
    ON DUPLICATE KEY UPDATE current_stock=0,last_updated_at=UTC_TIMESTAMP()`);
  const payload = {format:'northpol',label:'Boîte de Northpol',resources:{metal:600,nano:25}};
  runIsolatedSql(project, `INSERT INTO player_boost (player_universe_id,source_type,source_key,status,earned_at,kind,payload)
    VALUES (${own.memberId},'northpol_convoy','northpol-browser','available',UTC_TIMESTAMP(),'resource_box',
    JSON_SET('${JSON.stringify(payload)}','$.expires_at',UNIX_TIMESTAMP(UTC_TIMESTAMP() + INTERVAL 1 YEAR)))`);
  runIsolatedSql(project, `UPDATE planet_resource SET current_stock=0,last_updated_at=UTC_TIMESTAMP() WHERE planet_id=${own.planetId} AND resource_type IN ('metal','nano')`);
  await page.goto('/inventaire/boites');
  const box = page.locator('.resource-box-card').filter({has:page.getByRole('heading',{name:'Boîte de Northpol'})});
  for (const [width,theme] of [[1440,'dark'],[390,'light']]) {
    runIsolatedSql(project, `UPDATE player SET preferences=JSON_SET(CASE WHEN JSON_TYPE(preferences)='OBJECT' THEN preferences ELSE JSON_OBJECT() END,'$.theme','${theme}') WHERE id=${own.playerId}`);
    await page.setViewportSize({width,height:900});
    await page.reload();
    await expect(box.getByRole('group',{name:'Quantités à retirer'})).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
    expect((await new AxeBuilder({page}).include('.resource-box-card').analyze()).violations).toEqual([]);
  }
  await box.getByLabel('Colonie de destination').selectOption(String(own.planetId));
  await box.getByLabel('Métal',{exact:true}).fill('291');
  const form = box.locator('form');
  const submitted = await form.evaluate(f => Object.fromEntries(new FormData(f)));
  const action = await form.getAttribute('action');
  await box.getByRole('button',{name:'Retirer les quantités'}).press('Enter');
  await expect(page.locator('.flash.success')).toContainText('291 Métal');
  await post(page,action,submitted);
  const balance = () => JSON.parse(queryIsolatedSql(project, "SELECT JSON_EXTRACT(payload,'$.resources') FROM player_boost WHERE source_key='northpol-browser'"));
  expect(balance()).toEqual({metal:309,nano:25});
  await box.getByLabel('Colonie de destination').selectOption(String(second));
  await box.getByLabel('Nano',{exact:true}).fill('5');
  await box.getByRole('button',{name:'Retirer les quantités'}).click();
  await expect(page.locator('.flash.success')).toContainText('5 Nano');
  expect(balance()).toEqual({metal:309,nano:20});
  await box.getByLabel('Colonie de destination').selectOption(String(second));
  await box.getByRole('button',{name:'Retirer le maximum disponible'}).press('Enter');
  await expect(box).toHaveCount(0);
  expect(queryIsolatedSql(project,"SELECT status FROM player_boost WHERE source_key='northpol-browser'")).toBe('used');
});

test('Bonus en réserve : remplacement au clavier et avertissement sur mobile', async ({page}) => {
  const {memberId, playerId} = await enter(page);
  const project = process.env.BROWSER_ROUTER;
  for (const [index, effect] of ['civil_fuel','pvp_attack','pvp_attack','queue_speed','civil_freight','loot_shield'].entries()) {
    runIsolatedSql(project, `INSERT INTO player_boost (player_universe_id,source_type,source_key,status,kind,payload,earned_at)
      VALUES (${memberId},'daily_reward','stock-${index}','available','timed_boost',JSON_OBJECT('effect','${effect}'),UTC_TIMESTAMP()-INTERVAL 30 DAY)`);
  }
  await page.goto('/boosts');
  const cards = page.locator('.inventory-timed-card');
  await expect(cards).toHaveCount(5);
  for (const [width, columns] of [[1920,4], [768,2], [390,1], [320,1]]) {
    await page.setViewportSize({width,height:900});
    const firstRow = await cards.evaluateAll(items => {
      const firstTop = items[0].getBoundingClientRect().top;
      return items.filter(item => Math.abs(item.getBoundingClientRect().top - firstTop) < 1).length;
    });
    expect(firstRow).toBe(columns);
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
  }
  await page.getByRole('button',{name:'Activer Moteurs économes'}).press('Enter');
  const replace = page.getByRole('link',{name:'Remplacer le bonus actif par Offensive renforcée'});
  await expect(replace.locator('..')).toContainText('2 en réserve');
  for (const [width,theme] of [[1920,'dark'],[390,'light']]) {
    runIsolatedSql(project, `UPDATE player SET preferences=JSON_SET(CASE WHEN JSON_TYPE(preferences)='OBJECT' THEN preferences ELSE JSON_OBJECT() END,'$.theme','${theme}') WHERE id=${playerId}`);
    await page.setViewportSize({width,height:900});
    await replace.press('Enter');
    await expect(page.getByRole('heading',{name:'Effet que vous allez perdre'})).toBeVisible();
    await expect(page.locator('.catalogue-cancel')).toContainText('Moteurs économes');
    await expect(page.locator('.catalogue-cancel')).toContainText('Offensive renforcée');
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
    if (width === 1920) await page.getByRole('link',{name:'Garder le bonus actuel'}).press('Enter');
  }
  await page.getByRole('button',{name:'Confirmer le remplacement'}).press('Enter');
  await expect(page.locator('.header-timed-boost')).toContainText('Dégâts en attaque +10 %');
  await expect(replace.locator('..')).toContainText('1 en réserve');
});
