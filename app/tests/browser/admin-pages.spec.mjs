import { localFormTime } from './support/local-form-time.mjs';
import { test, expect } from './support/isolated-test.mjs';
import { execFileSync } from 'node:child_process';
import AxeBuilder from '@axe-core/playwright';
import { queryIsolatedSql, runIsolatedSql } from './support/game-fixtures.mjs';

async function admin(page) {
  const suffix=crypto.randomUUID().slice(0,8), email=`admin-pages-${suffix}@example.test`, password=crypto.randomUUID()+'aA1!';
  await page.goto('/inscription');await page.getByLabel('Adresse email').fill(email);await page.getByLabel('Nom de commandant').fill(`AdminPages-${suffix}`);
  await page.getByLabel('Mot de passe (12 caractères minimum)',{exact:true}).fill(password);await page.getByLabel('Confirmer le mot de passe').fill(password);
  await page.getByRole('button',{name:'Créer mon compte'}).click();await expect(page).toHaveURL(/connexion/);
  execFileSync('docker',['compose','-p',process.env.BROWSER_ROUTER,'--env-file','.env.local','exec','-T','app','php','bin/console','app:admin:grant',email],{stdio:['ignore','pipe','pipe']});
  await page.getByLabel('Adresse email').fill(email);await page.getByLabel('Mot de passe',{exact:true}).fill(password);await page.getByRole('button',{name:/Connexion/}).click();
  const universe=Number(queryIsolatedSql(process.env.BROWSER_ROUTER,"SELECT id FROM universe WHERE slug='omega-1'"));
  return {email,password,universe};
}

test('Pages administratives : liens directs, thèmes, clavier, ancres et rendu responsive',async({page},testInfo)=>{
  test.setTimeout(180000);
  const {email,universe}=await admin(page),base=`/admin/universes/${universe}`;
  const routes=['/admin/univers','/admin/universes/nouveau',`${base}/gerer`,`${base}/catalogue/buildings`,`${base}/catalogue/technologies`,`${base}/catalogue/ships`,`${base}/catalogue/defenses`,`${base}/catalogue/ships/fighter`,'/admin/events','/admin/events/nouveau','/admin/projets-guilde','/admin/projets-guilde/nouveau',`/admin/rotations?universe=${universe}`,`/admin/rotations/nouveau?universe=${universe}`,`/admin/rotations/${universe}/exploration/modifier`];
  for(const theme of ['dark','light']) {
    runIsolatedSql(process.env.BROWSER_ROUTER,`UPDATE player SET preferences=JSON_SET(CASE WHEN JSON_TYPE(preferences)='OBJECT' THEN preferences ELSE JSON_OBJECT() END,'$.theme','${theme}') WHERE email='${email}'`);
    for(const width of [1920,768,390]) {
      await page.setViewportSize({width,height:900});
      for(const [index,route] of routes.entries()) {
        expect((await page.goto(route)).status()).toBe(200);
        await expect(page.locator('body')).toHaveAttribute('data-theme',theme);
        await expect(page.locator('h1')).toHaveCount(1);
        await expect(page.locator('.admin-primary-link[aria-current="location"]')).toHaveCount(1);
        await expect(page.locator('.page-contents')).toHaveCount(0);
        if (route === '/admin/events') {
          const actions = page.locator('.page-heading .admin-event-heading-actions');
          await expect(actions.getByRole('link', { name: 'Créer un événement guidé' })).toHaveCount(1);
          await expect(actions.getByRole('link', { name: 'Création avancée' })).toHaveCount(1);
          await expect(page.locator('#admin-main a[href="/admin/events/assistant"]')).toHaveCount(1);
        }
        await expect.poll(()=>page.evaluate(()=>document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
        if(width===390 && [1,2,7,9,11,14].includes(index)) {
          const result=await new AxeBuilder({page}).include('#admin-main').withTags(['wcag2a','wcag2aa','wcag21a','wcag21aa','wcag22aa']).analyze();
          expect(result.violations).toEqual([]);
          await page.screenshot({path:testInfo.outputPath(`admin-${index}-${theme}-${width}.png`),fullPage:true,animations:'disabled'});
        }
      }
    }
  }
  // Les états conditionnels utilisent aussi des couleurs lisibles en thème clair.
  for(const status of ['active','closed']) {
    runIsolatedSql(process.env.BROWSER_ROUTER,`UPDATE universe SET status='${status}',ends_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 DAY) WHERE id=${universe}`);
    for(const theme of ['dark','light']) {
      runIsolatedSql(process.env.BROWSER_ROUTER,`UPDATE player SET preferences=JSON_SET(preferences,'$.theme','${theme}') WHERE email='${email}'`);
      await page.goto(`${base}/gerer`);await expect(page.locator('body')).toHaveAttribute('data-theme',theme);
      await expect(page.locator('.admin-universe-alerts .is-warning')).toBeVisible();
      expect((await new AxeBuilder({page}).include('#admin-main').withTags(['wcag2a','wcag2aa','wcag21a','wcag21aa','wcag22aa']).analyze()).violations).toEqual([]);
    }
  }
  await page.goto(`${base}/catalogue#ships-fighter`);await expect(page).toHaveURL(new RegExp(`${base}/catalogue/ships/fighter#ships-fighter$`));
  await page.goto('/admin/univers#admin-universe-'+universe);await expect(page).toHaveURL(new RegExp(`${base}/gerer#admin-universe-${universe}$`));
  const all=page.getByRole('navigation',{name:'Pages de cette rubrique'}).getByRole('link',{name:'Liste des univers',exact:true});
  await all.focus();await expect(all).toBeFocused();await page.keyboard.press('Enter');await expect(page).toHaveURL(/\/admin\/univers$/);
  await page.goBack();await expect(page).toHaveURL(new RegExp(`${base}/gerer#admin-universe-${universe}$`));await page.reload();await expect(page.getByRole('heading',{level:1})).toContainText('Gérer');
});

test('Modèles de rotations : édition périmée, univers isolés et création native sans JS',async({page,browser,baseURL})=>{
  test.setTimeout(120000);
  const {email,password,universe}=await admin(page),project=process.env.BROWSER_ROUTER;
  await page.goto(`/admin/rotations/${universe}/exploration/modifier`);
  const stale=await page.context().newPage();await stale.goto(page.url());
  await page.getByLabel('Nom de la rotation',{exact:true}).fill('Rotation modifiée par navigation');
  await page.getByLabel('Motif de l’enregistrement',{exact:true}).fill('Édition vérifiée');
  await page.getByRole('button',{name:'Enregistrer le modèle',exact:true}).click();
  await expect(page.getByRole('status')).toContainText('Modèle modifié');
  await stale.getByLabel('Nom de la rotation',{exact:true}).fill('Saisie périmée conservée');
  await stale.getByLabel('Motif de l’enregistrement',{exact:true}).fill('Ancienne fiche');
  await stale.getByRole('button',{name:'Enregistrer le modèle',exact:true}).click();
  await expect(stale.getByRole('alert')).toContainText('Ce modèle a changé');
  await expect(stale.getByLabel('Nom de la rotation',{exact:true})).toHaveValue('Saisie périmée conservée');
  const context=await browser.newContext({baseURL,javaScriptEnabled:false,viewport:{width:390,height:900}}),native=await context.newPage();
  await native.goto('/connexion');await native.getByLabel('Adresse email').fill(email);await native.getByLabel('Mot de passe',{exact:true}).fill(password);await native.getByRole('button',{name:/Connexion/}).click();
  await native.goto(`/admin/rotations/nouveau?universe=${universe}`);await native.getByLabel('Nom de la rotation').fill('Rotation native');
  await native.getByLabel('Objectif suivi').selectOption('exploration');await native.getByLabel('Format de la rotation').selectOption('individual');
  await native.getByLabel('Attribution du boost').selectOption('all_contributors');await native.getByLabel('Motif de l’enregistrement').fill('Création sans JavaScript');
  await native.getByRole('button',{name:'Créer la rotation hebdomadaire'}).click();await expect(native.getByRole('status')).toContainText('Modèle créé');
  const definitions=JSON.parse(queryIsolatedSql(project,`SELECT JSON_EXTRACT(game_settings,'$.weekly_rotations') FROM universe WHERE id=${universe}`));
  const created=definitions.find(item=>item.name==='Rotation native');expect(created).toBeTruthy();
  const other=Number(queryIsolatedSql(project,"SELECT id FROM universe WHERE slug='turbo-1'"));
  expect((await native.goto(`/admin/rotations/${other}/${created.key}/modifier`)).status()).toBe(404);
  await native.goto('/admin/projets-guilde');await native.getByRole('link',{name:'Créer un modèle de projet',exact:true}).click();await expect(native.getByLabel('Nom du projet',{exact:true})).toBeVisible();
  await context.close();await stale.close();
});

test('Audit console : repères de lecture et contexte visibles sans modifier les données', async ({ page }) => {
  test.setTimeout(120000);
  const { email, universe } = await admin(page);
  const project = process.env.BROWSER_ROUTER;
  const contextName = queryIsolatedSql(project, 'SELECT name FROM universe WHERE id=' + universe);
  const state = () => queryIsolatedSql(project, 'SELECT COUNT(*) FROM game_event');
  const initialEvents = state();
  const now = new Date(Date.now() + 3600000);
  for (const { theme, width, height } of [{ theme: 'dark', width: 1920, height: 1080 }, { theme: 'light', width: 390, height: 844 }]) {
    runIsolatedSql(project, 'UPDATE player SET preferences=JSON_OBJECT(\'theme\',\'' + theme + '\') WHERE email=\'' + email + '\'');
    await page.setViewportSize({ width, height });
    for (const route of ['/admin', '/admin/joueurs', '/admin/moderation', '/admin/feedbacks', '/admin/dossiers', '/admin/permissions', '/admin/guildes', '/admin/juridique/cgu', '/admin/events', '/admin/exploitation', '/admin/securite', '/admin/journal', '/admin/transports', '/admin/universes/' + universe + '/gerer', '/admin/universes/' + universe + '/boites', '/admin/universes/nouveau']) {
      expect((await page.goto(route)).status()).toBe(200);
      await expect(page.locator('body')).toHaveAttribute('data-theme', theme);
      await expect(page.locator('h1')).toHaveCount(1);
      await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
      if (route.endsWith('/gerer')) {
        const danger = page.locator('.admin-danger-zone');
        await danger.getByText('Zone de suppression définitive').click();
        await expect(danger.getByText(contextName, { exact: true }).first()).toBeVisible();
        await expect(danger.getByRole('button', { name: 'Supprimer définitivement l’univers' })).toBeVisible();
        await danger.getByRole('link', { name: 'Annuler et revenir aux univers' }).click();
        await expect(page).toHaveURL(/\/admin\/univers$/);
      }
      if (route.endsWith('/permissions')) await expect(page.getByRole('heading', { name: 'Capacités raccordées · lecture seule' })).toBeVisible();
      if (route.endsWith('/juridique/cgu')) {
        await expect(page.getByText('Aperçu privé · non publié', { exact: true })).toBeVisible();
        await expect(page.getByRole('link', { name: 'Retour à l’exploitation' })).toBeVisible();
      }
      if (route.endsWith('/boites')) await expect(page.locator('.admin-topbar')).toContainText('Univers : ' + contextName);
      if (route.endsWith('/nouveau')) await expect(page.getByRole('button', { name: 'Créer l’univers' })).toHaveAccessibleDescription(/ouvert dès sa création/);
      if (route.endsWith('/events')) {
        const link = page.getByRole('link', { name: 'Créer un événement guidé', exact: true });
        await expect(link).toHaveCount(1);
        await link.focus();
        await page.keyboard.press('Enter');
        await expect(page.getByText('Étape 1 sur 3', { exact: true })).toBeVisible();
        await page.getByRole('link', { name: 'Choisir ce modèle : Annonce', exact: true }).click();
        await expect(page.getByText('Étape 2 sur 3', { exact: true })).toBeVisible();
        await page.getByLabel('Nom de l’événement').fill('Annonce de recette privée');
        await page.getByLabel('Description pour les joueurs').fill('Une annonce non publiée.');
        await page.getByLabel('Début (Europe/Paris)').fill(localFormTime(now));
        await page.getByLabel('Fin (Europe/Paris)').fill(localFormTime(new Date(+now + 3600000)));
        await page.getByRole('button', { name: 'Voir l’aperçu', exact: true }).click();
        await expect(page.getByText('Étape 3 sur 3 · non publié', { exact: true })).toBeVisible();
        await expect(page.getByRole('region', { name: 'Contenu proposé aux joueurs' })).toContainText('Une annonce non publiée.');
        await expect(page.getByRole('region', { name: 'Portée et confirmation' }).getByRole('button', { name: 'Confirmer et planifier' })).toBeVisible();
        await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
      }
    }
  }
  expect(state()).toBe(initialEvents);
});

test('Les éditeurs de compte et d’univers conservent leur rubrique sur mobile et ordinateur', async ({page}, testInfo) => {
  const {email, universe} = await admin(page);
  await page.locator('.universe-card').filter({ has: page.getByRole('button') }).first().getByRole('button').click();
  await expect(page).toHaveURL(/planetes\/\d+$/);
  const project = process.env.BROWSER_ROUTER;
  const [player, empire] = queryIsolatedSql(project,
    `SELECT id,current_player_universe_id FROM player WHERE email='${email}'`).split(/\s+/);
  const pages = [
    ['/admin/contenus', 'events'],
    ['/admin/transmissions', 'events'],
    [`/admin/joueurs/${player}/apparence`, 'players'],
    [`/admin/joueurs/${player}/empires/${empire}/statut`, 'players'],
    [`/admin/univers/${universe}/bourse`, 'universe'],
    [`/admin/univers/${universe}/campagne`, 'universe'],
    ['/admin/sauvegardes', 'ops'],
  ];
  for (const [width, theme] of [[1920, 'dark'], [390, 'light']]) {
    await page.setViewportSize({width, height:width === 390 ? 844 : 1080});
    runIsolatedSql(project, `UPDATE player SET preferences=JSON_OBJECT('theme','${theme}') WHERE id=${Number(player)}`);
    for (const [index, [route, group]] of pages.entries()) {
      expect((await page.goto(route)).status()).toBe(200);
      await expect(page.locator('body')).toHaveAttribute('data-console-group', group);
      await expect(page.locator('body')).toHaveAttribute('data-theme', theme);
      await expect(page.locator('main h1')).toHaveCount(1);
      if (route === '/admin/contenus') {
        const description = page.getByLabel('Conditions d’obtention');
        const fillsColumn = await description.evaluate(field =>
          field.getBoundingClientRect().width >= field.closest('form').clientWidth - 2);
        expect(fillsColumn).toBe(true);
      }
      if (width === 390 && route === '/admin/transmissions') {
        await expect(page.locator('.admin-section-navigation')).toBeHidden();
        const menu = page.getByRole('button', {name:'Menu d’administration'});
        await menu.press('Enter');
        await expect(page.locator('#admin-navigation-panel').getByRole('link', {name:'Patchnotes'})).toBeVisible();
        await menu.press('Escape');
        await expect(menu).toBeFocused();
      }
      const trail = page.getByRole('navigation', {name:'Fil d’Ariane'});
      await expect(trail.locator('a').nth(1)).toHaveAttribute('href', '/admin/rubriques/' + group);
      await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
      await page.screenshot({path:testInfo.outputPath(`editeur-${index}-${theme}-${width}.png`), animations:'disabled'});
    }
    await page.getByRole('navigation', {name:'Fil d’Ariane'}).getByRole('link', {name:'Exploitation'}).press('Enter');
    await expect(page).toHaveURL(/\/admin\/rubriques\/ops$/);
  }
});
