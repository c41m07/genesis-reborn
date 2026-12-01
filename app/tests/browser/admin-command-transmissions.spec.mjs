import { test, expect } from './support/isolated-test.mjs';
import { queryIsolatedSql, runIsolatedSql } from './support/game-fixtures.mjs';
import AxeBuilder from '@axe-core/playwright';

async function enter(page, name, admin = false) {
  const email = name.toLowerCase() + '@example.test';
  const password = 'Browser-test-2026!';
  await page.goto('/inscription');
  await page.getByLabel('Adresse email').fill(email);
  await page.getByLabel('Nom de commandant').fill(name);
  await page.getByLabel('Mot de passe (12 caractères minimum)', { exact: true }).fill(password);
  await page.getByLabel('Confirmer le mot de passe').fill(password);
  await page.getByRole('button', { name: 'Créer mon compte' }).click();
  await expect(page).toHaveURL(/connexion/);
  if (admin) runIsolatedSql(process.env.BROWSER_ROUTER, "UPDATE player SET roles='[\"ROLE_ADMIN\"]' WHERE username='PosteAdmin'");
  await page.getByLabel('Adresse email').fill(email);
  await page.getByLabel('Mot de passe', { exact: true }).fill(password);
  await page.getByRole('button', { name: /Connexion/ }).click();
  await page.locator('.universe-card').filter({ has: page.getByRole('button') }).first().getByRole('button').click();
  await expect(page).toHaveURL(/planetes\/\d+$/);
}

async function selectAccount(page, name) {
  await page.getByLabel('Pseudo du joueur').fill(name);
  await page.getByRole('button', { name: 'Rechercher', exact: true }).click();
  const choice = page.getByRole('radio', { name: new RegExp(name) });
  await choice.focus();
  await page.keyboard.press('Space');
  await expect(choice).toBeChecked();
}

test('Transmissions officielles depuis le panel, classement, conversations et rejeu', async ({ page, browser }) => {
  test.setTimeout(180000);
  const peer = await browser.newPage();
  const query = sql => queryIsolatedSql(process.env.BROWSER_ROUTER, sql);
  const seed = sql => runIsolatedSql(process.env.BROWSER_ROUTER, sql);
  await enter(page, 'PosteAdmin', true);
  await enter(peer, 'PosteJoueur');
  const main = Number(query("SELECT universe_id FROM player_universe JOIN player ON player.current_player_universe_id=player_universe.id WHERE username='PosteJoueur'"));
  seed(`
    INSERT INTO player (username,email,password,roles,preferences) VALUES
      ('PosteOfficiel','officiel@example.test','unused','[]','{}'), ('Isole','isole@example.test','unused','[]','{}'),
      ('Repli','repli@example.test','unused','[]','{}');
    INSERT INTO universe (name,slug,status,game_settings) VALUES ('Secondaire','test-transmissions','active','{}');
    INSERT INTO player_universe (player_id,universe_id,joined_at)
      SELECT p.id,u.id,UTC_TIMESTAMP() FROM player p CROSS JOIN universe u
      WHERE p.username IN ('PosteOfficiel','Repli') AND (u.id=${main} OR u.slug='test-transmissions');
    INSERT INTO player_universe (player_id,universe_id,joined_at)
      SELECT p.id,u.id,UTC_TIMESTAMP() FROM player p CROSS JOIN universe u
      WHERE p.username='PosteJoueur' AND u.slug='test-transmissions';
    UPDATE player_universe m JOIN player p ON p.id=m.player_id SET m.forgotten_at=UTC_TIMESTAMP()
      WHERE p.username='Repli' AND m.universe_id=${main};
    DELETE FROM leaderboard_snapshot WHERE universe_id=${main};
  `);
  const centreMember = Number(query(`SELECT m.id FROM player_universe m JOIN player p ON p.id=m.player_id WHERE p.username='PosteOfficiel' AND m.universe_id=${main}`));
  await peer.goto('/messages?with=' + centreMember);
  await peer.locator('#private-content').fill('Conversation antérieure');
  await peer.getByRole('button', { name: 'Envoyer', exact: true }).click();
  await expect(peer.locator('.message-pane')).toContainText('Conversation antérieure');
  await peer.goto('/classement');
  await expect(peer.locator('.ranking-table')).toContainText('PosteOfficiel');
  expect((await peer.goto('/admin/transmissions')).status()).toBe(403);

  await page.goto('/admin');
  await page.getByRole('navigation', { name: 'Console d’administration' }).getByRole('link', { name: 'Animation' }).click();
  await page.locator('main .admin-module-card').filter({ hasText: 'Transmissions du Centre de commandement' }).click();
  await page.getByRole('link', { name: 'Désigner le compte officiel' }).click();
  await selectAccount(page, 'PosteOfficiel');
  await page.getByRole('button', { name: 'Désigner ce compte' }).click();
  await expect(page.locator('.flash.success')).toContainText('Compte officiel désigné');
  await peer.goto('/classement');
  await expect(peer.locator('.ranking-table')).not.toContainText('PosteOfficiel');
  const rows = await peer.evaluate(async () => (await (await fetch('/api/classement')).json()).players);
  expect(rows.map(row => row.username).sort()).toEqual(['PosteAdmin', 'PosteJoueur']);
  for (const key of ['points','buildings','research','fleet','planets','credits']) {
    expect(rows.map(row => row.ranks[key]).sort()).toEqual([1, 2]);
  }
  await peer.goto('/joueurs/' + centreMember);
  await expect(peer.getByText('Compte officiel du Centre de commandement · Hors classement.')).toBeVisible();
  await expect(peer.locator('.social-profile-scores')).toHaveCount(0);
  await expect(peer.getByRole('link', { name: 'Écrire à PosteOfficiel' })).toBeVisible();

  await page.getByRole('link', { name: 'Un joueur précis' }).click();
  await selectAccount(page, 'Isole');
  await page.getByLabel('Message privé').fill('Essai inaccessible');
  await page.getByRole('button', { name: 'Voir l’aperçu' }).click();
  await expect(page.locator('main')).toContainText('Aucun compte ne peut recevoir');
  await expect(page.getByRole('button', { name: 'Confirmer l’envoi' })).toHaveCount(0);
  await page.goto('/admin/transmissions?scope=single');
  await selectAccount(page, 'PosteJoueur');
  const content = 'Transmission ciblée\nDeuxième ligne **du message**.';
  await page.getByLabel('Message privé').fill(content);
  await page.getByRole('button', { name: 'Voir l’aperçu' }).click();
  await expect(page.getByText(content, { exact: true })).toBeVisible();
  for (const theme of ['dark', 'light']) {
    seed(`UPDATE player SET preferences=JSON_OBJECT('theme','${theme}') WHERE username='PosteAdmin'`);
    for (const width of [1440,390]) {
      await page.setViewportSize({ width, height: 900 });
      await page.reload();
      await expect(page.locator('body')).toHaveAttribute('data-theme', theme);
      expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
      expect((await new AxeBuilder({page}).include('#admin-main').withTags(['wcag2a','wcag2aa','wcag21aa']).analyze()).violations).toEqual([]);
    }
  }
  const url = page.url();
  const token = await page.locator('main form input[name="_token"]').inputValue();
  const post = (tab, csrf) => tab.evaluate(async ({ url, csrf }) => (await fetch(url, {
    method: 'POST', body: new URLSearchParams({ _token: csrf }),
  })).status, { url, csrf });
  expect(await post(peer, token)).toBe(403);
  expect(await post(page, 'invalide')).toBe(403);
  await page.getByRole('button', { name: 'Confirmer l’envoi' }).focus();
  const secondTab = await page.context().newPage();
  await secondTab.goto(url);
  const [, duplicateStatus] = await Promise.all([page.keyboard.press('Enter'), post(secondTab, token)]);
  expect(duplicateStatus).toBe(200);
  await secondTab.close();
  await expect(page.locator('main')).toContainText('Comptes ayant reçu le MP : 1');
  expect(await post(page, token)).toBe(200);
  await page.reload();
  await expect(page.locator('main')).toContainText('Comptes ayant reçu le MP : 1');
  expect(query(`SELECT COUNT(*) FROM social_message WHERE sender_id=${centreMember} AND read_at IS NULL`)).toBe('1');
  await peer.goto('/messages');
  await expect(peer.locator('.inbox-heading')).toContainText('1 non lu');
  await peer.locator('.inbox-item').filter({ hasText: 'PosteOfficiel' }).click();
  await expect(peer.locator('.message-pane')).toContainText('Conversation antérieure');
  await expect(peer.locator('.message-content strong')).toHaveText('du message');
  await peer.locator('#private-content').fill('Réponse à la transmission');
  await peer.getByRole('button', { name: 'Envoyer', exact: true }).click();
  await expect(peer.locator('.message-pane')).toContainText('Réponse à la transmission');

  await page.getByRole('link', { name: 'Nouvelle transmission' }).click();
  await page.getByLabel('Message privé').fill('Transmission collective');
  await page.getByRole('button', { name: 'Voir l’aperçu' }).click();
  await expect(page.locator('dd').nth(2)).toHaveText('3');
  await expect(page.locator('dd').nth(3)).toHaveText('1');
  // Une boîte devenue prioritaire rend la confirmation obsolète, même à effectif identique.
  seed("UPDATE player p JOIN player_universe m ON m.player_id=p.id JOIN universe u ON u.id=m.universe_id SET p.current_player_universe_id=m.id WHERE p.username='PosteJoueur' AND u.slug='test-transmissions'");
  await page.getByRole('button', { name: 'Confirmer l’envoi' }).click();
  await expect(page.locator('.flash.error')).toContainText('Vérifiez un nouvel aperçu');
  await expect(page.getByLabel('Message privé')).toHaveValue('Transmission collective');
  await page.getByRole('button', { name: 'Voir l’aperçu' }).click();
  await page.getByRole('button', { name: 'Confirmer l’envoi' }).click();
  await expect(page.locator('main')).toContainText('Comptes ayant reçu le MP : 3. Comptes injoignables : 1.');
  const deliveries = query(`SELECT p.username,u.slug FROM social_message s JOIN player_universe m ON m.id=s.recipient_id
    JOIN player p ON p.id=m.player_id JOIN universe u ON u.id=m.universe_id JOIN player_universe sender ON sender.id=s.sender_id
    JOIN player official ON official.id=sender.player_id WHERE s.content='Transmission collective' AND sender.universe_id=m.universe_id
    AND official.username='PosteOfficiel' AND s.read_at IS NULL ORDER BY p.username`);
  expect(deliveries.split('\n')).toEqual([`PosteAdmin\t${query('SELECT slug FROM universe WHERE id='+main)}`, 'PosteJoueur\ttest-transmissions', 'Repli\ttest-transmissions']);
  expect(query("SELECT COUNT(*) FROM notification WHERE message='Nouveau message privé de PosteOfficiel.'")).toBe('4');
  await expect.poll(() => query("SELECT COUNT(*) FROM outbox_message o JOIN notification n ON n.id=o.target_id WHERE o.kind='notification' AND n.message='Nouveau message privé de PosteOfficiel.'")).toBe('0');
  expect(query("SELECT COUNT(*) FROM admin_audit_log a JOIN player p ON p.id=a.actor_id WHERE p.username='PosteAdmin' AND a.action='command_transmission_sent' AND a.created_at IS NOT NULL AND a.operation_key IS NOT NULL AND a.details NOT LIKE '%Transmission%'")).toBe('2');
  await peer.close();
});
