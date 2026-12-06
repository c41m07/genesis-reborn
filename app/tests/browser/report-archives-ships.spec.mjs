import { test, expect } from './support/isolated-test.mjs';
import { execFileSync } from 'node:child_process';
import AxeBuilder from '@axe-core/playwright';
import { runIsolatedSql, queryIsolatedSql } from './support/game-fixtures.mjs';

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

async function cancelReportRemovalWithKeyboard(page, button) {
  await expect(page.locator('html[data-turbo-preview]')).toHaveCount(0);
  await expect(button).toBeEnabled();
  await button.focus();
  await expect(button).toBeFocused();
  await Promise.all([
    page.waitForEvent('dialog', { timeout: 5000 }).then(async dialog => {
      await dialog.dismiss();
      expect(dialog.type()).toBe('confirm');
      expect(dialog.message()).toContain('Supprimer définitivement');
    }),
    page.keyboard.press('Enter'),
  ]);
}

test('Archives personnelles : sélection, restauration, ordre mixte, clavier et mobile', async ({ page, browser }, testInfo) => {
  const user = await enter(page);
  const project = process.env.BROWSER_ROUTER;
  runIsolatedSql(project, "INSERT INTO fleet (player_universe_id,home_planet_id,status,mission,speed_ratio,cargo,reserved_fuel,orbit_fuel,orbit_duration_seconds,travel_seconds,dispatch_token) VALUES ("+user.memberId+","+user.planetId+",'completed','transport',1,'{}',0,0,0,0,'')");
  runIsolatedSql(project, "INSERT INTO transport_report (fleet_id,sender_id,recipient_id,status,snapshot,created_at) SELECT MAX(id),"+user.memberId+","+user.memberId+",'delivered',JSON_OBJECT('sender','Commandant','recipient','Commandant','destination','Alpha:1:1'),'2030-01-02 10:00:00' FROM fleet WHERE player_universe_id="+user.memberId);
  runIsolatedSql(project, "INSERT INTO espionage_report (sender_id,target_id,result,created_at,probes_sent,intel_categories,detection_chance,sender_espionage_level,target_espionage_level,target_counter_espionage_level,snapshot) VALUES ("+user.memberId+","+user.planetId+",'success','2030-01-01 10:00:00',1,0,0,0,0,0,'{}')");
  await page.goto('/rapports');
  const entries = page.locator('.report-archive-entry');
  await expect(entries).toHaveCount(2);
  const noScript = await browser.newContext({
    javaScriptEnabled: false,
    storageState: await page.context().storageState(),
  });
  try {
    const reports = await noScript.newPage();
    await reports.goto(page.url());
    await expect(reports.locator('.report-archive-entry')).toHaveCount(2);
    await expect(reports.getByRole('button', { name: /Supprimer le rapport Espionnage/ })).toBeDisabled();
    await expect(reports.getByRole('button', { name: 'Supprimer la sélection', exact: true })).toBeDisabled();
    await expect(reports.getByRole('button', { name: /Archiver le rapport Espionnage/ })).toBeEnabled();
    const fallback = reports.getByText(/^Confirmer le retrait du rapport Espionnage/);
    const confirmation = fallback.locator('..').getByRole('button', { name: 'Confirmer la suppression du rapport', exact: true });
    await expect(confirmation).toBeHidden();
    await fallback.press('Enter');
    await expect(confirmation).toBeVisible();
    await fallback.press('Enter');
    await expect(confirmation).toBeHidden();
    await expect(reports.locator('.report-archive-entry')).toHaveCount(2);
  } finally {
    await noScript.close();
  }
  await expect(page.getByText('Tout supprimer', { exact:true })).toHaveCount(0);
  await expect(entries.first().locator('.report-row')).toContainText('Transport');
  const checkbox = entries.first().getByRole('checkbox', { name: /Sélectionner le rapport/ });
  await expect(checkbox).toBeVisible();
  expect(await entries.first().locator('.report-select span').evaluate(el=>getComputedStyle(el).position)).toBe('absolute');
  const alignment = await entries.first().evaluate(el=>{
    const box=el.querySelector('input[type=checkbox]').getBoundingClientRect();
    const row=el.querySelector('.report-row').getBoundingClientRect();
    return {box:box.y+box.height/2,row:row.y+row.height/2};
  });
  expect(Math.abs(alignment.box-alignment.row)).toBeLessThanOrEqual(2);
  await expect(page.getByText('Les archives sont personnelles et restaurables.', { exact:false })).toHaveCount(0);
  await page.screenshot({path:testInfo.outputPath('reports-aligned-desktop.png'),fullPage:true});

  await entries.first().getByRole('checkbox').focus();
  await expect(entries.first().getByRole('checkbox')).toBeFocused();
  await page.keyboard.press('Space');
  await entries.last().getByRole('checkbox').check();
  await expect(page.locator('.report-selection [role="status"]')).toContainText('2 rapports sélectionnés');
  const selectAll = page.getByRole('checkbox', { name: 'Tout sélectionner sur cette page' });
  await expect(selectAll).toBeChecked();
  await selectAll.uncheck();
  await expect(page.getByRole('button', { name: 'Archiver la sélection', exact: true })).toBeDisabled();
  await selectAll.focus();
  await page.keyboard.press('Space');
  await expect(entries.locator('input[type="checkbox"]:checked')).toHaveCount(2);
  await page.getByRole('button', { name: 'Archiver la sélection', exact: true }).click();
  await expect(page.getByRole('heading', { name: 'Aucun rapport dans cette catégorie' })).toBeVisible();
  await page.getByRole('link', { name: 'Archives personnelles', exact: true }).click();
  await expect(page.locator('.report-archive-entry')).toHaveCount(2);
  const violations = (await new AxeBuilder({page}).include('.report-center').analyze()).violations.filter(v => ['critical','serious'].includes(v.impact));
  expect(violations).toEqual([]);
  await page.setViewportSize({ width:390, height:844 });
  await page.screenshot({ path:testInfo.outputPath('archives-mobile.png'), fullPage:true, animations:'disabled' });
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBeTruthy();
  const removeAll = page.getByText('Tout supprimer', { exact:true });
  const confirmAll = page.getByRole('button', { name:'Confirmer la suppression', exact:true });
  await expect(removeAll).toBeVisible();
  await expect(confirmAll).toBeHidden();
  await removeAll.focus();
  await page.keyboard.press('Enter');
  await expect(confirmAll).toBeVisible();
  await expect(page.getByText(/sur toutes les pages/)).toBeVisible();
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBeTruthy();
  await removeAll.click();
  await expect(confirmAll).toBeHidden();
  await expect(entries).toHaveCount(2);
  await page.locator('.report-archive-entry').first().getByRole('button', { name: /Restaurer le rapport/ }).click();
  await expect(page.locator('.report-archive-entry')).toHaveCount(1);
  await page.getByRole('link', { name:'Rapports actifs', exact:true }).click();
  await expect(page.locator('.report-row')).toHaveCount(1);
  await expect(page.locator('.report-row')).toContainText('Transport');
  expect(Number(queryIsolatedSql(project,"SELECT COUNT(*) FROM report_archive WHERE player_universe_id="+user.memberId+" AND archived_at IS NOT NULL"))).toBe(1);
  expect(Number(queryIsolatedSql(project,"SELECT COUNT(*) FROM transport_report WHERE sender_id="+user.memberId))).toBe(1);

  await page.getByRole('link', { name:'Archives personnelles', exact:true }).click();
  const archivedReport = page.locator('.report-row');
  const source = await archivedReport.getAttribute('href');
  await expect(page.getByRole('button', { name:'Supprimer la sélection', exact:true })).toBeDisabled();
  const remove = page.getByRole('button', { name:/Supprimer le rapport Espionnage/ });
  await cancelReportRemovalWithKeyboard(page, remove);
  await expect(archivedReport).toHaveCount(1);
  page.once('dialog', dialog => dialog.accept());
  await remove.click();
  await expect(page.getByRole('heading', { name:'Aucun rapport archivé dans cette catégorie' })).toBeVisible();
  expect(Number(queryIsolatedSql(project,"SELECT COUNT(*) FROM report_archive WHERE player_universe_id="+user.memberId+" AND removed_at IS NOT NULL"))).toBe(1);
  expect(Number(queryIsolatedSql(project,"SELECT COUNT(*) FROM espionage_report WHERE sender_id="+user.memberId))).toBe(1);
  expect((await page.goto(source)).status()).toBe(404);

  await page.goto('/rapports');
  await entries.getByRole('button', { name:/Archiver le rapport Transport/ }).click();
  await page.getByRole('link', { name:'Archives personnelles', exact:true }).click();
  await removeAll.click();
  await confirmAll.click();
  await expect(page.getByRole('heading', { name:'Aucun rapport archivé dans cette catégorie' })).toBeVisible();
  expect(Number(queryIsolatedSql(project,"SELECT COUNT(*) FROM report_archive WHERE player_universe_id="+user.memberId+" AND removed_at IS NOT NULL"))).toBe(2);
  expect(Number(queryIsolatedSql(project,"SELECT COUNT(*) FROM transport_report WHERE sender_id="+user.memberId))).toBe(1);

  runIsolatedSql(project, `INSERT INTO espionage_report (sender_id,target_id,result,created_at,probes_sent,intel_categories,detection_chance,sender_espionage_level,target_espionage_level,target_counter_espionage_level,snapshot) VALUES (${user.memberId},${user.planetId},'success',UTC_TIMESTAMP(),1,0,0,0,0,0,'{}')`);
  await page.getByRole('link', { name: 'Rapports actifs', exact: true }).click();
  const activeRemove = entries.getByRole('button', { name: /Supprimer le rapport Espionnage/ });
  await cancelReportRemovalWithKeyboard(page, activeRemove);
  await expect(entries).toHaveCount(1);
  expect(queryIsolatedSql(project, `SELECT COUNT(*) FROM report_archive WHERE player_universe_id=${user.memberId} AND removed_at IS NOT NULL AND archived_at IS NULL`)).toBe('0');
  page.once('dialog', dialog => dialog.accept());
  await activeRemove.click();
  await expect(entries).toHaveCount(0);
  expect(queryIsolatedSql(project, `SELECT COUNT(*) FROM report_archive WHERE player_universe_id=${user.memberId} AND removed_at IS NOT NULL AND archived_at IS NULL`)).toBe('1');
});

test('Administration : attribution de vaisseaux confirmée, auditée et sans double effet', async ({ page, browser }, testInfo) => {
  test.setTimeout(120000);
  const userPage=await browser.newPage();
  const user=await enter(userPage);
  expect((await userPage.goto('/admin/joueurs/'+user.playerId)).status()).toBe(403);
  await userPage.close();
  await enter(page,true);
  await page.goto('/admin/joueurs/'+user.playerId);
  const details=page.locator('#ships-'+user.planetId);
  await details.locator('summary').click();
  await details.getByLabel('Type de vaisseau', {exact:true}).selectOption('fighter');
  await details.getByLabel('Rang', {exact:true}).selectOption('intermediate');
  await details.getByLabel('Quantité à attribuer', {exact:true}).fill('7');
  await details.getByLabel('Motif de l’attribution (obligatoire)', {exact:true}).fill('Compensation vérifiée');
  await details.getByRole('checkbox').check();
  const body=await details.locator('form').evaluate(form=>Object.fromEntries(new FormData(form)));
  await page.setViewportSize({width:390,height:844});
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1)).toBeTruthy();
  await page.screenshot({path:testInfo.outputPath('attribution-mobile.png'),fullPage:true, animations:'disabled'});
  await details.getByRole('button',{name:'Attribuer les vaisseaux',exact:true}).click();
  await expect(page.getByText('Vaisseaux attribués et attribution journalisée.',{exact:true})).toBeVisible();
  const project=process.env.BROWSER_ROUTER;
  const sql="SELECT COALESCE(SUM(s.quantity),0) FROM fleet_ship s JOIN fleet f ON f.id=s.fleet_id WHERE f.home_planet_id="+user.planetId+" AND f.status='idle' AND s.slug='fighter' AND s.tier='intermediate'";
  expect(Number(queryIsolatedSql(project,sql))).toBe(7);
  const status=await page.evaluate(async ({url,body})=>(await fetch(url,{method:'POST',body:new URLSearchParams(body)})).status,{url:'/admin/joueurs/'+user.playerId+'/colonies/'+user.planetId+'/vaisseaux',body});
  expect(status).toBe(200);
  expect(Number(queryIsolatedSql(project,sql))).toBe(7);
  expect(Number(queryIsolatedSql(project,"SELECT COUNT(*) FROM admin_audit_log WHERE action='admin_ships_grant' AND target_id="+user.planetId))).toBe(1);
});
