import { openFirstStepsGuide } from './support/first-steps-guide.mjs';
import { test, expect } from './support/isolated-test.mjs';
import { queryIsolatedSql, runIsolatedSql } from './support/game-fixtures.mjs';
import AxeBuilder from '@axe-core/playwright';

async function enterUniverse(page, name, email) {
  const password = crypto.randomUUID() + 'aA1!';
  await page.goto('/inscription');
  await page.getByLabel('Adresse email').fill(email);
  await page.getByLabel('Nom de commandant').fill(name);
  await page.getByLabel('Mot de passe (12 caractères minimum)', { exact: true }).fill(password);
  await page.getByLabel('Confirmer le mot de passe').fill(password);
  await page.getByRole('button', { name: 'Créer mon compte' }).click();
  await page.getByLabel('Adresse email').fill(email);
  await page.getByLabel('Mot de passe', { exact: true }).fill(password);
  await page.getByRole('button', { name: /Connexion/ }).click();
  await page.locator('.universe-card').filter({ has: page.getByRole('heading', { name: /Omega/ }) })
    .getByRole('button').click();
  await expect(page).toHaveURL(/planetes\/\d+$/);
}

async function createGuild(page, name, tag) {
  await page.goto('/guildes/creer');
  await page.getByLabel('Nom de votre nouvelle guilde').fill(name);
  await page.getByLabel('Tag de la guilde', { exact: true }).fill(tag);
  await page.getByRole('button', { name: 'Fonder une guilde' }).click();
  await expect(page.getByRole('heading', { level: 1 })).toHaveText('Ma guilde');
}

test('L1C A : rôles, formulaires, traités et confirmations natives de gestion', async ({ page, browser, baseURL }, testInfo) => {
  test.setTimeout(240000);
  const suffix = crypto.randomUUID().slice(0, 8);
  const project = process.env.BROWSER_ROUTER;
  const ownerEmail = 'control-owner-' + suffix + '@example.test';
  const memberName = 'Cassiopée-des-Confins-' + suffix;
  const guildName = 'Les Vigies de l’Aube ' + suffix;
  const peerGuild = 'Les Veilleurs du Nexus ' + suffix;
  const rankName = 'Diplomate des frontières et des systèmes lointains';
  const memberContext = await browser.newContext({ baseURL });
  const peerContext = await browser.newContext({ baseURL });
  try {
    await enterUniverse(page, 'Orion-' + suffix, ownerEmail);
    await createGuild(page, guildName, 'V' + suffix.slice(0, 4));
    const guildId = Number(queryIsolatedSql(project, `SELECT id FROM guild WHERE name='${guildName.replaceAll("'", "''")}'`));
    const originalLeader = Number(queryIsolatedSql(project, `SELECT leader_id FROM guild WHERE id=${guildId}`));
    await page.goto('/guildes/gestion');
    await expect(page.getByText('Aucun autre membre ne peut recevoir le commandement.')).toBeVisible();
    await expect(page.getByLabel('Nouveau commandant')).toBeDisabled();
    await expect(page.getByRole('button', { name: 'Transférer le commandement' })).not.toBeVisible();
    await page.getByText('Vérifier le transfert', { exact: true }).click();
    await expect(page.getByRole('button', { name: 'Transférer le commandement' })).toBeDisabled();

    const member = await memberContext.newPage();
    await enterUniverse(member, memberName, 'control-member-' + suffix + '@example.test');
    await member.goto('/guildes?q=' + encodeURIComponent(guildName));
    await member.getByRole('button', { name: 'Demander à rejoindre' }).click();
    await expect(member.getByText('Candidature envoyée. Elle doit être acceptée par la guilde.', { exact: true })).toBeVisible();
    await page.goto('/guildes');
    await page.goto('/guildes/candidatures');
    await page.getByRole('button', { name: /Accepter la candidature de/ }).click();
    await expect(page.getByText('Demande acceptée : l’adhésion est enregistrée.', { exact: true })).toBeVisible();
    await member.goto('/guildes');
    await page.goto('/guildes/grades?rank=0');
    await page.getByLabel('Nom du grade', { exact: true }).fill(rankName);
    await page.getByLabel('Priorité du grade').fill('10');
    await page.getByLabel('Proposer et accepter les alliances de guilde').check();
    await page.getByRole('button', { name: 'Créer le grade', exact: true }).click();
    await page.goto('/guildes/membres');
    await expect(page.getByRole('row').filter({ hasText: memberName }).getByLabel('Grade de '+memberName, { exact: true })).toBeVisible();
    await page.getByLabel('Grade de ' + memberName, { exact: true }).selectOption({ label: rankName });
    await page.getByRole('button', { name: 'Attribuer le grade à ' + memberName, exact: true }).click();
    await member.goto('/guildes/grades');
    await expect(member.locator('.guild-rank-editor')).toContainText('Proposer et accepter les alliances de guilde');
    await expect(member.getByRole('button', { name: 'Enregistrer le grade', exact: true })).toHaveCount(0);
    await expect(member.getByRole('link', { name: 'Créer un grade', exact: true })).toHaveCount(0);
    await expect(member.getByText('Lecture seule', { exact: true })).toBeVisible();
    await member.goto('/guildes/gestion');
    const memberActions = member.getByRole('region', { name: 'Actions sensibles', exact: true });
    await expect(memberActions.getByRole('heading', { name: 'Départ de la guilde' })).toBeVisible();
    await expect(member.getByRole('region', { name: 'Réglages et commandement' })).toHaveCount(0);
    await expect(memberActions.getByRole('heading', { name: 'Dissolution' })).toHaveCount(0);
    await expect(memberActions.getByRole('button', { name: 'Quitter la guilde' })).not.toBeVisible();
    await member.setViewportSize({ width: 390, height: 844 });
    await member.screenshot({ path: testInfo.outputPath('S05-membre-390.png'), animations: 'disabled' });


    const description = 'Nous explorons les confins ensemble.\nEntraide et projets collectifs : chaque commandant trouve sa place.';
    await page.goto('/guildes/' + guildId + '/personnaliser');
    await page.getByLabel('Description', { exact: true }).fill(description);
    await page.getByLabel('Logo', { exact: true }).setInputFiles({
      name: 'image-invalide.svg', mimeType: 'image/svg+xml', buffer: Buffer.from('<svg/>'),
    });
    await page.getByRole('button', { name: 'Enregistrer la présentation' }).click();
    await expect(page.getByRole('alert')).toContainText('Votre texte est conservé');
    await expect(page.getByLabel('Description', { exact: true })).toHaveValue(description);
    await expect(page.getByLabel('Logo', { exact: true })).toHaveValue('');
    await page.getByRole('button', { name: 'Enregistrer la présentation' }).click();
    await expect(page).toHaveURL(new RegExp('/guildes/' + guildId + '$'));

    const peer = await peerContext.newPage();
    await enterUniverse(peer, 'Antarès-' + suffix, 'control-peer-' + suffix + '@example.test');
    await createGuild(peer, peerGuild, 'N' + suffix.slice(0, 4));
    await page.goto('/diplomatie?q=' + encodeURIComponent(peerGuild));
    await page.locator('.relation-results .guild-card').getByLabel('Traité à proposer').selectOption('allies');
    await page.getByRole('button', { name: 'Proposer le traité' }).click();
    await peer.goto('/diplomatie?q=' + encodeURIComponent(guildName));
    await peer.locator('.relation-results .guild-card').getByRole('button', { name: 'Accepter le traité' }).click();
    await peer.locator('.relation-results .guild-card').getByLabel('Traité à proposer').selectOption('defense');
    await peer.locator('.relation-results .guild-card').getByRole('button', { name: 'Proposer le traité' }).click();
    await member.goto('/diplomatie');
    await expect(member.locator('.guild-relations-list .guild-card > .badge')).toHaveText('Relation actuelle : Alliés');
    await expect(member.locator('.guild-relations-list').getByRole('button', { name: 'Accepter le traité' })).toHaveCount(0);
    await expect(member.getByText('Déclarer ennemis', { exact: true })).toHaveCount(0);

    for (const theme of ['dark', 'light']) {
      runIsolatedSql(project, `UPDATE player SET preferences=JSON_SET(CASE WHEN JSON_TYPE(preferences)='OBJECT' THEN preferences ELSE JSON_OBJECT() END,'$.theme','${theme}') WHERE email='${ownerEmail}'`);
      for (const width of [1920, 1440, 768, 390, 320]) {
        await page.setViewportSize({ width, height: width === 1920 ? 1080 : 900 });
        for (const [url, key, title] of [
          ['/guildes/grades', 'grades', 'Grades et permissions'],
          ['/guildes/gestion', 'gestion', 'Gestion de ma guilde'],
          ['/guildes/' + guildId + '/personnaliser', 'personnalisation', 'Personnaliser la guilde'],
          ['/diplomatie', 'traites', 'Relations entre guildes'],
        ]) {
          if (width === 1920 && key !== 'grades' && key !== 'gestion') continue;
          expect((await page.goto(url)).status()).toBe(200);
          await expect(page.getByRole('heading', { level: 1 })).toHaveText(title);
          await expect(page.locator('body')).toHaveAttribute('data-theme', theme);
          await expect(page.locator('.space-navigation a[aria-current="page"]')).toHaveCount(1);
          await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
          if (key === 'grades') {
            await expect(page.getByLabel('Nom du grade', { exact: true })).toHaveValue(rankName);
            await expect(page.locator('.guild-rank-editor input[type="checkbox"]')).toHaveCount(10);
            for (const name of [
              'Autoriser les livraisons de vaisseaux de l’Atelier du Hall',
              'Préparer et lancer les attaques groupées du Centre de commandement',
            ]) {
              const permission = page.getByRole('checkbox', { name, exact: true });
              await expect(permission).toBeVisible();
              await expect(permission).not.toBeChecked();
            }
            await expect(page.getByRole('checkbox', { name: 'Gérer les candidatures et inviter des commandants' })).toBeVisible();
            await expect(page.getByRole('navigation', { name: 'Grades de la guilde' }).locator('a').first()).toHaveText('Créer un grade');
            const selectedRank = page.locator('.guild-rank-navigation [aria-current="page"]');
            await expect(selectedRank).toHaveText(rankName + ' · priorité 10');
            expect(await selectedRank.evaluate((link) => {
              const title = link.querySelector('span').getBoundingClientRect();
              const priority = link.querySelector('small');
              const priorityBounds = priority.getBoundingClientRect();
              const card = link.getBoundingClientRect();
              const range = document.createRange();
              range.selectNodeContents(priority);
              return {
                belowName: priorityBounds.top >= title.bottom,
                fitsCard: priorityBounds.left >= card.left && priorityBounds.right <= card.right,
                textLines: range.getClientRects().length,
              };
            })).toEqual({ belowName: true, fitsCard: true, textLines: 1 });
            if (width === 1920 || width === 390) {
              const guide = await openFirstStepsGuide(page);
              await expect(guide).toHaveAttribute('open', '');
              await expect(guide.locator('.first-steps-popup-mount')).toBeVisible();
              await expect(guide.locator('summary[aria-label="Fermer Premiers pas"]')).toBeVisible();
              await expect(page.getByRole('button', { name: 'Enregistrer le grade' })).toBeEnabled();
            }
            const directory = await page.getByRole('region', { name: 'Grades de la guilde' }).boundingBox();
            const editor = await page.getByRole('region', { name: rankName, exact: true }).boundingBox();
            const name = await page.getByLabel('Nom du grade', { exact: true }).boundingBox();
            const priority = await page.getByLabel('Priorité du grade').boundingBox();
            if (width >= 1440) {
              expect(editor.x).toBeGreaterThanOrEqual(directory.x + directory.width);
              expect(priority.x).toBeGreaterThanOrEqual(name.x + name.width);
            } else {
              expect(editor.y).toBeGreaterThanOrEqual(directory.y + directory.height);
              expect(priority.y).toBeGreaterThanOrEqual(name.y + name.height);
            }
            await expect(page.getByLabel('Proposer et accepter les alliances de guilde')).toBeChecked();
          } else if (key === 'gestion') {
            const regular = page.getByRole('region', { name: 'Réglages et commandement' });
            const sensitive = page.getByRole('region', { name: 'Actions sensibles' });
            await expect(regular.getByLabel('Tag de la guilde', { exact: true })).toBeVisible();
            await expect(regular.getByLabel('Nouveau commandant')).toBeEnabled();
            await expect(sensitive.getByRole('heading', { name: 'Dissolution' })).toBeVisible();
            await expect(sensitive.getByRole('heading', { name: 'Départ de la guilde' })).toHaveCount(0);
            const settings = await regular.boundingBox();
            const review = await sensitive.boundingBox();
            if (width >= 1440) expect(review.x).toBeGreaterThanOrEqual(settings.x + settings.width);
            else expect(review.y).toBeGreaterThanOrEqual(settings.y + settings.height);
            await expect(page.getByRole('button', { name: 'Enregistrer le tag', exact: true })).toBeVisible();
            await expect(page.getByRole('button', { name: 'Transférer le commandement' })).not.toBeVisible();
            await expect(page.getByRole('button', { name: 'Dissoudre la guilde' })).not.toBeVisible();
          } else if (key === 'personnalisation') {
            await expect(page.getByLabel('Description', { exact: true })).toHaveValue(description);
          } else {
            await expect(page.locator('.guild-relations-list .badge')).toHaveText('Relation actuelle : Alliés');
            await expect(page.locator('.guild-relations-list').getByText(/^Proposition reçue : Pacte de défense/)).toBeVisible();
            await expect(page.locator('.guild-relations-list')).toContainText('La relation actuelle reste applicable');
          }
          if (width === 1920 && (key === 'grades' || key === 'gestion')) {
            await page.screenshot({ path: testInfo.outputPath('S04-S05-' + key + '-' + theme + '-1920.png'), animations: 'disabled', scale: 'css' });
          }
          if (width === 390) {
            expect((await new AxeBuilder({ page }).include('.guild-control')
              .withTags(['wcag2a', 'wcag2aa', 'wcag21aa']).analyze()).violations).toEqual([]);
            await page.screenshot({ path: testInfo.outputPath(`jeu-L1C-A-${key}-${theme}-${width}-ecran.png`), animations: 'disabled' });
          }
          if (width !== 320) {
            await page.screenshot({ path: testInfo.outputPath(`jeu-L1C-A-${key}-${theme}-${width}.png`), fullPage: true, animations: 'disabled' });
          }
        }
      }
    }

    await page.goto('/guildes/grades');
    await page.getByLabel('Nom du grade', { exact: true }).focus();
    await page.keyboard.press('Tab');
    await expect(page.getByLabel('Priorité du grade')).toBeFocused();
    await page.setViewportSize({ width: 1440, height: 900 });
    await expect(page.getByLabel('Priorité du grade')).toBeFocused();
    await page.setViewportSize({ width: 390, height: 900 });
    await expect(page.getByLabel('Priorité du grade')).toBeFocused();
    await page.locator('.space-navigation-menu summary').click();
    await page.getByRole('navigation', { name: 'Navigation de guilde' }).getByRole('link', { name: 'Gestion', exact: true }).click();
    await page.reload();
    await page.goBack();
    await expect(page).toHaveURL(/\/guildes\/grades$/);

    const nativeContext = await browser.newContext({ baseURL, javaScriptEnabled: false,
      viewport: { width: 390, height: 844 }, storageState: await page.context().storageState() });
    try {
      const native = await nativeContext.newPage();
      await native.goto('/guildes/gestion');
      await native.getByLabel('Nouveau commandant').selectOption({ label: memberName });
      await native.getByLabel('Nouveau commandant').focus();
      await native.keyboard.press('Enter');
      expect(Number(queryIsolatedSql(project, `SELECT leader_id FROM guild WHERE id=${guildId}`))).toBe(originalLeader);
      await expect(native.getByRole('button', { name: 'Transférer le commandement' })).not.toBeVisible();
      await native.getByText('Vérifier le transfert', { exact: true }).click();
      await expect(native.locator('.guild-action-review[open]')).toContainText('Vous perdrez les droits');
      await native.getByRole('button', { name: 'Transférer le commandement' }).click();
      await expect(native.getByRole('heading', { name: 'Départ de la guilde', exact: true })).toBeVisible();
      expect(Number(queryIsolatedSql(project, `SELECT leader_id FROM guild WHERE id=${guildId}`))).not.toBe(originalLeader);
      expect((await native.goto('/guildes/' + guildId + '/personnaliser')).status()).toBe(403);
      await native.goto('/guildes/gestion');
      await native.getByText('Examiner le départ', { exact: true }).click();
      await expect(native.locator('.guild-management-danger')).toContainText('Les dons de projet restent définitifs');
      await native.getByRole('button', { name: 'Quitter la guilde' }).click();
      await expect(native.getByRole('heading', { level: 1 })).toHaveText('Trouver une guilde');
    } finally {
      await nativeContext.close();
    }

    const successorContext = await browser.newContext({ baseURL, javaScriptEnabled: false,
      storageState: await memberContext.storageState() });
    try {
      const successor = await successorContext.newPage();
      await successor.goto('/guildes/gestion');
      await expect(successor.getByRole('button', { name: 'Dissoudre la guilde' })).not.toBeVisible();
      await successor.getByText('Examiner la dissolution', { exact: true }).click();
      await expect(successor.locator('.guild-management-danger')).toContainText('sans rembourser les dons');
      await successor.getByRole('button', { name: 'Dissoudre la guilde' }).click();
      await expect(successor.getByRole('heading', { level: 1 })).toHaveText('Trouver une guilde');
      expect(Number(queryIsolatedSql(project, `SELECT COUNT(*) FROM guild WHERE id=${guildId}`))).toBe(0);
      expect(Number(queryIsolatedSql(project, 'SELECT COUNT(*) FROM guild'))).toBe(1);
    } finally {
      await successorContext.close();
    }
  } finally {
    await memberContext.close();
    await peerContext.close();
  }
});

test('Recrutement : présentation, badge des recruteurs et invitation acceptée sur mobile', async ({ page, browser, baseURL }) => {
  test.setTimeout(120_000);
  const suffix = crypto.randomUUID().slice(0, 8);
  const applicantName = 'Candidat-' + suffix;
  const invitedName = 'Invite-' + suffix;
  const guildName = 'Recrutement-' + suffix;
  const project = process.env.BROWSER_ROUTER;
  const mobile = await browser.newContext({ baseURL, viewport: { width: 390, height: 844 } });
  const guest = await browser.newContext({ baseURL, viewport: { width: 390, height: 844 } });
  try {
    const applicant = await mobile.newPage();
    const invited = await guest.newPage();
    await enterUniverse(page, 'Chef-' + suffix, 'recruit-leader-' + suffix + '@example.test');
    await createGuild(page, guildName, 'R' + suffix.slice(0, 4));
    await enterUniverse(applicant, applicantName, 'recruit-candidate-' + suffix + '@example.test');
    await enterUniverse(invited, invitedName, 'recruit-invite-' + suffix + '@example.test');
    const guildId = Number(queryIsolatedSql(project, `SELECT id FROM guild WHERE name='${guildName}'`));
    const invitedId = Number(queryIsolatedSql(project, `SELECT pu.id FROM player_universe pu JOIN player p ON p.id=pu.player_id WHERE p.username='${invitedName}'`));
    const size = () => queryIsolatedSql(project, `SELECT COUNT(*) FROM guild_member WHERE guild_id=${guildId}`);

    await applicant.goto('/guildes/' + guildId);
    await expect.poll(() => applicant.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390);
    await applicant.getByRole('button', { name: 'Demander à rejoindre', exact: true }).click();
    await expect(applicant.getByRole('button', { name: 'Retirer ma candidature' })).toBeVisible();
    expect(size()).toBe('1');
    await page.goto('/guildes');
    const actionBadge = page.locator('[data-guild-recruitment-count]');
    await expect(actionBadge).toHaveText('1');
    await expect(actionBadge).toHaveCSS('background-color', 'rgb(169, 31, 53)');
    await expect(page.locator('#guild-recruitment-description')).toHaveText('1 candidature de guilde à traiter');
    await page.setViewportSize({ width: 390, height: 844 });
    const more = page.locator('.mobile-bottom-nav button');
    await expect(more.locator('.menu-guild-action-count')).toBeVisible();
    await expect(more.locator('.menu-guild-action-count')).toHaveText('1');
    await expect(more).toHaveAccessibleDescription(/1 candidature de guilde à traiter/);
    await page.goto('/guildes/candidatures');
    await page.getByRole('button', { name: /Accepter la candidature de/ }).click();
    await expect(page.locator('#guild-recruitment')).toHaveCount(0);
    await expect(actionBadge).toBeHidden();
    await expect(more.locator('.menu-guild-action-count')).toBeHidden();
    expect(size()).toBe('2');

    await page.goto('/joueurs/' + invitedId);
    await page.getByRole('button', { name: 'Inviter dans ma guilde', exact: true }).click();
    await expect(page.getByText('Invitation envoyée. Le commandant doit l’accepter.', { exact: true })).toBeVisible();
    expect(size()).toBe('2');
    await invited.goto('/guildes/' + guildId);
    await invited.getByRole('button', { name: 'Accepter l’invitation', exact: true }).click();
    await expect(invited.getByRole('heading', { level: 1 })).toHaveText('Ma guilde');
    expect(size()).toBe('3');
  } finally {
    await mobile.close();
    await guest.close();
  }
});
