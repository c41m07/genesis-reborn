import { localFormTime } from './support/local-form-time.mjs';
import { test, expect } from './support/isolated-test.mjs';
import { execFileSync } from 'node:child_process';
import AxeBuilder from '@axe-core/playwright';
import { accelerateTravelingMission, runIsolatedSql, queryIsolatedSql } from './support/game-fixtures.mjs';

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
  return { email, playerId, memberId, planetId, universeId };
}

async function post(page, url, form) {
  return page.evaluate(async ({url,form}) => (await fetch(url,{method:'POST',body:new URLSearchParams(form)})).status,{url,form});
}

const future=minutes=>localFormTime(new Date(Date.now() + minutes * 60000));
async function define(page,model,own,name) {
  await page.goto(`/admin/events/assistant?model=${model}`);await page.getByLabel('Nom de l’événement').fill(name);await page.getByLabel('Description pour les joueurs').fill('Événement préparé avec aperçu.');
  await page.getByLabel('Univers concerné').selectOption(String(own.universeId));await page.getByLabel('Début (Europe/Paris)').fill(future(10));await page.getByLabel('Fin (Europe/Paris)').fill(future(60));
}

test('Assistant : défi, aperçu sans publication, contributions et boîte attribuée automatiquement',async({page,browser},testInfo)=>{
  test.setTimeout(180000);const peer=await browser.newPage();const other=await enter(peer);const own=await enter(page,true);const project=process.env.BROWSER_ROUTER;const name='Défi guidé '+crypto.randomUUID().slice(0,6);
  await define(page,'challenge',own,name);await page.getByLabel('Objectif collectif à atteindre').fill('3');await page.getByLabel('Contribution minimale par joueur').fill('2');await page.getByLabel('Un objet par participant éligible').selectOption('resource_box');await page.getByLabel('Format si la récompense est une boîte').selectOption('small');await page.getByRole('button',{name:'Voir l’aperçu'}).click();
  await expect(page.getByRole('heading',{name:'Aperçu avant planification'})).toBeVisible();await expect(page.getByRole('region',{name:'Contenu proposé aux joueurs'})).toContainText(name);await expect(page.getByRole('region',{name:'Portée et confirmation'}).getByRole('button',{name:'Confirmer et planifier'})).toBeVisible();await expect(page.locator('main')).toContainText('4 000,00');expect(Number(queryIsolatedSql(project,"SELECT COUNT(*) FROM boost_event WHERE JSON_UNQUOTE(JSON_EXTRACT(configuration,'$.guided'))='true'"))).toBe(0);
  const key=page.url().split('/').pop();const form=page.locator('main form');const data=await form.evaluate(f=>Object.fromEntries(new FormData(f)));const action=await form.getAttribute('action');
  await page.getByRole('button',{name:'Confirmer et planifier'}).click();await expect(page).toHaveURL(/admin\/defis\/\d+$/);const id=Number(page.url().split('/').pop());
  await expect(page.locator('h1')).toHaveText(name);await post(page,action,data);expect(Number(queryIsolatedSql(project,`SELECT COUNT(*) FROM boost_event WHERE event_key='guided-${key}'`))).toBe(1);expect(await post(page,action,{...data,_token:'invalid'})).toBe(403);
  expect((await peer.goto(`/admin/defis/${id}`)).status()).toBe(403);await peer.goto(`/evenements/defis/${id}`);await expect(peer.locator('h1')).toHaveText(name);
  for(const theme of ['dark','light']) {
    runIsolatedSql(project,`UPDATE player SET preferences=JSON_SET(CASE WHEN JSON_TYPE(preferences)='OBJECT' THEN preferences ELSE JSON_OBJECT() END,'$.theme','${theme}') WHERE id=${own.playerId}`);
    for(const width of [1440,390]) {await page.setViewportSize({width,height:900});await page.reload();await expect(page.locator('body')).toHaveAttribute('data-theme',theme);expect(await page.evaluate(()=>document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);expect((await new AxeBuilder({page}).withTags(['wcag2a','wcag2aa','wcag21aa']).analyze()).violations).toEqual([]);await page.screenshot({path:testInfo.outputPath(`guided-${theme}-${width}.png`),fullPage:true});}
  }
  runIsolatedSql(project,`UPDATE boost_event SET scheduled_at=UTC_TIMESTAMP()-INTERVAL 1 MINUTE WHERE id=${id}`);
  await expect.poll(()=>queryIsolatedSql(project,`SELECT status FROM boost_event WHERE id=${id}`),{timeout:20000}).toBe('active');
  runIsolatedSql(project,`INSERT INTO boost_event_contribution (event_id,player_universe_id,source_key,value) VALUES (${id},${own.memberId},'ui-own',2),(${id},${other.memberId},'ui-other',1)`);
  runIsolatedSql(project,`UPDATE boost_event SET total_contribution=3,ends_at=UTC_TIMESTAMP()-INTERVAL 2 SECOND WHERE id=${id}`);
  await expect.poll(()=>queryIsolatedSql(project,`SELECT status FROM boost_event WHERE id=${id}`),{timeout:20000}).toBe('closed');
  const rewardKey=`event-guided-${key}-player-${own.memberId}`;expect(queryIsolatedSql(project,`SELECT kind FROM player_boost WHERE source_key='${rewardKey}'`)).toBe('resource_box');expect(Number(queryIsolatedSql(project,`SELECT COUNT(*) FROM player_boost WHERE source_key='event-guided-${key}-player-${other.memberId}'`))).toBe(0);
  await page.reload();await expect(page.locator('table')).toContainText('Boîte');await expect(page.locator('table tbody tr')).toHaveCount(2);
  await peer.goto(`/evenements/defis/${id}`);await expect(peer.locator('main')).toContainText('Vous n’avez pas rempli');
  await page.goto(`/evenements/defis/${id}`);await expect(page.locator('main')).toContainText('disponible dans votre inventaire');await page.setViewportSize({width:390,height:900});expect((await new AxeBuilder({page}).withTags(['wcag2a','wcag2aa','wcag21aa']).analyze()).violations).toEqual([]);await page.screenshot({path:testInfo.outputPath('player-challenge-390.png'),fullPage:true});
  runIsolatedSql(project,`UPDATE planet_resource SET current_stock=1000,last_updated_at=UTC_TIMESTAMP() WHERE planet_id=${own.planetId}`);
  await page.goto('/inventaire/boites');const box=page.locator('.resource-box-card');await box.getByLabel('Colonie de destination').selectOption(String(own.planetId));await box.getByRole('button').click();await page.getByRole('dialog').getByRole('button',{name:'Ouvrir cette boîte'}).click();await expect(page.locator('.flash.success')).toContainText('Boîte ouverte');expect(queryIsolatedSql(project,`SELECT status FROM player_boost WHERE source_key='${rewardKey}'`)).toBe('used');
  const foreign=await browser.newPage();await enter(foreign,false,'Turbo');expect((await foreign.goto(`/evenements/defis/${id}`)).status()).toBe(404);await foreign.close();await peer.close();
});

test('Assistant : bonus annoncé, annulation confirmée et ancien aperçu protégé',async({page})=>{
  test.setTimeout(120000);const own=await enter(page,true);const project=process.env.BROWSER_ROUTER;const name='Bonus guidé '+crypto.randomUUID().slice(0,6);
  await define(page,'bonus',own,name);await page.getByLabel('Bonus de production (%)').fill('15');await page.getByRole('button',{name:'Voir l’aperçu'}).click();await expect(page.locator('main')).toContainText('Production des ressources +15 %');await page.getByRole('link',{name:'← Modifier les réglages'}).click();await expect(page.getByLabel('Nom de l’événement')).toHaveValue(name);await expect(page.getByLabel('Bonus de production (%)')).toHaveValue('15');await page.getByRole('button',{name:'Voir l’aperçu'}).click();const key=page.url().split('/').pop();await page.getByRole('button',{name:'Confirmer et planifier'}).click();
  const id=Number(queryIsolatedSql(project,`SELECT id FROM game_event WHERE JSON_UNQUOTE(JSON_EXTRACT(parameters,'$.guided_key'))='${key}'`));const article=page.locator('article.panel').filter({has:page.getByRole('heading',{name,exact:true})});await expect(article).toContainText('Production +15 %');
  await article.locator('.admin-event-cancel > summary').focus();await page.keyboard.press('Enter');
  await expect(article.getByLabel('Motif d’annulation')).toBeVisible();
  await article.getByLabel('Motif d’annulation').fill('Report de la fenêtre');await article.getByRole('button',{name:'Annuler cet événement guidé'}).click();expect(queryIsolatedSql(project,`SELECT status FROM game_event WHERE id=${id}`)).toBe('planned');
  await article.getByRole('checkbox').check();await article.getByRole('button',{name:'Annuler cet événement guidé'}).click();await expect(page.locator('.flash.success')).toContainText('Événement annulé');expect(queryIsolatedSql(project,`SELECT status FROM game_event WHERE id=${id}`)).toBe('cancelled');
});

test('Assistant sans JavaScript : annonce globale et parcours clavier',async({browser})=>{
  test.setTimeout(120000);const context=await browser.newContext({javaScriptEnabled:false});const page=await context.newPage();const own=await enter(page,true);const name='Annonce sans JS '+crypto.randomUUID().slice(0,6);
  await define(page,'announcement',own,name);await page.getByLabel('Univers concerné').selectOption('0');await page.getByRole('button',{name:'Voir l’aperçu'}).click();await expect(page.locator('main')).toContainText('Tous les univers');await page.getByRole('button',{name:'Confirmer et planifier'}).focus();await page.keyboard.press('Enter');await expect(page.locator('main')).toContainText(name);await context.close();
});


test('Suppression : défi inutilisé supprimé, événement commencé archivé et accès protégés',async({page,browser},testInfo)=>{
  test.setTimeout(120000);const own=await enter(page,true), project=process.env.BROWSER_ROUTER;
  await define(page,'challenge',own,'Défi à supprimer');await page.getByLabel('Objectif collectif à atteindre').fill('3');
  await page.getByRole('button',{name:'Voir l’aperçu'}).click();await page.getByRole('button',{name:'Confirmer et planifier'}).click();
  await expect(page).toHaveURL(/admin\/defis\/\d+$/);const id=Number(page.url().split('/').pop());
  expect(await post(page,`/admin/defis/${id}/retirer`,{_token:'invalid',confirmed:'1',reason:'Test'})).toBe(403);
  const removal=page.locator('form[action$="/retirer"]');const data=await removal.evaluate(f=>Object.fromEntries(new FormData(f)));
  await post(page,`/admin/defis/${id}/retirer`,{...data,reason:'Sans confirmation'});
  expect(Number(queryIsolatedSql(project,`SELECT COUNT(*) FROM boost_event WHERE id=${id}`))).toBe(1);
  await page.goto(`/admin/defis/${id}`);await page.locator('details').getByText('Supprimer ce défi',{exact:true}).click();
  await page.getByLabel('Motif de suppression').fill('Doublon');await page.getByLabel('Je confirme la suppression ou le retrait de cet élément.').check();
  await page.getByRole('button',{name:'Supprimer le défi',exact:true}).click();await expect(page).toHaveURL(/admin\/defis$/);
  expect(Number(queryIsolatedSql(project,`SELECT COUNT(*) FROM boost_event WHERE id=${id}`))).toBe(0);
  expect(Number(queryIsolatedSql(project,`SELECT COUNT(*) FROM game_event WHERE JSON_EXTRACT(parameters,'$.challenge_id')=${id}`))).toBe(0);
  runIsolatedSql(project,`INSERT INTO game_event (universe_id,name,description,type,status,starts_at,ends_at,parameters,visible_to_players) VALUES (${own.universeId},'Annonce à retirer','Test','announcement','active',UTC_TIMESTAMP()-INTERVAL 1 HOUR,UTC_TIMESTAMP()+INTERVAL 1 DAY,'{}',1)`);
  const eventId=Number(queryIsolatedSql(project,"SELECT id FROM game_event WHERE name='Annonce à retirer'"));
  await page.goto('/admin/events');const article=page.locator('article').filter({has:page.locator(`form[action='/admin/events/${eventId}/retirer']`)});
  await article.getByText('Supprimer cet événement',{exact:true}).focus();await page.keyboard.press('Enter');await article.getByLabel('Motif de suppression').fill('Nettoyage');await article.getByLabel('Je confirme la suppression ou le retrait de cet élément.').check();
  await page.setViewportSize({width:390,height:900});expect((await new AxeBuilder({page}).withTags(['wcag2a','wcag2aa','wcag21aa']).analyze()).violations).toEqual([]);
  await article.getByRole('button',{name:'Supprimer l’événement',exact:true}).click();await expect(page.locator('article')).toHaveCount(0);
  await page.getByRole('link',{name:'Historique des retraits',exact:true}).click();await expect(page.locator('main')).toContainText('Annonce à retirer');
  await page.screenshot({path:testInfo.outputPath('event-removal-history-390.png'),fullPage:true});
  const peer=await browser.newPage();await enter(peer);
  expect(await post(peer,`/admin/events/${eventId}/retirer`,{_token:'invalid',confirmed:'1',reason:'Interdit'})).toBe(403);
  await peer.close();
});


test('Rotations : créer, activer, suivre depuis son univers et annuler sans recréation',async({page,browser},testInfo)=>{
  test.setTimeout(240000);const own=await enter(page,true),peer=await browser.newPage(),other=await enter(peer),project=process.env.BROWSER_ROUTER;
  const tick=()=>execFileSync('docker',['compose','-p',project,'--env-file','.env.local','exec','-T','app','php','bin/console','app:boost-events:tick'],{stdio:'pipe'});
  await page.goto(`/admin/rotations?universe=${own.universeId}`);
  for (const key of ['exploration','combat','transport']) {
    await page.goto(`/admin/rotations/${own.universeId}/${key}/modifier`);
    const form=page.locator('form').filter({has:page.locator(`input[name="key"][value="${key}"]`)});
    await page.locator('.admin-rotation-toggle > summary').focus();await page.keyboard.press('Enter');
    await form.getByLabel('Motif du changement').fill('Préparer une rotation dédiée');await form.getByRole('button',{name:'Désactiver ce modèle'}).click();
  }
  // Préparer un historique terminé pour réserver la semaine courante au modèle créé dans ce scénario.
  // Le moteur a pu créer une rotation avant la désactivation des modèles.
  runIsolatedSql(project,`UPDATE boost_event SET event_key=CONCAT('weekly-',DATE_FORMAT(DATE_SUB(scheduled_at,INTERVAL 7 DAY),'%Y%m%d'),'-u',universe_id,'-',template_key),scheduled_at=DATE_SUB(scheduled_at,INTERVAL 7 DAY),status='closed',ends_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND,closed_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND WHERE universe_id=${own.universeId} AND event_key LIKE 'weekly-%'`);
  const historyCount=Number(queryIsolatedSql(project,`SELECT COUNT(*) FROM boost_event WHERE universe_id=${own.universeId}`));
  const name='Rotation navigateur '+crypto.randomUUID().slice(0,6);
  await page.goto(`/admin/rotations/nouveau?universe=${own.universeId}`);
  await page.getByLabel('Nom de la rotation').fill(name);await page.getByLabel('Consignes pour les joueurs').fill('Découvrir des systèmes pour entrer au classement.');
  await page.getByLabel('Objectif suivi').selectOption('exploration');await page.getByLabel('Format de la rotation').selectOption('competitive');await page.getByLabel('Attribution du boost').selectOption('top3');
  await page.getByLabel('Modèle actif pour les prochaines semaines').uncheck();await page.getByLabel('Motif de l’enregistrement').fill('Nouvelle animation');
  await page.getByRole('button',{name:'Créer la rotation hebdomadaire'}).click();await expect(page.getByRole('alert')).toContainText('objectif global');await expect(page.getByLabel('Nom de la rotation')).toHaveValue(name);
  await page.getByLabel('Objectif global (obligatoire pour le Top 3)').fill('10');await page.getByRole('button',{name:'Créer la rotation hebdomadaire'}).click();
  const article=page.locator('article').filter({has:page.getByRole('heading',{name,exact:true})});await expect(article).toContainText('Désactivé');tick();
  expect(Number(queryIsolatedSql(project,`SELECT COUNT(*) FROM boost_event WHERE universe_id=${own.universeId} AND status IN ('scheduled','active')`))).toBe(0);
  await article.getByRole('link',{name:`Modifier ${name}`,exact:true}).click();
  await page.locator('.admin-rotation-toggle > summary').focus();await page.keyboard.press('Enter');
  await page.getByLabel('Motif du changement', {exact:true}).fill('Lancement');await page.getByRole('button',{name:'Activer ce modèle',exact:true}).click();tick();
  const id=Number(queryIsolatedSql(project,`SELECT id FROM boost_event WHERE universe_id=${own.universeId} AND status='active'`));
  runIsolatedSql(project,`INSERT INTO boost_event_contribution (event_id,player_universe_id,source_key,value) VALUES (${id},${own.memberId},'own-test',2),(${id},${other.memberId},'peer-test',3);UPDATE boost_event SET total_contribution=5 WHERE id=${id}`);
  await page.goto(`/evenements/defis/${id}`);await expect(page.locator('main')).toContainText('Votre classement : #2');
  for (const theme of ['dark','light']) {
    runIsolatedSql(project,`UPDATE player SET preferences=JSON_SET(CASE WHEN JSON_TYPE(preferences)='OBJECT' THEN preferences ELSE JSON_OBJECT() END,'$.theme','${theme}') WHERE id=${own.playerId}`);await page.reload();await expect(page.locator('body')).toHaveAttribute('data-theme',theme);
    for (const width of [1440,390]) {
      await page.setViewportSize({width,height:900});const drawer=page.locator('.event-drawer'),summary=drawer.locator('summary');
      const before=await page.locator('.resource-event-stack').boundingBox(),mainBefore=await page.locator('main').boundingBox();
      await summary.focus();await page.keyboard.press('Enter');await expect(drawer).toHaveAttribute('open','');
      const after=await page.locator('.resource-event-stack').boundingBox(),mainAfter=await page.locator('main').boundingBox();
      expect(Math.abs(after.height-before.height)).toBeLessThan(1);expect(Math.abs(mainAfter.y-mainBefore.y)).toBeLessThan(1);
      await expect(drawer).toContainText(name);await expect(drawer).toContainText('Découvrir de nouveaux systèmes');await expect(drawer).toContainText('#2');
      await expect(drawer.locator('dt').filter({ hasText: 'Votre contribution' }).locator('+ dd')).toHaveText('2');
      await expect(drawer.locator('dt').filter({ hasText: 'Objectif global' }).locator('+ dd')).toHaveText('5 / 10');
      const universeName=queryIsolatedSql(project,`SELECT name FROM universe WHERE id=${own.universeId}`);await expect(drawer).not.toContainText(universeName);
      expect((await new AxeBuilder({page}).withTags(['wcag2a','wcag2aa','wcag21aa']).analyze()).violations).toEqual([]);
      expect(await page.evaluate(()=>document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
      await page.screenshot({path:testInfo.outputPath(`weekly-panel-${theme}-${width}.png`),fullPage:true});await page.keyboard.press('Escape');await expect(summary).toBeFocused();await expect(drawer).not.toHaveAttribute('open','');
    }
  }
  await page.goto('/evenements/defis');await expect(page.locator('main').getByRole('link',{name,exact:true})).toBeVisible();
  expect(await post(page,`/admin/rotations/occurrences/${id}/annuler`,{_token:'invalid',confirmed:'1',reason:'Interdit'})).toBe(403);
  await page.goto(`/admin/defis/${id}`);const cancel=page.locator('form[action$="/annuler"]');const data=await cancel.evaluate(f=>Object.fromEntries(new FormData(f)));
  await post(page,`/admin/rotations/occurrences/${id}/annuler`,{...data,reason:'Sans confirmation'});expect(queryIsolatedSql(project,`SELECT status FROM boost_event WHERE id=${id}`)).toBe('active');
  await page.locator('.admin-challenge-cancel > summary').focus();await page.keyboard.press('Enter');
  await page.getByLabel('Motif d’annulation de la rotation').fill('Fin de l’animation');await page.getByLabel('Je confirme l’annulation de cette occurrence hebdomadaire.').check();await page.getByRole('button',{name:'Annuler cette rotation'}).click();
  await expect(page.locator('main')).toContainText('Annulé');tick();tick();expect(queryIsolatedSql(project,`SELECT status FROM boost_event WHERE id=${id}`)).toBe('cancelled');
  expect(Number(queryIsolatedSql(project,`SELECT COUNT(*) FROM boost_event WHERE universe_id=${own.universeId}`))).toBe(historyCount+1);expect(Number(queryIsolatedSql(project,`SELECT COUNT(*) FROM boost_event_contribution WHERE event_id=${id}`))).toBe(2);
  await peer.goto(`/evenements/defis/${id}`);await expect(peer.locator('main')).toContainText('annulé');await expect(peer.locator('.event-drawer')).toHaveCount(0);
  expect((await peer.goto('/admin/rotations')).status()).toBe(403);expect(await post(peer,`/admin/rotations/${own.universeId}/activation`,{_token:'invalid',key:'exploration',enabled:'1',reason:'Interdit'})).toBe(403);
  await peer.close();
});

test('Catalogues : filtres actuels par rôle, classe et effet, sans résumé des planètes',async({page},testInfo)=>{
  test.setTimeout(180000);const own=await enter(page);const project=process.env.BROWSER_ROUTER;
  runIsolatedSql(project,`UPDATE player SET preferences=JSON_SET(CASE WHEN JSON_TYPE(preferences)='OBJECT' THEN preferences ELSE JSON_OBJECT() END,'$.showLockedItems',true) WHERE id=${own.playerId}`);
  const path=`/planetes/${own.planetId}`;
  const cases=[['buildings','Énergie',['power_plant']],['buildings','Production',['mine_metal','mine_nano','mine_hydrogen','mine_antimatter']],
    ['technologies','Économie',['naval_engineering','nanomaterial_synthesis']],['technologies','Industrie',['engineering_foundations']],
    ['technologies','Propulsion',['vector_propulsion']],['technologies','Logistique',['cryogenic_reserves','modular_cargo_bays']],['technologies','Colonisation',['colonial_expansion']],
    ['technologies','Défense',['automated_defense_repair']],['ships','Transport',['transport']],['ships','Colonisation',['colony_ship']],['ships','Espionnage',['probe']],
    ['ships','Légers',['fighter','interceptor','stealth_fighter']],['ships','Capitaux',['capital']],['defenses','Anti-légers',['ground_turret_anti_light']],['defenses','Anti-capitaux',['ground_turret_anti_capital']]];
  for (const [group,label,expected] of cases) {
    await page.goto(`${path}?section=${group}`);
    await expect(page.locator(`#panel-${group}`)).toHaveClass(/building-catalog-ready/);
    await page.locator('.catalog-filters').getByRole('button',{name:label,exact:true}).click();
    await expect.poll(async()=>await page.locator('.building-card:visible').evaluateAll(cards=>cards.map(card=>card.dataset.slug).sort())).toEqual([...expected].sort());
    await expect(page.locator('.catalog-filters').getByRole('button',{name:label,exact:true})).toHaveAttribute('aria-pressed','true');
  }
  for (const group of ['buildings','technologies','ships','defenses']) {
    await page.goto(`${path}?section=${group}`);await page.setViewportSize({width:390,height:900});
    const expectedCategories = {
      buildings: ['energy','economy','storage','infrastructure','defense'],
      technologies: ['economy','industry','logistics','propulsion','combat','defense','expansion','espionage'],
      ships: ['light','bomber','escort','heavy','capital','transport','colony','espionage','utility'],
    }[group];
    if (expectedCategories) {
      await expect(page.locator('.catalog-filters button')).toHaveCount(expectedCategories.length + 1);
      expect(await page.locator('.catalog-filters button').evaluateAll(buttons => buttons.map(button => button.dataset.category))).toEqual(['all', ...expectedCategories]);
      const badges = await page.locator('.building-card').evaluateAll(cards => cards.map(card => ({
        category: card.dataset.category, icons: [...card.querySelectorAll('.catalogue-family-mark use')].map(icon => icon.getAttribute('href')),
      })));
      expect(badges.map(badge => badge.category).filter((value, index, categories) => value !== categories[index - 1])).toEqual(expectedCategories);
      const icons = new Set();
      for (const category of expectedCategories) {
        const typeIcons = new Set(badges.filter(badge => badge.category === category).flatMap(badge => badge.icons));
        expect(typeIcons.size).toBe(1);
        icons.add([...typeIcons][0]);
      }
      expect(icons.size).toBe(expectedCategories.length);
      const sprite = await page.evaluate(async () => (await fetch('/art/icons.svg')).text());
      for (const icon of icons) expect(sprite).toContain('id="' + icon.split('#')[1] + '"');
    }
    expect(await page.evaluate(()=>document.documentElement.scrollWidth)).toBeLessThanOrEqual(390);
    expect((await new AxeBuilder({page}).withTags(['wcag2a','wcag2aa','wcag21aa']).analyze()).violations).toEqual([]);
    await page.screenshot({path:testInfo.outputPath(`filters-${group}-390.png`),fullPage:true});
  }
  await page.goto('/planetes');await expect(page.locator('.planet-index-summary')).toHaveCount(0);await expect(page.locator('.planet-index-card')).toHaveCount(1);
});

test('Éditeurs : du brouillon au profil et au marché, avec restauration et programmation', async ({ page, browser }) => {
  test.setTimeout(120000);
  const own = await enter(page, true);
  const peer = await browser.newPage();
  const other = await enter(peer);
  expect((await peer.goto('/admin/contenus')).status()).toBe(403);
  await page.goto('/admin/contenus');
  await page.getByLabel('Nom affiché').fill('Commandant polaire');
  await page.getByLabel('Couleur du badge').selectOption('cyan');
  await page.getByRole('button', {name:'Enregistrer et prévisualiser'}).click();
  await expect(page.locator('.ranking-label.editorial-cyan')).toHaveText('Commandant polaire');
  await page.getByRole('button',{name:'Publier cette version'}).click();
  await page.goto('/admin/contenus?type=banner');
  await page.getByLabel('Nom affiché').fill('Quai des pilotes');
  await page.getByLabel('Importer une illustration').setInputFiles('app/public/art/bourse-station.webp');
  await page.getByRole('button',{name:'Enregistrer et prévisualiser'}).click();
  const image = await page.locator('img.editorial-preview').getAttribute('src');
  expect((await peer.goto(image)).status()).toBe(404);
  await page.getByRole('button',{name:'Publier cette version'}).click();
  expect((await peer.goto(image)).status()).toBe(200);
  await page.goto('/admin/joueurs/'+other.playerId);
  await page.getByRole('link',{name:'Gérer les titres et bannières'}).click();
  await page.getByLabel(/Commandant polaire/).check();
  await page.getByLabel(/Quai des pilotes/).check();
  await page.getByRole('button',{name:'Attribuer la sélection'}).click();
  await peer.goto('/profil');
  await peer.getByLabel(/Titre : Commandant polaire/).check();
  await peer.getByLabel(/Bannière : Quai des pilotes/).check();
  await peer.getByRole('button',{name:'Enregistrer l’apparence'}).click();
  runIsolatedSql(process.env.BROWSER_ROUTER, `UPDATE leaderboard_snapshot SET updated_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 2 DAY) WHERE universe_id=${other.universeId}`);
  await peer.goto('/classement');
  await expect(peer.locator('tr[aria-current=true]')).toContainText('Commandant polaire');
  await page.goto('/admin/contenus?type=page');
  await page.getByRole('combobox',{name:'Univers',exact:true}).selectOption(String(other.universeId));
  await page.getByLabel('Destination').selectOption('exchange');
  await page.getByLabel('Nom affiché').fill('Quais marchands');
  await page.getByRole('button',{name:'Enregistrer et prévisualiser'}).click();
  const v1 = page.url();
  for (const [theme,width] of [['light',390],['dark',1920]]) {
    runIsolatedSql(process.env.BROWSER_ROUTER,`UPDATE player SET preferences=JSON_SET(CASE WHEN JSON_TYPE(preferences)='OBJECT' THEN preferences ELSE JSON_OBJECT() END,'$.theme','${theme}') WHERE id=${own.playerId}`);
    await page.setViewportSize({width,height:900});
    await page.reload();
    await expect(page.locator('body')).toHaveAttribute('data-theme',theme);
    await expect(page.locator('.market-hero-art')).toBeVisible();
    expect(await page.evaluate(()=>document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
  }
  await page.getByRole('button',{name:'Publier cette version'}).click();
  await peer.goto('/bourse/joueurs');
  await expect(peer.locator('h1')).toHaveText('Quais marchands');
  await page.getByLabel('Nom affiché').fill('Marché futur');
  await page.getByRole('button',{name:'Restaurer cette version en brouillon'}).click();
  await page.getByLabel('Publication différée').fill(future(60));
  await page.getByRole('button',{name:'Publier cette version'}).click();
  await peer.reload();
  await expect(peer.locator('h1')).toHaveText('Quais marchands');
  await page.goto(v1);
  await page.getByRole('button',{name:'Restaurer cette version en brouillon'}).click();
  await expect(page.getByRole('button',{name:'Publier cette version'})).toBeVisible();
  await page.goto('/admin/contenus?type=guide');
  await page.getByRole('combobox',{name:'Univers',exact:true}).selectOption(String(other.universeId));
  await page.getByLabel('Destination').selectOption('metal_mine');
  await page.getByLabel('Nom affiché').fill('Première extraction');
  await page.getByLabel('Texte affiché').fill('Lancez votre première mine.');
  await page.getByRole('button',{name:'Enregistrer et prévisualiser'}).click();
  await page.getByRole('button',{name:'Publier cette version'}).click();
  await peer.goto('/premiers-pas');
  await expect(peer.locator('main')).toContainText('Première extraction');
  await page.goto('/admin/joueurs/'+other.playerId+'/empires/'+other.memberId+'/statut');
  await page.getByLabel('Motif').fill('Contrôle sur un empire synthétique');
  await page.getByRole('button',{name:'Marquer inactif'}).click();
  await expect.poll(()=>queryIsolatedSql(process.env.BROWSER_ROUTER,'SELECT manual_inactive_at IS NOT NULL FROM player_universe WHERE id='+other.memberId)).toBe('1');
  await peer.goto('/planetes');
  await expect.poll(()=>queryIsolatedSql(process.env.BROWSER_ROUTER,'SELECT manual_inactive_at IS NULL FROM player_universe WHERE id='+other.memberId)).toBe('1');
  expect((await page.goto('/admin/joueurs/'+own.playerId+'/empires/'+other.memberId+'/statut')).status()).toBe(404);
  await peer.close();
});

test('Éditeurs : une formation pirate de recette et des paramètres commerciaux par univers', async ({page}) => {
  const own = await enter(page,true);
  await page.goto('/admin/univers/'+own.universeId+'/campagne');
  await page.getByLabel('Titre',{exact:true}).fill('Quartier des docks');
  await page.getByLabel('Fixer le contenu du convoi').check();
  await page.getByLabel('Métal',{exact:true}).fill('1000');
  await page.getByRole('button',{name:'Tester la formation et enregistrer le brouillon'}).click();
  await expect(page.locator('h2').first()).toContainText('Quartier des docks');
  await expect(page.locator('main')).toContainText('1000 métal');
  await page.getByRole('button',{name:/Publier dans/}).click();
  await expect(page.locator('main')).toContainText('Mission publiée.');
  await page.goto('/admin/univers/'+own.universeId+'/bourse');
  await page.getByLabel('Taxe à la mise en vente').fill('4');
  await page.getByLabel('Durée des annonces').fill('3');
  await page.getByRole('button',{name:'Simuler les réglages'}).click();
  await expect(page.locator('main')).toContainText('le vendeur paie 4 crédits');
  await page.getByRole('button',{name:'Enregistrer la configuration'}).click();
  await expect(page.getByLabel('Durée des annonces')).toHaveValue('3');
});

test('Éditeurs : le défi accorde le lot de Noël à la clôture une seule fois', async ({page}) => {
  const own = await enter(page,true);
  const project = process.env.BROWSER_ROUTER;
  await define(page,'challenge',own,'Défi des étoiles');
  await page.getByLabel('Objectif collectif à atteindre').fill('2');
  await page.getByLabel('Un objet par participant éligible').selectOption('cosmetics');
  await page.getByLabel('Gardien des étoiles',{exact:true}).check();
  await page.getByLabel('Nuit polaire',{exact:true}).check();
  await page.getByRole('button',{name:'Voir l’aperçu'}).click();
  await expect(page.locator('main')).toContainText('Gardien des étoiles, Nuit polaire');
  await page.getByRole('button',{name:'Confirmer et planifier'}).click();
  const id = Number(page.url().split('/').pop());
  runIsolatedSql(project,`UPDATE boost_event SET scheduled_at=UTC_TIMESTAMP()-INTERVAL 1 MINUTE WHERE id=${id}`);
  await expect.poll(()=>queryIsolatedSql(project,`SELECT status FROM boost_event WHERE id=${id}`)).toBe('active');
  runIsolatedSql(project,`INSERT INTO boost_event_contribution(event_id,player_universe_id,source_key,value) VALUES (${id},${own.memberId},'gift',2);
    UPDATE boost_event SET total_contribution=2,ends_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND WHERE id=${id}`);
  await expect.poll(()=>queryIsolatedSql(project,`SELECT COUNT(*) FROM challenge_cosmetic_award WHERE event_id=${id} AND membership_id=${own.memberId}`)).toBe('1');
  await page.goto('/evenements/defis/'+id);
  await expect(page.getByRole('link',{name:'Équiper sur mon profil'})).toBeVisible();
  await page.getByRole('link',{name:'Équiper sur mon profil'}).click();
  await expect(page.getByLabel(/Titre : Gardien des étoiles/)).toBeVisible();
  await expect(page.getByLabel(/Bannière : Nuit polaire/)).toBeVisible();
});

test('Voraclys apparaît sur Galaxie pendant son créneau et respecte la découverte', async ({page, browser}, info) => {
  const project = process.env.BROWSER_ROUTER;
  const admin = await enter(page, true, 'Omega');
  const galaxy = Number(queryIsolatedSql(project, `SELECT galaxy_id FROM solar_system s JOIN planet p ON p.solar_system_id=s.id WHERE p.id=${admin.planetId}`));
  const unknown = Number(queryIsolatedSql(project, `SELECT s.id FROM solar_system s WHERE s.galaxy_id=${galaxy} AND NOT EXISTS (SELECT 1 FROM player_discovery d WHERE d.solar_system_id=s.id AND d.player_universe_id=${admin.memberId}) ORDER BY s.id LIMIT 1`));
  const coordinate = queryIsolatedSql(project, `SELECT CONCAT(REPLACE(g.name,'Galaxie ',''),':',1+10*(s.coord_y DIV 3)+(s.coord_x DIV 3)) FROM solar_system s JOIN galaxy g ON g.id=s.galaxy_id WHERE s.id=${unknown}`);
  const name = 'Voraclys en observation';
  await define(page, 'voraclys', admin, name);
  await page.getByLabel('Coordonnées du système').fill(coordinate);
  await page.getByRole('button', {name:'Voir l’aperçu'}).click();
  await expect(page.getByRole('region', {name:'Portée et confirmation'})).toContainText(coordinate);
  await page.getByRole('button', {name:'Confirmer et planifier'}).click();
  await expect(page).toHaveURL(/\/admin\/events$/);
  const marker = page.getByRole('button', {name:'Voraclys · consulter le signal'});
  const mapUrl = '/carte-v2?galaxy=' + galaxy;
  await page.goto(mapUrl);
  await expect(marker).toHaveCount(0);

  // Avancer l’apparition dans la base éphémère, en conservant celle publiée par le formulaire.
  runIsolatedSql(project, `UPDATE game_event SET starts_at=UTC_TIMESTAMP()-INTERVAL 30 MINUTE WHERE name='${name}'`);
  runIsolatedSql(project, `UPDATE game_event SET parameters=JSON_SET(parameters,'$.voraclys.health',40,'$.voraclys.resting_since',UNIX_TIMESTAMP()-1800) WHERE name='${name}'`);
  await page.reload();
  const drawer = page.getByRole('region', {name:'Événements de l’univers'});
  await drawer.locator('summary').click();
  await drawer.getByRole('link',{name:'Localiser Voraclys dans Galaxie'}).click();
  await expect(page).toHaveURL(new RegExp('system='+unknown+'(?:&|$)'));
  for (const [theme,width,layout] of [['dark',1920,'Spirale réelle'],['light',390,'Grille de repérage']]) {
    runIsolatedSql(project, `UPDATE player SET preferences=JSON_SET(CASE WHEN JSON_TYPE(preferences)='OBJECT' THEN preferences ELSE JSON_OBJECT() END,'$.theme','${theme}') WHERE id=${admin.playerId}`);
    await page.setViewportSize({width,height:900});
    await page.goto(mapUrl);
    await page.getByRole('button', {name:layout,exact:true}).click();
    await expect(marker).toBeVisible();
    if (width === 390) await marker.click();
    else { await marker.focus(); await page.keyboard.press('Enter'); }
    const panel = page.getByRole('complementary', {name:'Informations sur le système sélectionné'});
    const heading = panel.getByRole('heading', {name:'Voraclys, le Dévoreur de mondes'});
    await expect(heading).toBeFocused();
    await expect(heading).toBeInViewport();
    await expect(panel.getByText('Vitalité 40,5 %', {exact:true})).toBeInViewport();
    await expect(panel).toContainText('1 % de sa vie maximale');
    await expect(panel).toContainText('aucune planète révélée');
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
    await page.screenshot({path:info.outputPath('voraclys-'+theme+'.png'),fullPage:true});
  }
  await page.goto('/carte?galaxy='+galaxy+'&system='+unknown);
  await expect(page.getByRole('heading', {name:'Voraclys, le Dévoreur de mondes'})).toBeVisible();
  const foreignContext = await browser.newContext();
  try {
    const foreign = await foreignContext.newPage();
    await enter(foreign, false, 'Turbo');
    await foreign.goto('/carte-v2');
    await expect(foreign.getByRole('button', {name:'Voraclys · consulter le signal'})).toHaveCount(0);
    expect(await foreign.content()).not.toContain('Localiser Voraclys');
  } finally {
    await foreignContext.close();
  }
  runIsolatedSql(project, `UPDATE game_event SET ends_at=UTC_TIMESTAMP() WHERE name='${name}'`);
  await page.goto(mapUrl);
  await expect(marker).toHaveCount(0);
});

test('Voraclys conserve les cinq choix, publie la chasse et remet le titre après le premier assaut', async ({page}) => {
  test.setTimeout(240000);
  const project = process.env.BROWSER_ROUTER;
  const admin = await enter(page, true, 'Omega');
  const coordinate = queryIsolatedSql(project, `SELECT CONCAT(REPLACE(g.name,'Galaxie ',''),':',1+10*(s.coord_y DIV 3)+(s.coord_x DIV 3)) FROM planet p JOIN solar_system s ON s.id=p.solar_system_id JOIN galaxy g ON g.id=s.galaxy_id WHERE p.id=${admin.planetId}`);
  const name = 'Chasse aux trois morsures';
  await define(page, 'voraclys', admin, name);
  await page.getByLabel('Coordonnées du système').fill(coordinate);
  await page.getByLabel('Ouvrir les assauts pour cette apparition').check();
  const choices = {first:'plunder', second:'mines', third:'core', colony:'scarred', repair:'free'};
  for (const [key,value] of Object.entries(choices)) {
    const select = page.locator(`select[name="rules[${key}]"]`);
    await expect(select.locator('option[value]:not([value=""])')).toHaveCount(5);
    await select.selectOption(value);
  }
  for (const field of await page.locator('input[type="number"][name^="rules"]:visible').all()) {
    await field.fill(await field.getAttribute('min'));
  }
  const preview = page.getByRole('button', {name:'Voir l’aperçu'});
  await preview.click();
  await expect(page.getByText(/Fracture du noyau arrête la production/)).toBeVisible();
  expect(Number(queryIsolatedSql(project,`SELECT COUNT(*) FROM game_event WHERE name='${name}'`))).toBe(0);
  await expect(page.getByLabel('Première morsure')).toHaveValue(choices.first);
  await page.getByLabel('Sort de la colonie').selectOption('ravaged');
  await page.locator('input[name="rules[rebuild_hours]"]').fill('2');
  await preview.click();
  await expect(page.getByRole('heading', {name:'Aperçu avant planification'})).toBeVisible();
  const terms = page.getByRole('region', {name:'Portée et confirmation'});
  for (const label of ['Fouet de queue','Morsure des crocs violets','Souffle du Léviathan','Pillage des soutes','Crocs dans les mines','Fracture du noyau','Monde ravagé','Reconstruction gratuite','Brise-croc de Voraclys','Garde du dernier rempart']) {
    await expect(terms).toContainText(label);
  }
  await terms.getByRole('button', {name:'Confirmer et planifier'}).click();
  await expect(page).toHaveURL(/\/admin\/events$/);
  const stored = JSON.parse(queryIsolatedSql(project,`SELECT parameters FROM game_event WHERE name='${name}'`)).voraclys;
  expect(stored.rules).toMatchObject({...choices, colony:'ravaged'});
  expect(stored.rules.fleet_attacks.fangs).toEqual({rounds:[2,5,8], hits:12});

  // Le serveur, le relais et le worker traitent l’événement publié. Seul le trajet est raccourci.
  runIsolatedSql(project, `UPDATE game_event SET starts_at = UTC_TIMESTAMP() - INTERVAL 30 MINUTE WHERE name='${name}'`);
  runIsolatedSql(project, `UPDATE planet_resource SET current_stock=5000, last_updated_at=UTC_TIMESTAMP()
    WHERE planet_id=${admin.planetId} AND resource_type='hydrogen'`);
  runIsolatedSql(project, `INSERT INTO fleet (player_universe_id, home_planet_id, status, mission,
    speed_ratio, cargo, reserved_fuel, orbit_fuel, orbit_duration_seconds, travel_seconds, dispatch_token)
    SELECT owner_id,id,'idle','idle',1,'{}',0,0,0,0,'' FROM planet WHERE id=${admin.planetId}
    AND NOT EXISTS (SELECT 1 FROM fleet WHERE home_planet_id=${admin.planetId} AND status='idle')`);
  runIsolatedSql(project, `INSERT INTO fleet_ship (fleet_id, slug, tier, quantity)
    SELECT id,'fighter','basic',100 FROM fleet WHERE home_planet_id=${admin.planetId} AND status='idle'
    ON DUPLICATE KEY UPDATE quantity=100`);
  await page.goto('/carte-v2?galaxy='+stored.galaxy+'&system='+stored.system);
  await page.getByRole('link', {name:'Préparer un assaut'}).click();
  await page.locator('input[name="ships[fighter][basic]"]').fill('100');
  await expect(page.getByRole('region', {name:/Avertissement/})).toContainText('1 % de chacune');
  const recap = page.getByRole('complementary', {name:'Récapitulatif de mission'});
  await expect(recap).toContainText('100 vaisseaux sélectionnés');
  const travel = recap.locator('[data-voraclys-travel-target="estimate"]');
  await expect(travel).toContainText('H pour l’aller-retour et le combat');
  const [duration, fuel] = (await travel.innerText()).split(/ à l’aller ·\s*/);
  await expect(travel).toContainText('s à l’aller');
  await recap.getByRole('button', {name:'Choisir la destination'}).press('Enter');
  await recap.getByRole('button', {name:'Calculer le devis'}).press('Enter');
  await expect(page.locator('.core-fleet-recap')).toContainText(duration);
  await expect(page.locator('.core-fleet-recap')).toContainText(fuel.split(' H ')[0] + ' H');
  await expect(page.getByRole('region', {name:'Dégâts potentiels sur Voraclys'})).toContainText('100,00 % des PV restants');
  const forecast = page.getByRole('region', {name:'Dégâts potentiels sur Voraclys'});
  await expect(forecast.locator('.rr-outcome-positive')).toHaveText('100 %');
  await expect(forecast.locator('details[id^="hunt-simulation-"]')).toHaveCount(10);
  const firstTrial = forecast.locator('#hunt-simulation-1');
  await firstTrial.locator('summary').first().press('Enter');
  await expect(firstTrial).toContainText('100 survivants');
  await expect(firstTrial).toContainText('0 perdu');
  const journal = firstTrial.locator('details[data-simulation-rounds]');
  await expect(journal).not.toHaveAttribute('open', '');
  await journal.locator('summary').first().press('Enter');
  await expect(journal).toHaveAttribute('open', '');
  await expect(journal.locator('details').first()).not.toHaveAttribute('open', '');
  await expect(page.getByRole('heading', {name:'Confirmer le départ'})).toBeVisible();
  await page.getByRole('button', {name:'Confirmer et envoyer la flotte'}).click();
  await expect(page).toHaveURL(/flottes/);
  accelerateTravelingMission(project, admin.email, 'voraclys_assault');
  await expect.poll(() => Number(queryIsolatedSql(project, `SELECT COUNT(*) FROM profile_cosmetic
    WHERE player_id=${admin.playerId} AND code='voraclys_fangbreaker'`)), {timeout:140000, intervals:[1500,3000,5000]}).toBe(1);
  await page.goto('/profil');
  await expect(page.locator('main')).toContainText('Brise-croc de Voraclys');
  await page.goto('/rapports?type=combat');
  await page.getByRole('link', {name:/Assaut contre Voraclys.*Rapport de chasse/}).click();
  await expect(page.getByRole('heading', {name:'Assaut contre Voraclys'})).toBeVisible();
  await expect(page.locator('main')).toContainText('Voraclys vaincu');
  await expect(page.getByRole('heading', {name:'Vos tirs et vos pertes'})).toBeVisible();
});

test('Voraclys en poursuite garde sa trajectoire et réserve la colonie aux secours autorisés', async ({page, browser}) => {
  const project = process.env.BROWSER_ROUTER;
  const owner = await enter(page, false, 'Omega');
  const sql = query => queryIsolatedSql(project, query);
  const target = Number(sql(`SELECT solar_system_id FROM planet WHERE id=${owner.planetId}`));
  const galaxy = Number(sql(`SELECT galaxy_id FROM solar_system WHERE id=${target}`));
  const source = Number(sql(`SELECT s.id FROM solar_system s JOIN solar_system t ON t.id=${target}
    WHERE s.galaxy_id=t.galaxy_id AND s.id<>t.id ORDER BY POW(s.coord_x-t.coord_x,2)+POW(s.coord_y-t.coord_y,2),s.id LIMIT 1`));
  const acquired = sql(`SELECT CONCAT(id,'-',COALESCE(UNIX_TIMESTAMP(acquired_at),'legacy')) FROM planet WHERE id=${owner.planetId}`);
  const now = Math.floor(Date.now()/1000);
  const state = {phase:'pursuit', system:source, galaxy, health:81, target:owner.planetId, target_system:target,
    target_galaxy:galaxy, initiator:owner.memberId, target_acquisition:acquired, started_at:now-1800, due:now+34200, impact_at:now+34200,
    rules:{interception:true,max_health:100000,breath_percent:11,pursuit_hours:10,bite_hours:2,rebuild_hours:8,first:'tribute',
      tribute_metal:570,tribute_hours:3,second:'breach',defense_percent:30,third:'core',colony:'ravaged',repair:'free'}};
  runIsolatedSql(project,`INSERT INTO game_event(universe_id,name,description,type,status,starts_at,ends_at,visible_to_players,parameters)
    VALUES(${owner.universeId},'Chasse en poursuite','Défense de la colonie','special','active',UTC_TIMESTAMP()-INTERVAL 3 HOUR,
      UTC_TIMESTAMP()-INTERVAL 1 HOUR,1,'${JSON.stringify({guided_key:'qa-map-pursuit',voraclys:state})}')`);
  const id = Number(sql("SELECT id FROM game_event WHERE name='Chasse en poursuite'"));
  const home = sql(`SELECT name FROM planet WHERE id=${owner.planetId}`);
  runIsolatedSql(project,`INSERT INTO fleet(player_universe_id,home_planet_id,status,mission,speed_ratio,cargo,reserved_fuel,orbit_fuel,orbit_duration_seconds,travel_seconds,dispatch_token)
    SELECT owner_id,id,'idle','idle',1,'{}',0,0,0,0,'' FROM planet WHERE id=${owner.planetId}
    AND NOT EXISTS(SELECT 1 FROM fleet WHERE home_planet_id=${owner.planetId} AND status='idle');
    INSERT INTO fleet_ship(fleet_id,slug,tier,quantity) SELECT id,'fighter','basic',350 FROM fleet WHERE home_planet_id=${owner.planetId} AND status='idle'
    ON DUPLICATE KEY UPDATE quantity=350`);
  const route = '/evenements/voraclys/'+id+'/flotte';
  for (const [width,theme] of [[1440,'dark'],[390,'light']]) {
    runIsolatedSql(project,`UPDATE player SET preferences=JSON_SET(CASE WHEN JSON_TYPE(preferences)='OBJECT' THEN preferences ELSE JSON_OBJECT() END,'$.theme','${theme}') WHERE id=${owner.playerId}`);
    await page.setViewportSize({width,height:900});
    await page.goto('/planetes/'+owner.planetId);
    const urgent = page.getByRole('region',{name:'Alertes urgentes'}).locator('[data-watch-key="voraclys-'+id+'"]');
    await expect(urgent).toContainText('Poursuite de Voraclys');
    await expect(urgent).toContainText(home);
    await expect(urgent.getByRole('link',{name:'Suivre la défense'})).toHaveAttribute('href',new RegExp(route));
    await expect(urgent.locator('time')).toHaveAttribute('datetime', new Date(state.due * 1000).toISOString().replace('.000Z','+00:00'));
    await page.goto('/flottes');
    const incoming = page.locator('[data-mission="voraclys_pursuit"]');
    await expect(incoming).toContainText(home);
    await expect(incoming.locator('time')).toHaveAttribute('datetime', new Date(state.due * 1000).toISOString().replace('.000Z','+00:00'));
    await page.goto('/carte-v2?galaxy='+galaxy+'&system='+target);
    const panel = page.getByRole('complementary', {name:'Informations sur le système sélectionné'});
    await expect(panel).toContainText('En poursuite');
    await expect(panel).toContainText('→');
    await expect(panel).toContainText('Prochaine échéance');
    const marker = page.locator('[data-galaxy-v2-target="voraclys"]');
    await expect(marker).toHaveAttribute('data-source', String(source));
    await expect(marker).toHaveAttribute('data-system-id', String(target));
    const action = panel.getByRole('link',{name:'Suivre la défense'});
    await action.focus();
    await page.keyboard.press('Enter');
    await expect(page).toHaveURL(new RegExp(route));
    await expect(page.getByRole('heading', {name:'Envoyer des secours'})).toBeVisible();
    await expect(page.locator('main')).toContainText(home);
    const quantity = page.locator('input[name="ships[fighter][basic]"]');
    await quantity.fill('291');
    await expect(quantity).toHaveValue('291');
    await page.getByRole('button', {name:/Max.*Chasseur.*Basique/}).click();
    expect(Number(await quantity.inputValue())).toBeGreaterThanOrEqual(291);
    expect(await quantity.evaluate(input => input.scrollWidth <= input.clientWidth + 1)).toBe(true);
    await quantity.fill('1');
    const recap = page.getByRole('complementary', {name:'Récapitulatif de mission'});
    await expect(recap).toContainText('1 vaisseau sélectionné');
    await recap.getByRole('button',{name:'Choisir la destination'}).press('Enter');
    await page.getByLabel('Vitesse', {exact:true}).selectOption('90');
    await expect(recap).toContainText('90 %');
    await recap.getByRole('button',{name:'Calculer le devis'}).press('Enter');
    await expect(page.getByRole('heading',{name:'Confirmer le départ'})).toBeVisible();
    await expect(page.locator('main')).toContainText('1 sur 1');
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
  }
  await page.goto(route+'?operation=intercept');
  const interception = page.getByRole('complementary', {name:'Récapitulatif de mission'});
  await page.locator('input[name="ships[fighter][basic]"]').fill('2');
  await interception.getByRole('button',{name:'Choisir la destination'}).press('Enter');
  await interception.getByRole('button',{name:'Calculer le devis'}).press('Enter');
  await expect(page.getByRole('heading',{name:'Confirmer le départ'})).toBeVisible();
  await expect(page.locator('main')).toContainText('Approche du système');
  await page.getByRole('button',{name:'Confirmer et envoyer la flotte'}).press('Enter');
  await expect(page).toHaveURL(/flottes/);
  expect(Number(sql(`SELECT COUNT(*) FROM fleet WHERE player_universe_id=${owner.memberId} AND mission='voraclys_intercept' AND destination_id IS NULL`))).toBe(1);
  const native = await browser.newContext({javaScriptEnabled:false, viewport:{width:390,height:844}, storageState:await page.context().storageState()});
  try {
    const form = await native.newPage();
    await form.goto(route);
    await form.locator('input[name="ships[fighter][basic]"]').fill('2');
    await form.getByRole('button',{name:'Calculer le devis'}).press('Enter');
    await expect(form.getByRole('region',{name:'Dégâts potentiels sur Voraclys'})).toContainText('% des PV restants');
    await form.getByRole('button',{name:'Modifier la flotte'}).press('Enter');
    await expect(form.locator('input[name="ships[fighter][basic]"]')).toHaveValue('2');
  } finally { await native.close(); }
  const outsider = await browser.newContext();
  try {
    const peer = await outsider.newPage();
    await enter(peer, false, 'Omega');
    await peer.goto('/flottes');
    await expect(peer.locator('[data-mission="voraclys_pursuit"]')).toHaveCount(0);
    await peer.goto(route);
    await expect(peer.getByRole('heading',{name:'Envoyer des secours'})).toHaveCount(0);
    await expect(peer.locator('main')).not.toContainText('Colonie menacée');
    await peer.getByRole('link',{name:'Intercepter Voraclys'}).press('Enter');
    await expect(peer.getByRole('heading', {name:'Préparer une interception'})).toBeVisible();
    await expect(peer.locator('main')).toContainText('ne riposte qu’aux tours 3, 6 et 9');
    await expect(peer.locator('main')).not.toContainText('Colonie menacée');
    expect((await peer.goto(route+'?colony='+owner.planetId)).status()).toBe(404);
    const peerAlerts = await peer.evaluate(async () => (await fetch('/flottes/surveillance?alerts=1')).json());
    expect(peerAlerts.alertHtml).not.toContain('voraclys-'+id);
    const orbit = sql(`SELECT position FROM planet WHERE id=${owner.planetId}`);
    runIsolatedSql(project,`UPDATE game_event SET parameters=JSON_SET(parameters,'$.voraclys.phase','cocoon','$.voraclys.rules.third','cocoon','$.voraclys.rules.cocoon_health',150) WHERE id=${id}`);
    await peer.goto('/carte-v2?galaxy='+galaxy);
    const marker = peer.getByRole('button',{name:'Cocon de Voraclys · consulter le signal'});
    await expect(marker).toBeVisible();
    await marker.press('Enter');
    const sighting = peer.getByRole('complementary',{name:'Informations sur le système sélectionné'});
    // La carte peut déjà connaître le nom de la planète ; le signal du cocon ne doit pas le révéler.
    const cocoonSignal = sighting.locator('.gv2-voraclys-sighting');
    await expect(cocoonSignal).toContainText('planète en position '+orbit);
    await expect(cocoonSignal).not.toContainText(home);
    await sighting.getByRole('button',{name:'Entrer dans le système'}).press('Enter');
    await expect(marker).toBeVisible();
    await expect(marker).toHaveAttribute('data-cocoon-orbit',orbit);
    const afterImpact = await page.evaluate(async () => (await fetch('/flottes/surveillance?alerts=1')).json());
    expect(afterImpact.alertHtml).not.toContain('voraclys-'+id);
    runIsolatedSql(project,`UPDATE game_event SET parameters=JSON_SET(parameters,'$.voraclys.phase','devoured') WHERE id=${id}`);
    await expect(marker).toHaveCount(0,{timeout:15000});
  } finally { await outsider.close(); }
});

test('À surveiller suit l’arrivée, le stationnement et le départ du Léviathan', async ({page}) => {
  const owner = await enter(page, false, 'Omega');
  const project = process.env.BROWSER_ROUTER;
  const sql = query => queryIsolatedSql(project,query);
  const target = Number(sql(`SELECT solar_system_id FROM planet WHERE id=${owner.planetId}`));
  const galaxy = Number(sql(`SELECT galaxy_id FROM solar_system WHERE id=${target}`));
  const ids = sql(`SELECT GROUP_CONCAT(id ORDER BY coord_y,coord_x,id) FROM solar_system WHERE galaxy_id=${galaxy}`).split(',').map(Number);
  const source = ids[(ids.indexOf(target)+ids.length-1)%ids.length];
  const state = {phase:'resting',system:source,galaxy,health:100};
  runIsolatedSql(project,`INSERT INTO game_event(universe_id,name,description,type,status,starts_at,ends_at,visible_to_players,parameters)
    VALUES(${owner.universeId},'Transit de veille','Vol de recette','special','active',UTC_TIMESTAMP()-INTERVAL 65 MINUTE,
      UTC_TIMESTAMP()+INTERVAL 1 DAY,1,'${JSON.stringify({guided_key:'qa-local-transit',voraclys:state})}')`);
  await page.goto('/planetes/'+owner.planetId);
  const watch = page.getByRole('complementary',{name:'À surveiller'});
  await expect(watch).toContainText('Voraclys arrive dans votre système');
  await expect(watch.locator('[data-voraclys-visit] a')).toHaveAttribute('href',new RegExp('system='+target));
  runIsolatedSql(project,"UPDATE game_event SET starts_at=UTC_TIMESTAMP()-INTERVAL 71 MINUTE WHERE name='Transit de veille'");
  await expect(watch).toContainText('Voraclys stationne dans votre système',{timeout:15000});
  runIsolatedSql(project,"UPDATE game_event SET starts_at=UTC_TIMESTAMP()-INTERVAL 131 MINUTE WHERE name='Transit de veille'");
  await expect(watch.locator('[data-voraclys-visit]')).toHaveCount(0,{timeout:15000});
});

test('Colonie Voraclys : prioriser les mines au clavier depuis le monde ravagé', async ({page}) => {
  const owner = await enter(page);
  const project = process.env.BROWSER_ROUTER;
  const sql = query => queryIsolatedSql(project, query);
  const acquisition = sql("SELECT CONCAT(id,'-',COALESCE(UNIX_TIMESTAMP(acquired_at),'legacy')) FROM planet WHERE id="+owner.planetId);
  const rules = {first:'plunder', second:'shipyard', third:'core', colony:'ravaged', repair:'gradual', rebuild_hours:8};
  const name = 'Voraclys de reconstruction';
  runIsolatedSql(project, "INSERT INTO game_event(universe_id,name,description,type,status,starts_at,ends_at,visible_to_players,parameters) VALUES("
    +owner.universeId+",'"+name+"','','special','active',UTC_TIMESTAMP()-INTERVAL 2 DAY,UTC_TIMESTAMP()-INTERVAL 1 DAY,1,'{}')");
  const event = Number(sql("SELECT id FROM game_event WHERE name='"+name+"'"));
  const state = {owner:owner.memberId, acquisition, name, stage:'repair', bite:3, rules, shipyard:true, output_percent:0};
  runIsolatedSql(project, "UPDATE planet SET voraclys_damage='"+JSON.stringify({[event]:state})+"' WHERE id="+owner.planetId);
  const path = '/planetes/'+owner.planetId+'/voraclys/'+event;
  for (const [width,theme] of [[1440,'dark'],[390,'light']]) {
    runIsolatedSql(project,"UPDATE player SET preferences=JSON_SET(CASE WHEN JSON_TYPE(preferences)='OBJECT' THEN preferences ELSE JSON_OBJECT() END,'$.theme','"+theme+"') WHERE id="+owner.playerId);
    await page.setViewportSize({width,height:900});
    await page.goto('/planetes/'+owner.planetId);
    const link = page.getByRole('link',{name:'Voraclys · Situation de la colonie'});
    await link.focus();
    await page.keyboard.press('Enter');
    await expect(page).toHaveURL(new RegExp(path+'$'));
    await expect(page.getByRole('heading',{name:'Reconstruction',exact:true})).toBeVisible();
    const priority = page.getByLabel('Production à rétablir en premier');
    await priority.selectOption('hydrogen');
    await priority.focus();
    await page.keyboard.press('Tab');
    const start = page.getByRole('button',{name:'Lancer la reconstruction gratuite (8 h)'});
    await expect(start).toBeFocused();
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
    const result = await new AxeBuilder({page}).include('article.panel').withTags(['wcag2a','wcag2aa','wcag21aa']).analyze();
    expect(result.violations).toEqual([]);
  }
  await page.keyboard.press('Enter');
  await expect(page.getByRole('heading',{name:'Échéances des travaux'})).toBeVisible();
  expect(await page.getByRole('article').getByRole('listitem').first().textContent()).toContain('Hydrogène');
});

test('Parasite violet : choisir les réserves et vérifier leurs débits avant publication', async ({page}) => {
  const admin = await enter(page, true, 'Omega');
  const coordinate = queryIsolatedSql(process.env.BROWSER_ROUTER, `SELECT CONCAT(REPLACE(g.name,'Galaxie ',''),':',1+10*(s.coord_y DIV 3)+(s.coord_x DIV 3)) FROM planet p JOIN solar_system s ON s.id=p.solar_system_id JOIN galaxy g ON g.id=s.galaxy_id WHERE p.id=${admin.planetId}`);
  await define(page, 'voraclys', admin, 'Parasite à cinq réserves');
  await page.getByLabel('Coordonnées du système').fill(coordinate);
  await page.getByLabel('Ouvrir les assauts pour cette apparition').check();
  const group = page.getByRole('group', {name:'Réserves du Parasite violet'});
  await expect(group).toBeHidden();
  const choices = {first:'parasite',second:'mines',third:'moult',colony:'scarred',repair:'free'};
  for (const [key,value] of Object.entries(choices)) await page.locator(`select[name="rules[${key}]"]`).selectOption(value);
  await page.locator('input[name="rules[bite_hours]"]').fill('1');
  await page.locator('input[name="rules[moult_health_per_unit]"]').fill('2');
  await expect(group.getByRole('spinbutton')).toHaveCount(5);
  const preview = page.getByRole('button', {name:'Voir l’aperçu'});
  await preview.click();
  await expect(page.getByText('Parasite violet — indiquez un débit positif pour au moins une réserve.')).toBeVisible();
  await group.getByLabel('Métal (unités/h)', {exact:true}).fill('100');
  await group.getByLabel('Antimatière (unités/h)', {exact:true}).fill('20');
  await preview.press('Enter');
  const summary = page.getByText('Prélèvements du Parasite violet', {exact:true}).locator('..');
  await expect(summary).toContainText('100 métal/h et 20 antimatière/h');
  await page.setViewportSize({width:390,height:844});
  await page.getByRole('link',{name:'Modifier les réglages'}).press('Enter');
  await expect(group.getByLabel('Antimatière (unités/h)', {exact:true})).toHaveValue('20');
  for (const [resource, amount] of [['Nano',2],['Hydrogène',3],['Électricité',4]]) {
    await group.getByLabel(resource+' (unités/h)', {exact:true}).fill(String(amount));
  }
  await preview.press('Enter');
  await expect(summary).toContainText('100 métal/h, 2 nano/h, 3 hydrogène/h, 20 antimatière/h et 4 électricité/h');
  await page.getByRole('button', {name:'Confirmer et planifier'}).press('Enter');
  await expect(page.locator('.flash.success')).toContainText('Événement planifié.');
});

test('Voraclys chiffre le tribut selon les choix de l’assistant avec et sans JavaScript', async ({page, browser}) => {
  const admin = await enter(page, true, 'Omega');
  const name = 'Tribut de Voraclys';
  const coordinate = queryIsolatedSql(process.env.BROWSER_ROUTER, `SELECT CONCAT(REPLACE(g.name,'Galaxie ',''),':',1+10*(s.coord_y DIV 3)+(s.coord_x DIV 3)) FROM planet p JOIN solar_system s ON s.id=p.solar_system_id JOIN galaxy g ON g.id=s.galaxy_id WHERE p.id=${admin.planetId}`);
  const native = await browser.newContext({javaScriptEnabled:false, viewport:{width:390,height:844}, storageState:await page.context().storageState()});
  try {
    for (const [view,withJs] of [[page,true],[await native.newPage(),false]]) {
      await define(view,'voraclys',admin,name);
      await view.getByLabel('Coordonnées du système').fill(coordinate);
      const tribute = view.locator('input[name="rules[tribute_metal]"]');
      if (withJs) await expect(tribute).toBeHidden();
      await view.getByLabel('Ouvrir les assauts pour cette apparition').check();
      for (const [field, expected] of Object.entries({max_health:1000000000, breath_percent:10, pursuit_hours:10})) {
        await expect(view.locator(`input[name="rules[${field}]"]`)).toHaveValue(String(expected));
      }
      const choices = {first:'tribute',second:'breach',third:'moult',colony:'ravaged',repair:'free'};
      for (const [key,value] of Object.entries(choices)) await view.locator(`select[name="rules[${key}]"]`).selectOption(value);
      const firstBite = view.getByLabel('Première morsure', {exact:true});
      const comparison = view.locator('.voraclys-choice').filter({has:firstBite}).locator('details');
      if (withJs) await expect(firstBite).toHaveAccessibleDescription(/une seule fois le tribut/);
      await comparison.locator('summary').press('Enter');
      await expect(comparison.locator('dd:visible')).toHaveCount(5);
      await expect(comparison).toContainText('de la seule réserve d’hydrogène');
      await comparison.locator('summary').press('Enter');
      await expect(tribute).toBeVisible();
      const unused = view.locator('input[name="rules[cocoon_health]"]');
      if (withJs) {
        await expect(unused).toBeHidden();
        await expect(unused).toBeDisabled();
      } else {
        await expect(unused).toBeVisible();
        await expect(unused.locator('..').locator('..')).toContainText('Cocon de Voraclys');
      }
      const fields = {max_health:100000,breath_percent:7,pursuit_hours:2,bite_hours:1,rebuild_hours:8,
        defense_percent:13,tribute_metal:570,tribute_hours:3,moult_health_per_unit:4};
      for (const [key,amount] of Object.entries(fields)) await view.locator(`input[name="rules[${key}]"]`).fill(String(amount));
      await view.getByRole('button',{name:'Voir l’aperçu'}).click();
      const terms = view.getByRole('region',{name:'Portée et confirmation'});
      await expect(terms).toContainText('Tribut en métal');
      await expect(terms).toContainText('570');
      await expect(terms).toContainText('Répit après le tribut (heures)');
      await expect(terms).not.toContainText('Points de vie du cocon');
      const edit = view.getByRole('link', {name:'Modifier les réglages'});
      await edit.focus();
      await view.keyboard.press('Enter');
      for (const [field, expected] of Object.entries(fields)) {
        await expect(view.locator(`input[name="rules[${field}]"]`)).toHaveValue(String(expected));
      }
    }
  } finally { await native.close(); }
});
