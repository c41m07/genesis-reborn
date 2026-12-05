import { test, expect } from './support/isolated-test.mjs';
import { execFileSync } from 'node:child_process';
import { writeFile } from 'node:fs/promises';
import { runIsolatedSql, queryIsolatedSql } from './support/game-fixtures.mjs';

const quote = value => "'" + String(value).replaceAll("'", "''") + "'";

async function enter(page, admin = false) {
  const id = crypto.randomUUID().slice(0, 8);
  const email = `details-${id}@example.test`;
  const password = 'Browser-test-2026!';
  await page.goto('/inscription');
  await page.getByLabel('Adresse email').fill(email);
  await page.getByLabel('Nom de commandant').fill(`Details-${id}`);
  await page.getByLabel('Mot de passe (12 caractères minimum)', { exact: true }).fill(password);
  await page.getByLabel('Confirmer le mot de passe').fill(password);
  await page.getByRole('button', { name: 'Créer mon compte' }).click();
  await expect(page).toHaveURL(/connexion/);
  if (admin) {
    execFileSync('docker', ['compose', '--project-name', process.env.BROWSER_ROUTER,
      '--env-file', '.env.local', 'exec', '-T', 'app', 'php', 'bin/console', 'app:admin:grant', email],
    { stdio: ['ignore', 'pipe', 'pipe'] });
  }
  await page.getByLabel('Adresse email').fill(email);
  await page.getByLabel('Mot de passe', { exact: true }).fill(password);
  await page.getByRole('button', { name: /Connexion/ }).click();
  await page.locator('article.universe-card').first().getByRole('button').click();
  await expect(page).toHaveURL(/planetes\/\d+$/);
  return email;
}

test('Renseignements : rangs actuels, ancien format, ressources et détection', async ({ page }, testInfo) => {
  const email = await enter(page);
  const project = process.env.BROWSER_ROUTER;
  const snapshot = {
    resources: { metal: { label: 'Métal', stock: 12000, rate: 1.5, capacity: 50000 } },
    buildings: { mine: { basic: { label: 'Mine basique', level: 4 }, intermediate: { label: 'Mine orbitale', level: 2 } } },
    research: { legacy: { label: 'Recherche historique', level: 3 }, current: { superior: { label: 'Recherche supérieure', level: 5 } } },
    fleets: { fighter: { label: 'Escadre', quantity: 4000 } }, defenses: {},
  };
  runIsolatedSql(project, `INSERT INTO espionage_report (sender_id,target_id,result,created_at,probes_sent,intel_categories,detection_chance,sender_espionage_level,target_espionage_level,target_counter_espionage_level,snapshot)
    SELECT pu.id, planet.id, 'success', UTC_TIMESTAMP(), 5, 5, 10, 5, 0, 0, ${quote(JSON.stringify(snapshot))}
    FROM player_universe pu JOIN player p ON p.id=pu.player_id JOIN planet ON planet.owner_id=pu.id
    WHERE p.email=${quote(email)} LIMIT 1`);
  const id = queryIsolatedSql(project, 'SELECT MAX(id) FROM espionage_report');
  await page.goto(`/rapports/espionnage/${id}`);
  const sections = page.locator('.rr-fold');
  await expect(sections).toHaveCount(5);
  await expect(sections.first()).toHaveAttribute('open','');
  for (const section of await sections.all()) {
    if (await section.getAttribute('open') !== null) await section.locator('summary').press('Enter');
    await section.locator('summary').press('Enter');
    await expect(section).toHaveAttribute('open','');
  }
  for (const [label, level] of [['Mine basique',4],['Mine orbitale',2],['Recherche historique',3],['Recherche supérieure',5]]) {
    await expect(page.getByRole('row').filter({hasText:label}).getByRole('cell').last()).toHaveText(String(level));
  }
  const metal = page.getByRole('row').filter({hasText:'Métal'});
  await expect(metal.getByRole('cell')).toHaveText(['12 000','+1,50','50 000']);
  await expect(page.getByRole('row').filter({hasText:'Escadre'}).getByRole('cell').last()).toHaveText('4 000');
  await expect(page.getByText('Aucun élément détecté dans cette catégorie.')).toBeVisible();
  for (const width of [1920, 1280, 768, 390]) {
    await page.setViewportSize({ width, height: 900 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
  }
  await page.screenshot({ path: testInfo.outputPath('intel-390.png'), fullPage: true, animations: 'disabled' });
  delete snapshot.research;
  delete snapshot.fleets;
  runIsolatedSql(project, `UPDATE espionage_report SET snapshot=${quote(JSON.stringify(snapshot))}, intel_categories=3 WHERE id=${Number(id)}`);
  await page.reload();
  const unknownIntel = page.locator('.rr-unknown');
  await expect(unknownIntel.getByText('Recherches · inconnu', { exact: true })).toBeVisible();
  await expect(unknownIntel.getByText('Flottes · inconnu', { exact: true })).toBeVisible();
  await expect(page.locator('.rr-fold')).toHaveCount(3);
  await expect(metal.getByRole('cell').first()).toHaveText('12 000');
  await page.setViewportSize({ width: 1920, height: 1080 });
  await page.evaluate(() => window.scrollTo({ top: 0, behavior: 'instant' }));
  await page.screenshot({ path: testInfo.outputPath('P03-intel-partiel-1920x1080.png'), scale:'css', animations:'disabled' });
  runIsolatedSql(project, `UPDATE espionage_report SET result='detected', intel_categories=0, snapshot='{}' WHERE id=${Number(id)}`);
  await page.reload();
  await expect(page.getByRole('heading',{name:'Sondes détectées'})).toBeVisible();
  await expect(page.locator('.rr-fold')).toHaveCount(0);
  await expect(page.getByRole('table')).toHaveCount(0);
});

test('Composition exacte : le simulateur reprend les rangs et laisse les recherches inconnues', async ({ page }) => {
  const email = await enter(page);
  const project = process.env.BROWSER_ROUTER;
  const snapshot = {
    detail: 'exact',
    resources: { metal: { label: 'Métal', stock: 12000 } },
    fleets: {
      'fighter:basic': { label: 'Escadre basique', tier: 'basic', quantity: 12 },
      'fighter:superior': { label: 'Escadre supérieure', tier: 'superior', quantity: 31 },
    },
    defenses: { 'ground_turret_anti_light:intermediate': { label: 'Tourelle', tier: 'intermediate', quantity: 7 } },
  };
  runIsolatedSql(project, `INSERT INTO espionage_report (sender_id,target_id,result,created_at,probes_sent,intel_categories,detection_chance,sender_espionage_level,target_espionage_level,target_counter_espionage_level,snapshot)
    SELECT pu.id, planet.id,'success',UTC_TIMESTAMP(),1,3,30,19,19,19,${quote(JSON.stringify(snapshot))}
    FROM player_universe pu JOIN player p ON p.id=pu.player_id JOIN planet ON planet.owner_id=pu.id
    WHERE p.email=${quote(email)} LIMIT 1`);
  const id = Number(queryIsolatedSql(project, 'SELECT MAX(id) FROM espionage_report'));
  for (const [theme, width] of [['dark', 1920], ['light', 390]]) {
    if (theme === 'light') {
      await page.goto('/profil/preferences');
      await page.getByLabel('Thème de l’interface').selectOption('light');
      await page.getByRole('button', { name: 'Enregistrer les paramètres' }).click();
    }
    await page.setViewportSize({width, height: 900});
    await page.goto('/rapports/espionnage/' + id);
    await expect(page.locator('body')).toHaveAttribute('data-theme', theme);
    await expect(page.getByText('Renseignement · Composition exacte', {exact: true})).toBeVisible();
    for (const label of ['Flottes', 'Défenses fixes']) {
      await page.locator('.rr-fold summary').filter({ hasText: label }).press('Enter');
    }
    for (const [unit, rank, count] of [['Escadre basique','T1','12'], ['Escadre supérieure','T3','31'], ['Tourelle','T2','7']]) {
      await expect(page.getByRole('row').filter({hasText:unit}).getByRole('cell')).toHaveText([rank, count]);
    }
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
    await page.getByRole('link', {name:'Ouvrir dans le simulateur'}).press('Enter');
    await expect(page.locator('#sim-defender-ships-fighter-superior')).toHaveValue('31');
    await expect(page.locator('#sim-defender-defenses-ground_turret_anti_light-intermediate')).toHaveValue('7');
    await expect(page.locator('#sim-defender-research-weapons_engineering-basic')).toHaveValue('');
    await expect(page.locator('#sim-defender-fortress-fortress-basic')).toHaveValue('');
  }
});

test('Combats : filtre économique, pertes lisibles et défilement clavier', async ({ page }, testInfo) => {
  const email = await enter(page);
  const project = process.env.BROWSER_ROUTER;
  const [planetId, membershipId] = queryIsolatedSql(project, `SELECT planet.id, pu.id FROM planet
    JOIN player_universe pu ON pu.id=planet.owner_id JOIN player p ON p.id=pu.player_id
    WHERE p.email=${quote(email)} LIMIT 1`).split('\t').map(Number);
  runIsolatedSql(project, `INSERT INTO combat_event (planet_id,status,started_at,resolve_at,seed,dispatch_token,current_round,combat_snapshot)
    VALUES (${planetId},'resolved',UTC_TIMESTAMP(),UTC_TIMESTAMP(),123,'${crypto.randomUUID()}',1,'{}')`);
  const eventId = Number(queryIsolatedSql(project, 'SELECT MAX(id) FROM combat_event'));
  const snapshot = { participants: [{ player_universe_id: membershipId, fleet_id: 1, role: 'defender',
    units: [{ slug: 'fighter', label: 'Escadre de défense', quantity: 12000 }] }], losses: { '1:fighter': 1234 } };
  runIsolatedSql(project, `INSERT INTO combat_log (combat_event_id,outcome,rounds,snapshot,resolved_at)
    VALUES (${eventId},'defender_wins','[]',${quote(JSON.stringify(snapshot))},UTC_TIMESTAMP())`);
  await page.goto('/rapports?type=economy');
  await expect(page.locator('a[href*="/rapports/combat/"]')).toHaveCount(0);
  await expect(page.getByRole('heading', { name: 'Aucun rapport économique' })).toBeVisible();
  await page.goto('/rapports?type=combat');
  const report = page.locator('a[href*="/rapports/combat/"]').first();
  await expect(report).toBeVisible();
  await expect(page.getByRole('link', { name: 'Combats', exact: true })).toHaveAttribute('aria-current', 'page');
  await page.screenshot({ path: testInfo.outputPath('reports-combat.png'), fullPage: true, animations: 'disabled' });
  await report.click();
  const family = page.locator('.rr-unit').filter({has:page.getByText('Escadre de défense',{exact:true})});
  await expect(family.getByRole('button',{name:/Basique/})).toContainText('12 000');
  await expect(family.locator('[data-stats=all] .rr-negative')).toHaveText('−1 234');
  await expect(family.getByRole('button',{name:/Basique/})).toBeEnabled();
  await family.getByRole('button',{name:/Basique/}).press('Enter');
  await expect(family.locator('[data-stats=basic]')).toBeVisible();
  for (const width of [1280, 768, 390]) {
    await page.setViewportSize({ width, height: 900 });
    if (await page.evaluate(() => document.documentElement.scrollWidth > innerWidth)) {
      const overflow = await page.locator('main').evaluate(main => [...main.querySelectorAll('*')].map(element => {
        const rect = element.getBoundingClientRect();
        return { tag: element.tagName, class: element.className, text: element.textContent.trim().slice(0, 60), left: rect.left, right: rect.right, width: rect.width };
      }).filter(box => box.width > 1 && box.left >= 0 && box.right > innerWidth + 1).slice(-20));
      const proofPath = testInfo.outputPath(`debordement-${width}.json`);
      await writeFile(proofPath, JSON.stringify(overflow));
      await testInfo.attach(`debordement-${width}`, { path: proofPath, contentType: 'application/json' });
    }
    await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
  }
  await page.screenshot({ path: testInfo.outputPath('combat-detail-390.png'), fullPage: true, animations: 'disabled' });
  await expect(page.getByText('Le détail des rounds est indisponible pour ce rapport historique.')).toBeVisible();

  snapshot.participants[0].camp = 'defenders';
  snapshot.participants[0].units.push(
    { slug: 'fighter', tier: 'intermediate', label: 'Chasseur intermédiaire', quantity: 2 },
    { slug: 'fighter', tier: 'superior', label: 'Chasseur supérieur', quantity: 1 },
  );
  snapshot.participants.push({ player_universe_id: 0, fleet_id: 2, role: 'attacker', camp: 'enemy',
    units: [{ slug: 'frigate', label: 'Frégate ennemie', quantity: 3 }] });
  snapshot.defenses = [{ id: '77', slug: 'laser', tier: 'intermediate', label: 'Tourelle ionique', quantity: 10 }];
  snapshot.losses = { '1:fighter:intermediate': 1, '2:frigate': 1, 'planet:77:laser:intermediate': 10 };
  snapshot.defense_rebuilt = { 'laser:intermediate': 3 };
  const rounds = [{ number: 1, shots: [
    { attacker: '1:defender:fighter:intermediate:1', target: '2:attacker:frigate:1', hit: true, destroyed: true },
    { attacker: '2:attacker:frigate:2', target: '1:defender:fighter:intermediate:1', hit: true, destroyed: true },
    ...Array.from({ length: 10 }, (_, i) => ({ attacker: '2:attacker:frigate:3',
      target: `planet:77:static_defense:laser:intermediate:${i + 1}`, hit: true, destroyed: true })),
  ] }];
  const logId = queryIsolatedSql(project, `SELECT id FROM combat_log WHERE combat_event_id=${eventId}`);
  runIsolatedSql(project, `UPDATE combat_log SET snapshot=${quote(JSON.stringify(snapshot))}, rounds=${quote(JSON.stringify(rounds))} WHERE id=${Number(logId)}`);
  await page.reload();
  const round = page.locator('.rr-log > details').filter({has:page.getByText('Round 1',{exact:true})});
  await expect(round).not.toHaveAttribute('open','');
  const summary = round.locator(':scope > summary');
  await summary.press('Enter');
  const camps = round.locator('.rr-army');
  await expect(camps).toHaveCount(2);
  const own = camps.filter({has:page.getByRole('heading',{name:'Défenseurs'})});
  const intermediate = own.getByRole('button', { name: /Escadre de défense · Intermédiaire · Engagés :\s*2\s*Pertes :\s*−1/ });
  await expect(intermediate).toBeEnabled();
  await intermediate.press('Enter');
  await expect(intermediate).toHaveAttribute('aria-pressed','true');
  await expect(intermediate.locator('../..').locator('[data-stats=intermediate] dd')).toHaveText(['1','1','100 %','−1']);
  await intermediate.press('Enter');
  await expect(intermediate.locator('../..').locator('[data-stats=all]')).toBeVisible();
  const reconstruction = page.locator('details').filter({has:page.getByText('Bilan des défenses reconstruites',{exact:true})});
  await reconstruction.locator('summary').press('Enter');
  await expect(reconstruction.getByRole('row').filter({hasText:'Tourelle ionique · Intermédiaire'}).getByRole('cell')).toHaveText(['10','3','7']);
  for (const width of [1920,1440,768,390,320]) {
    await page.setViewportSize({width,height:900});
    await page.evaluate(() => document.fonts.ready.then(() => undefined));
    // Mesurer les deux camps dans la même mise en page, après le redimensionnement.
    await expect.poll(() => camps.evaluateAll((elements, viewport) => {
      if (elements.length !== 2) return false;
      const [left, right] = elements.map(element => element.getBoundingClientRect());
      const ordered = viewport >= 1440 ? right.left >= left.right : right.top >= left.bottom;
      return document.documentElement.scrollWidth <= viewport && ordered && left.width > 0 && right.width > 0;
    }, width), { message: `Camps alignés sans débordement à ${width} px` }).toBe(true);
    await page.screenshot({path:testInfo.outputPath(`rapport-combat-${width}.png`),fullPage:true,animations:'disabled'});
  }
  await summary.press('Enter');
  await expect(round).not.toHaveAttribute('open','');

  await page.getByRole('button', {name:'Partager le rapport'}).click();
  const link = page.getByRole('link', {name:'Ouvrir', exact:true});
  await expect(link).toBeVisible();
  await page.goto(await link.getAttribute('href'));
  const rank = page.locator('.rr-army').getByRole('button', {name:/Escadre de défense · Intermédiaire · Engagés/}).first();
  for (const width of [1920, 390]) {
    await page.setViewportSize({width, height:900});
    await expect(rank).toHaveAccessibleName(/Engagés :\s*2\s*Pertes :\s*−1/);
    await expect(rank.locator('b')).toBeVisible();
    await expect(rank.locator('[data-rank-loss]')).toHaveText('−1');
    const label = await rank.locator('.visually-hidden').first().boundingBox();
    expect(label.width).toBeLessThanOrEqual(1);
    expect(label.height).toBeLessThanOrEqual(1);
  }
});

test('Retour admin : titre long, note lisible et sauvegarde du suivi', async ({ page }, testInfo) => {
  const email = await enter(page, true);
  const project = process.env.BROWSER_ROUTER;
  const title = 'Signalement' + 'TrèsLong'.repeat(15);
  runIsolatedSql(project, `INSERT INTO user_feedback (player_id,type,priority,title,description,status,created_at)
    SELECT id, 'bug', 'high', ${quote(title.slice(0, 120))}, 'Description de test', 'open', UTC_TIMESTAMP()
    FROM player WHERE email=${quote(email)}`);
  const id = queryIsolatedSql(project, 'SELECT MAX(id) FROM user_feedback');
  await page.goto(`/admin/feedbacks/${id}`);
  const note = page.getByLabel(/Note interne/);
  for (const width of [1920, 1280, 930, 768, 390]) {
    await page.setViewportSize({ width, height: 900 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
    await expect(note).toBeVisible();
  }
  await note.focus();
  await expect(note).toBeFocused();
  await note.fill('Vérification réalisée en base temporaire.');
  await page.getByLabel('Statut', { exact: true }).selectOption('in_progress');
  await page.screenshot({ path: testInfo.outputPath('feedback-detail-390.png'), fullPage: true, animations: 'disabled' });
  await page.getByRole('button', { name: 'Enregistrer les changements' }).click();
  await expect(note).toHaveValue('Vérification réalisée en base temporaire.');
  await expect(page.getByLabel('Statut', { exact: true })).toHaveValue('in_progress');
  await expect(page.locator('.feedback-internal-note')).toContainText('Vérification réalisée');
});
