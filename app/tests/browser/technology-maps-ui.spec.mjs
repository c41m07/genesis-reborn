import { test, expect } from './support/isolated-test.mjs';
import { runIsolatedSql } from './support/game-fixtures.mjs';

async function enter(page) {
  const id = crypto.randomUUID().slice(0, 8);
  const email = `maps-ui-${id}@example.test`;
  const password = 'Browser-test-2026!';
  await page.goto('/inscription');
  await page.getByLabel('Adresse email').fill(email);
  await page.getByLabel('Nom de commandant').fill(`MapUI-${id}`);
  await page.getByLabel('Mot de passe (12 caractères minimum)', { exact: true }).fill(password);
  await page.getByLabel('Confirmer le mot de passe').fill(password);
  await page.getByRole('button', { name: 'Créer mon compte' }).click();
  await expect(page).toHaveURL(/connexion/);
  await page.getByLabel('Adresse email').fill(email);
  await page.getByLabel('Mot de passe', { exact: true }).fill(password);
  await page.getByRole('button', { name: /Connexion/ }).click();
  await page.locator('.universe-card').filter({ has: page.getByRole('button') }).first().getByRole('button').click();
  await expect(page).toHaveURL(/planetes\/\d+$/);
  return email;
}

test('Technologie et cartes : captures des trois interfaces', async ({ page }, testInfo) => {
  await enter(page);
  const galaxyStyles = page.locator('link[rel="stylesheet"][href*="/galaxy-map."]');
  const adminStyles = page.locator('link[rel="stylesheet"][href*="/admin-workspaces."]');
  await expect(galaxyStyles).toHaveCount(0);
  await expect(adminStyles).toHaveCount(0);
  await page.emulateMedia({ reducedMotion: 'reduce' });
  for (const [route, name] of [['/technologies', 'technology'], ['/carte', 'map-classic'], ['/carte-v2', 'map-v2']]) {
    await page.goto(route);
    await expect(galaxyStyles).toHaveCount(route === '/technologies' ? 0 : 1);
    await expect(adminStyles).toHaveCount(0);
    await expect(page.locator(route === '/carte-v2' ? '.galaxy-v2' : 'main h1')).toBeVisible();
    for (const width of [1920, 1440, 1280, 768, 390]) {
      await page.setViewportSize({ width, height: 900 });
      await page.evaluate(() => window.scrollTo({ top: 0, behavior: 'instant' }));
      expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
      if ([1440, 390].includes(width)) await page.screenshot({ path: testInfo.outputPath(`${name}-${width}.png`), animations: 'disabled' });
    }
  }
});

test('Images du guide sur téléphone : domaine visible, prérequis, lien direct et fiche native', async ({ page, browser }) => {
  await page.setViewportSize({ width: 390, height: 900 });
  await enter(page);
  const artwork = new Set();
  page.on('request', request => {
    const path = new URL(request.url()).pathname;
    if (path.startsWith('/images/catalog/')) artwork.add(path);
  });
  await page.goto('/technologies');
  const research = page.locator('#technology-domain-research');
  const first = research.locator('.tech-node:visible summary').first();
  await first.scrollIntoViewIfNeeded();
  await first.locator('img').evaluate(image => image.decode());
  await expect(page.locator('.technology-domain[hidden] summary > img')).toHaveCount(0);
  await expect(page.locator('.tech-node[hidden] summary > img')).toHaveCount(0);
  const displayed = await page.locator('.tech-node:visible summary > img, .guide-panorama').evaluateAll(images =>
    images.flatMap(image => image.srcset.split(',').map(candidate => new URL(candidate.trim().split(' ')[0], location.href).pathname))
  );
  expect(artwork.size).toBeGreaterThan(1);
  expect([...artwork].filter(path => !displayed.includes(path))).toEqual([]);
  expect([...artwork].every(path => path.includes('/catalog/guide/'))).toBe(true);
  const imageBytes = await page.evaluate(() => performance.getEntriesByType('resource')
    .filter(entry => new URL(entry.name).pathname.startsWith('/images/catalog/'))
    .reduce((sum, entry) => sum + entry.transferSize, 0));
  // La première vue mesure environ 32 ko. La marge couvre les images proches que le navigateur anticipe.
  expect(imageBytes).toBeLessThan(250000);

  await page.getByRole('button', { name: /^Flotte / }).click();
  await page.getByLabel('Rang', { exact: true }).selectOption('superior');
  await page.getByRole('searchbox', { name: 'Rechercher un élément', exact: true }).fill('fighter');
  const item = page.locator('#tech-ships-fighter-superior');
  await expect(item).toBeVisible();
  await item.locator('summary').scrollIntoViewIfNeeded();
  await item.locator('summary > img').evaluate(image => image.decode());
  await item.locator('summary').press('Enter');
  const detail = page.locator('#technology-detail');
  const requirements = JSON.parse(await item.getAttribute('data-requirements'));
  expect(requirements.length).toBeGreaterThan(0);
  const pictures = [
    { photo: detail.locator('.guide-hero img'), key: 'ships/fighter__superior' },
    ...requirements.map((req, index) => ({
      photo: detail.locator('.guide-row img').nth(index),
      key: req.group + '/' + req.slug + '__' + req.tier,
    })),
  ];
  for (const { photo, key } of pictures) {
    await photo.evaluate(image => image.decode());
    const loaded = await photo.evaluate(image => new URL(image.currentSrc).pathname);
    expect(['/images/catalog/guide/' + key + '-112.webp', '/images/catalog/guide/' + key + '-336.webp']).toContain(loaded);
  }
  const link = page.url();
  await page.goto('/technologies');
  await page.goto(link);
  await expect(detail.getByRole('heading', { level: 2 })).toBeFocused();
  await detail.locator('.guide-hero img').evaluate(image => image.decode());
  await detail.locator('.guide-row button').first().click();
  await detail.locator('.guide-hero img').evaluate(image => image.decode());

  const native = await browser.newContext({ javaScriptEnabled: false, deviceScaleFactor: 2, viewport: { width: 390, height: 900 }, storageState: await page.context().storageState() });
  try {
    const guide = await native.newPage();
    await guide.goto('/technologies#tech-ships-fighter-superior');
    const card = guide.locator('#tech-ships-fighter-superior');
    const nativeArt = card.locator('summary img');
    await nativeArt.evaluate(image => image.decode());
    expect(await nativeArt.evaluate(image => new URL(image.currentSrc).pathname)).toBe('/images/catalog/guide/ships/fighter__superior-336.webp');
    await card.locator('summary').press('Enter');
    await card.getByRole('link', { name: 'Voir la fiche →' }).click();
    await expect(guide).toHaveURL(/section=ships.*#item-fighter-superior$/);
    await expect(guide.locator('#item-fighter-superior')).toBeVisible();
  } finally {
    await native.close();
  }
});

test('Guide technologique : domaines, prérequis réels, filtres, objectif et accès clavier', async ({ page, browser }, testInfo) => {
  const errors = [];
  page.on('pageerror', error => { errors.push(error.message); console.log('Erreur guide : '+error.message); });
  page.on('requestfailed', request => { if(request.url().includes('/build/')) console.log('Asset du guide non chargé : '+request.url()); });
  const email = await enter(page);
  await page.goto('/technologies');
  await expect(page.getByRole('heading', { name: 'Guide technologique', exact: true })).toBeVisible();
  const nodes = page.locator('.tech-node');
  const total = await nodes.count();
  expect(total).toBeGreaterThan(6);
  const navigation = page.getByRole('navigation', { name: 'Domaines technologiques' });
  const query = page.locator('#technology-query');
  const rank = page.getByLabel('Rang', { exact: true });
  const state = page.getByLabel('État', { exact: true });
  const panel = page.locator('#technology-detail');
  await expect(rank).toHaveValue('basic');
  await expect(page.getByRole('button', { name: 'Effacer les filtres' })).toBeHidden();
  await expect(page.locator('.technology-domain:visible')).toHaveCount(1);
  await expect(page.locator('.technology-domain:visible')).toHaveAttribute('data-domain', 'research');
  await expect(page.locator('.tech-node:visible')).toHaveCount(await nodes.locator('xpath=self::*[@data-domain="research" and @data-tier="basic"]').count());
  await expect(page.locator('.technology-tree svg')).toHaveCount(0);
  for (const domain of ['Économie', 'Recherche', 'Flotte', 'Défense']) await expect(navigation.getByRole('button', { name: new RegExp('^'+domain) })).toBeVisible();
  const researchTotal = await nodes.evaluateAll(rows => rows.filter(row => row.dataset.domain === 'research').length);
  await rank.selectOption('');
  await expect(page.getByRole('button', {name:/Voir les .* autres éléments/})).toHaveCount(0);
  await expect(page.locator('.tech-node:visible')).toHaveCount(researchTotal);
  for (const tier of ['basic', 'intermediate', 'superior']) expect(await page.locator(`.tech-node[data-tier="${tier}"]:visible`).count()).toBeGreaterThan(0);
  await page.getByRole('button', { name: 'Effacer les filtres' }).click();
  await expect(query).toBeFocused();
  await expect(rank).toHaveValue('basic');
  await expect(page.locator('.tech-node:visible')).toHaveCount(await nodes.locator('xpath=self::*[@data-domain="research" and @data-tier="basic"]').count());
  for (const [label, key] of [['Économie','economy'],['Flotte','fleet'],['Défense','defense'],['Recherche','research']]) {
    await navigation.getByRole('button', { name: new RegExp('^'+label) }).click();
    await expect(page.locator('.technology-domain:visible')).toHaveCount(1);
    await expect(page.locator('.technology-domain:visible')).toHaveAttribute('data-domain', key);
    await expect(page.locator('.tech-node:visible')).toHaveCount(await page.locator(`.tech-node[data-tier=basic][data-domain="${key}"]`).count());
  }
  // Les filtres se combinent avec le domaine sélectionné.
  await query.fill('vector_propulsion');
  await expect(page.locator('.technology-domain:visible')).toHaveAttribute('data-domain','research');
  await expect(page.locator('.tech-node:visible')).toHaveCount(1);
  const research = page.locator('#tech-vector_propulsion-basic');
  const label = await research.getAttribute('data-label');
  const requirements = JSON.parse(await research.getAttribute('data-requirements'));
  await research.locator('summary').focus();
  await page.keyboard.press('Enter');
  await expect(panel).toBeVisible();
  await expect(panel.getByRole('heading', { name: label, exact: true })).toBeFocused();
  await expect(query).toHaveValue('vector_propulsion');
  await expect(rank).toHaveValue('basic');
  await expect(page.locator('.technology-overview')).toBeHidden();
  const directList = panel.locator('.guide-rows').first();
  await expect(directList.locator('li')).toHaveCount(requirements.length);
  for (const requirement of requirements) {
    await expect(directList).toContainText(requirement.label);
    if (requirement.level !== null) await expect(directList).toContainText(`Niveau ${requirement.current} sur ${requirement.level} requis`);
  }
  const firstRequirement = requirements[0];
  await directList.getByRole('button', { name: firstRequirement.label, exact: true }).click();
  await expect(panel.getByRole('heading', { name: firstRequirement.label, exact: true })).toBeVisible();
  await expect(query).toHaveValue('vector_propulsion');
  await page.keyboard.press('Escape');
  await expect(research.locator('summary')).toBeFocused();
  await research.locator('summary').click();
  const follow = panel.getByRole('button', { name: 'Suivre cet objectif', exact: true });
  for (let step = 0; step < 12 && !await follow.evaluate(el => el === document.activeElement); step++) {
    await page.keyboard.press('Tab');
  }
  await expect(follow).toBeFocused();
  await follow.scrollIntoViewIfNeeded();
  expect(await follow.evaluate(el => {
    const box = el.getBoundingClientRect();
    return [0.5, 0.85].every(x => el.contains(document.elementFromPoint(box.x + x * box.width, box.y + box.height / 2)));
  })).toBe(true);
  await page.keyboard.press('Enter');
  await page.reload();
  await expect(panel.getByRole('heading',{name:label,exact:true})).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(page.locator('[data-technology-graph-target="goal"]')).toContainText(label);
  await navigation.getByRole('button',{name:/^Flotte/}).click();
  await query.fill('fighter');
  const shipMatches = await page.locator('.tech-node:visible').count();
  const goalButton = page.getByRole('button', { name: 'Voir mon objectif' });
  await goalButton.click();
  await expect(panel.getByRole('heading', { name: label, exact: true })).toBeVisible();
  await expect(query).toHaveValue('fighter');
  await expect(page.locator('.technology-overview')).toBeHidden();
  await page.keyboard.press('Escape');
  await expect(page.locator('.tech-node:visible')).toHaveCount(shipMatches);
  await expect(goalButton).toBeFocused();
  await page.locator('#tech-ships-fighter-basic summary').click();
  await panel.getByRole('button',{name:'Voir les dépendances'}).click();
  const previous = panel.locator('details').filter({has:page.locator('summary').filter({hasText:'Étapes précédentes'})});
  await expect(previous).toBeVisible();
  await expect(previous).not.toHaveAttribute('open', '');
  await previous.locator('summary').click();
  await expect(previous).toHaveAttribute('open', '');
  expect(await previous.locator('li').count()).toBeGreaterThan(0);
  await page.keyboard.press('Escape');
  await rank.selectOption('');
  await expect(page.getByRole('button',{name:/Voir les .* autres éléments/})).toHaveCount(0);
  await expect(page.locator('.tech-node[id^="tech-ships-fighter-"]:visible')).toHaveCount(3);
  await page.getByRole('button', { name: 'Effacer les filtres' }).click();
  await navigation.getByRole('button',{name:/^Recherche/}).click();
  await query.fill('lab');
  const lab = page.locator('#tech-buildings-lab-basic');
  const labKey = await lab.getAttribute('data-node-key');
  const expectedUnlocks = await nodes.evaluateAll((rows, key) => rows.filter(row => JSON.parse(row.dataset.parents).includes(key)).map(row => row.dataset.label), labKey);
  await lab.locator('summary').click();
  await panel.getByRole('button',{name:'Voir les dépendances'}).click();
  const unlocks = panel.locator('details').filter({has:page.locator('summary').filter({hasText:'Déblocages directs'})});
  await expect(unlocks.locator('button')).toHaveCount(expectedUnlocks.length);
  await expect(unlocks).not.toHaveAttribute('open','');
  for (const unlock of expectedUnlocks) await expect(panel).toContainText(unlock);
  await unlocks.locator('summary').click();
  await expect(unlocks).toHaveAttribute('open', '');
  await page.keyboard.press('Escape');
  await query.fill('zz-technologie-inexistante');
  await expect(page.getByText('Aucun élément ne correspond à ces filtres.')).toBeVisible();
  await expect(page.locator('.tech-node:visible')).toHaveCount(0);
  await expect(page.getByRole('button', { name: /Voir les .* autres éléments/ })).toBeHidden();
  await page.getByRole('button', { name: 'Effacer les filtres' }).click();
  await state.selectOption('locked');
  expect(await page.locator('.tech-node:visible').count()).toBeGreaterThan(0);
  await expect(page.locator('.tech-node:not([data-filter-state="locked"]):visible')).toHaveCount(0);
  await page.getByRole('button', { name: 'Effacer les filtres' }).click();
  for (const width of [1920, 1440, 1280, 768, 390, 320]) {
    await page.setViewportSize({ width, height: 900 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
    expect(await page.locator('.technology-overview').evaluate(el => el.scrollWidth - el.clientWidth)).toBeLessThanOrEqual(1);
  }
  await goalButton.click();
  await expect(panel).toHaveAttribute('role', 'complementary');
  await expect(panel.getByRole('heading', { name: label, exact: true })).toBeFocused();
  await panel.getByRole('button', {name:'Voir les dépendances'}).press('Enter');
  await expect(panel.getByRole('heading',{name:'Dépendances',exact:true})).toBeVisible();
  await panel.getByRole('button', {name:'Voir les étapes'}).press('Enter');
  await panel.evaluate(el => { el.scrollTop=0; });
  await page.screenshot({ path: testInfo.outputPath('guide-detail-320.png'), animations:'disabled' });
  await page.keyboard.press('Escape');
  await expect(panel).toBeHidden();
  await expect(goalButton).toBeFocused();
  await expect(page.locator('.technology-overview')).not.toHaveAttribute('inert','');
  await page.setViewportSize({width:1440,height:1000});
  await goalButton.click();
  await page.evaluate(() => window.scrollTo({top:0,behavior:'instant'}));
  await page.screenshot({ path:testInfo.outputPath('guide-domaine-1440.png'),fullPage:true,animations:'disabled' });
  await panel.getByRole('link',{name:/Ouvrir la fiche du catalogue|Fiche de l’objectif/}).click();
  const anchor=new URL(page.url()).hash.slice(1);
  expect(anchor).toMatch(/^item-/);
  await expect(page.locator(`[id="${anchor}"]`)).toBeVisible();
  const context=await browser.newContext({javaScriptEnabled:false,storageState:await page.context().storageState()});
  const fallback=await context.newPage();
  await fallback.goto('/technologies');
  await expect(fallback.getByRole('search',{name:'Rechercher dans le guide technologique'})).toBeHidden();
  await expect(fallback.locator('.tech-node:visible')).toHaveCount(total);
  await fallback.locator('#tech-vector_propulsion-basic summary').click();
  await expect(fallback.locator('#tech-vector_propulsion-basic .tech-node-details')).toBeVisible();
  await context.close();
  runIsolatedSql(process.env.BROWSER_ROUTER, `UPDATE player SET preferences=JSON_SET(CASE WHEN JSON_TYPE(preferences)='OBJECT' THEN preferences ELSE JSON_OBJECT() END,'$.theme','light') WHERE email='${email}'`);
  await page.goto('/technologies');
  await expect(page.locator('body')).toHaveAttribute('data-theme','light');
  await goalButton.click();
  await page.screenshot({path:testInfo.outputPath('guide-clair-1440.png'),fullPage:true,animations:'disabled'});
  await page.keyboard.press('Escape');
  await page.getByRole('button',{name:'Retirer l’objectif'}).click();
  await expect(query).toBeFocused();
  await expect(goalButton).toBeHidden();
  await page.reload();
  await expect(page.locator('[data-technology-graph-target="goal"]')).toContainText('Aucun objectif sélectionné');
  runIsolatedSql(process.env.BROWSER_ROUTER, `UPDATE player_universe pu JOIN player p ON p.id=pu.player_id SET pu.catalog_unlocks=JSON_SET(COALESCE(pu.catalog_unlocks,JSON_OBJECT()), '$."universe:technologies:vector_propulsion:basic"', true) WHERE p.email='${email}'`);
  await page.goto('/technologies');
  await query.fill('vector_propulsion');
  await research.locator('summary').click();
  await expect(panel).not.toContainText('Accès acquis définitivement');
  await expect(panel.locator('.guide-rows li[data-state="historical"]')).toHaveCount(0);
  // Une ancienne clé ne suffit plus ; seule la clé issue de la nouvelle grille est acquise.
  runIsolatedSql(process.env.BROWSER_ROUTER, `UPDATE player_universe pu JOIN player p ON p.id=pu.player_id SET pu.catalog_unlocks=JSON_SET(pu.catalog_unlocks, '$."v2:universe:technologies:vector_propulsion:basic"', true) WHERE p.email='${email}'`);
  await page.goto('/technologies');
  await query.fill('vector_propulsion');
  await research.locator('summary').click();
  await expect(panel).toContainText('Accès acquis définitivement');
  expect(await panel.locator('.guide-rows li').count()).toBeGreaterThan(0);
  await expect(panel.locator('.guide-rows li:not([data-state="historical"])')).toHaveCount(0);
  expect(errors).toEqual([]);
});

test('Liste des systèmes : systèmes connu/inconnu, tableau défilant et sans JS', async ({ page, browser }, testInfo) => {
  const email = await enter(page);
  await page.goto('/carte-v2');
  const data = JSON.parse(await page.locator('.galaxy-v2').getAttribute('data-galaxy-v2-map-value'));
  const known = data.systems.find(system => system.planets.some(planet => planet.ownedByCurrentPlayer));
  const unknown = data.systems.find(system => !system.known);
  expect(known).toBeTruthy();
  expect(unknown).toBeTruthy();
  await page.goto('/carte');
  await page.getByLabel('Système', { exact: true }).selectOption(String(known.id));
  await page.getByRole('button', { name: 'Afficher le système' }).click();
  const planets = page.locator('.galaxy-index-planets');
  await expect(planets).toBeVisible();
  await expect(planets.getByRole('link', { name: /Gérer/ })).toBeVisible();
  const knownUrl = page.url();
  for (const width of [1920, 1440, 1280, 768, 390]) {
    await page.setViewportSize({ width, height: 900 });
    await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
  }
  const scroll = page.getByRole('region', { name: 'Liste des systèmes, zone défilante' });
  // Après les changements de largeur, le focus peut encore faire défiler toute la
  // page. Placer d’abord la région à l’écran isole le défilement interne au clavier.
  await scroll.scrollIntoViewIfNeeded();
  await expect(scroll).toBeInViewport({ ratio: 0.99 });
  await expect.poll(() => scroll.evaluate(element => element.scrollHeight - element.clientHeight)).toBeGreaterThan(0);
  await scroll.focus();
  await expect(scroll).toBeFocused();
  const initialScrollTop = await scroll.evaluate(element => element.scrollTop);
  await page.keyboard.press('ArrowDown');
  await expect.poll(() => scroll.evaluate(element => element.scrollTop)).toBeGreaterThan(initialScrollTop);
  await page.evaluate(() => window.scrollTo({ top: 0, behavior: 'instant' }));
  await page.screenshot({ path: testInfo.outputPath('map-classic-table-390.png'), fullPage: true, animations: 'disabled' });
  await planets.getByRole('link', { name: /Gérer/ }).focus();
  await expect(planets.getByRole('link', { name: /Gérer/ })).toBeFocused();
  await page.screenshot({ path: testInfo.outputPath('map-classic-actions-390.png'), fullPage: true, animations: 'disabled' });
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL(/planetes\/\d+/);
  await page.goto(knownUrl);
  await page.getByLabel('Système', { exact: true }).selectOption(String(unknown.id));
  await page.getByRole('button', { name: 'Afficher le système' }).click();
  await expect(page.locator('.galaxy-unknown-panel')).toBeVisible();
  await expect(planets).toHaveCount(0);
  await expect(page.locator('.galaxy-system-panel').getByRole('link', { name: /Gérer|Ravitailler/ })).toHaveCount(0);
  const context = await browser.newContext({ javaScriptEnabled: false, storageState: await page.context().storageState() });
  const fallback = await context.newPage();
  await fallback.goto(knownUrl);
  await expect(fallback.getByRole('region', { name: 'Liste des systèmes, zone défilante' })).toBeVisible();
  await expect(fallback.locator('.galaxy-index-planets').getByRole('link', { name: /Gérer/ })).toBeVisible();
  await context.close();
  runIsolatedSql(process.env.BROWSER_ROUTER, `UPDATE player SET preferences=JSON_SET(CASE WHEN JSON_TYPE(preferences)='OBJECT' THEN preferences ELSE JSON_OBJECT() END,'$.theme','light') WHERE email='${email}'`);
  await page.goto(knownUrl);
  await page.evaluate(() => window.scrollTo({ top: 0, behavior: 'instant' }));
  await page.screenshot({ path: testInfo.outputPath('map-classic-light-390.png'), fullPage: true, animations: 'disabled' });
});

test('V2 : parcours complet au clavier, focus et retour sans canvas', async ({ page, browser }, testInfo) => {
  await enter(page);
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await page.goto('/carte-v2');
  const data = JSON.parse(await page.locator('.galaxy-v2').getAttribute('data-galaxy-v2-map-value'));
  const known = data.systems.find(system => system.planets.some(planet => planet.ownedByCurrentPlayer));
  const planet = known.planets.find(item => item.ownedByCurrentPlayer);
  const search = page.getByRole('searchbox', { name: 'Rechercher un système ou une planète connue' });
  await expect(page.getByRole('button', { name: 'Effacer la recherche' })).toBeHidden();
  await search.fill('Système');
  const results = page.locator('.gv2-search-results button');
  await search.press('ArrowDown');
  await expect(results.first()).toBeFocused();
  await page.keyboard.press('ArrowDown');
  await expect(results.nth(1)).toBeFocused();
  await page.keyboard.press('ArrowUp');
  await expect(results.first()).toBeFocused();
  await page.keyboard.press('Escape');
  await expect(search).toBeFocused();
  await expect(page.locator('.gv2-search-results')).toBeHidden();
  await search.fill('zz-introuvable');
  await expect(page.locator('.gv2-search-empty')).toContainText('Aucun résultat connu');
  await expect(page.locator('[data-galaxy-v2-target="searchStatus"]')).toContainText('0 résultat');
  await page.getByRole('button', { name: 'Effacer la recherche' }).click();
  await expect(search).toBeFocused();
  await expect(search).toHaveValue('');
  await search.fill(known.name);
  await search.press('ArrowDown');
  await page.keyboard.press('Enter');
  const systemPanel = page.getByRole('complementary', { name: 'Informations sur le système sélectionné' });
  await expect(systemPanel.locator('h2')).toBeFocused();
  const choice = systemPanel.getByRole('button').filter({ hasText: planet.name });
  await choice.focus();
  await page.keyboard.press('Enter');
  const planetPanel = page.getByRole('complementary', { name: 'Informations sur la planète sélectionnée' });
  await expect(planetPanel.locator('h2')).toBeFocused();
  await expect(systemPanel).toBeHidden();
  await expect(planetPanel).toContainText(planet.coordinates);
  for (const width of [1920, 1440, 1280, 768, 390]) {
    await page.setViewportSize({ width, height: 900 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
    const panel = await planetPanel.boundingBox();
    expect(panel.x).toBeGreaterThanOrEqual(0);
    expect(panel.x + panel.width).toBeLessThanOrEqual(width);
    const controls = await page.locator('.gv2-map-controls').boundingBox();
    const overlaps = controls.x < panel.x + panel.width && controls.x + controls.width > panel.x && controls.y < panel.y + panel.height && controls.y + controls.height > panel.y;
    expect(overlaps, 'les commandes de zoom doivent laisser les informations et leur fermeture accessibles').toBe(false);
  }
  await page.screenshot({ path: testInfo.outputPath('map-v2-planet-390.png'), animations: 'disabled' });
  await page.keyboard.press('Escape');
  await expect(choice).toBeFocused();
  await expect(systemPanel).toBeVisible();
  await page.keyboard.press('Enter');
  await planetPanel.getByRole('button', { name: /Vue rapprochée/ }).focus();
  await page.keyboard.press('Enter');
  await expect(page.locator('canvas.gv2-canvas--planet')).toHaveClass(/is-active/);
  await page.keyboard.press('Escape');
  await expect(choice).toBeFocused();
  await page.keyboard.press('Escape');
  await expect(search).toBeFocused();
  await expect(systemPanel).toBeHidden();
  const context = await browser.newContext({ javaScriptEnabled: false, storageState: await page.context().storageState() });
  const fallback = await context.newPage();
  await fallback.goto('/carte-v2');
  await fallback.getByRole('link', { name: 'Liste des systèmes', exact: true }).click();
  await expect(fallback).toHaveURL(/carte(?:\?.*)?$/);
  await expect(fallback.getByRole('button', { name: 'Afficher le système' })).toBeVisible();
  await context.close();
});
