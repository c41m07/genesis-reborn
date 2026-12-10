import { test, expect } from './support/isolated-test.mjs';

test('Le catalogue affiche les gains par niveau, consommations et tourelles spécialisées', async ({ page }) => {
  test.setTimeout(180000);
  const id=crypto.randomUUID().slice(0,8),email='catalogue-'+id+'@example.test',password='Browser-test-2026!';
  await page.goto('/inscription');
  await page.getByLabel('Adresse email').fill(email);
  await page.getByLabel('Nom de commandant').fill('Catalog-'+id);
  await page.getByLabel('Mot de passe (12 caractères minimum)',{exact:true}).fill(password);
  await page.getByLabel('Confirmer le mot de passe').fill(password);
  await page.getByRole('button',{name:'Créer mon compte'}).click();
  await expect(page).toHaveURL(/connexion/);
  await page.getByLabel('Adresse email').fill(email);
  await page.getByLabel('Mot de passe',{exact:true}).fill(password);
  await page.getByRole('button',{name:/Connexion/}).click();
  await page.locator('article.universe-card').filter({has:page.getByRole('heading',{name:/Turbo/})}).getByRole('button').click();
  await expect(page).toHaveURL(/planetes\/\d+$/);
  const planetPath=new URL(page.url()).pathname;
  await page.goto('/profil/preferences');
  await page.getByLabel('Afficher les bâtiments, technologies, vaisseaux et défenses verrouillés').check();
  await page.getByRole('button',{name:'Enregistrer les paramètres'}).click();

  await page.setViewportSize({width:1440,height:1000});
  await page.goto(planetPath+'?section=buildings');
  const compact=page.getByRole('switch',{name:'Vue condensée'});
  await expect(page.locator('.catalog-section-title [role="switch"]')).toHaveText(['Vue condensée',/Afficher les éléments verrouillés/]);
  const art = page.locator('#item-mine_metal-basic .catalog-card-art');
  const cardArtWidth = (await art.boundingBox()).width;
  await compact.focus();
  await page.keyboard.press('Space');
  await expect(compact).toHaveAttribute('aria-checked','true');
  await expect(art).toBeVisible();
  expect((await art.boundingBox()).width).toBeLessThan(cardArtWidth);
  await page.reload();
  await expect(compact).toHaveAttribute('aria-checked','true');
  await compact.click();
  const metalBenefits=page.locator('#item-mine_metal-basic .card-benefits');
  await expect(metalBenefits).not.toHaveAttribute('open');
  await expect(metalBenefits.locator('.card-benefits-content')).toBeHidden();
  await metalBenefits.locator('summary').press('Enter');
  await expect(metalBenefits.locator('.card-benefits-content')).toBeVisible();
  await expect(metalBenefits).toContainText('Consommation électrique');
  await expect(metalBenefits.locator('.card-benefit-consumption')).toContainText(/−\d[\d ,]* \/ h/);
  await expect(metalBenefits.locator('.card-benefit-consumption strong')).toHaveCSS('color','rgb(240, 139, 139)');
  await expect(page.locator('#item-mine_metal-basic .costs [title^="Antimatière :"]')).toHaveCount(0);
  await metalBenefits.locator('summary').click();
  const antimatterBenefits=page.locator('#item-mine_antimatter-basic .card-benefits');
  await expect(antimatterBenefits).not.toHaveAttribute('open');
  await antimatterBenefits.locator('summary').click();
  await expect(antimatterBenefits.locator('.card-benefits-content')).toBeVisible();
  await expect(antimatterBenefits).toContainText('Consommation d’hydrogène');
  for(const slug of ['lab','shipyard','fortress'])await expect(page.locator('#item-'+slug+'-basic .card-benefits')).toContainText(/[+]\d+(?:,\d+)? %/);

  await page.goto(planetPath+'?section=technologies');
  await expect(page.locator('.building-rank')).toHaveCount(57);
  const condensedLabels = {
    'engineering_foundations-basic': ['Durée réduite : bâtiments'],
    'nanomaterial_synthesis-basic': ['Coût réduit : bâtiments'],
    'naval_engineering-basic': ['Coût réduit : vaisseaux'],
    'cryogenic_reserves-superior': ['Réservoir d’hydrogène', 'Économie de carburant'],
  };
  for (const [rank, expected] of Object.entries(condensedLabels)) {
    await page.locator('#building-tab-'+rank).click();
    const labels = page.locator('#item-'+rank+' [data-catalogue-main-gain] .core-catalogue-gain-label');
    await expect(labels).toHaveText(expected);
    for (const label of await labels.all()) {
      expect(await label.evaluate(node => {
        const text = document.createRange();
        text.selectNodeContents(node);
        return text.getClientRects().length;
      })).toBe(1);
    }
  }
  await expect(page.locator('#item-cryogenic_reserves-superior .core-catalogue-gain-label').last()).toHaveAttribute('title', /hors orbite/);
  const researchBenefits=page.locator('#item-engineering_foundations-basic .card-benefits');
  await expect(researchBenefits).not.toHaveAttribute('open');
  await researchBenefits.locator('summary').press('Space');
  await expect(researchBenefits.locator('.card-benefits-content')).toBeVisible();
  await expect(page.locator('#item-engineering_foundations-basic .card-benefits')).toContainText('Réduction du temps de construction des bâtiments');
  await expect(page.locator('#item-nanomaterial_synthesis-basic .card-benefits')).toContainText('Réduction du coût de construction des bâtiments');
  await expect(page.locator('#item-naval_engineering-basic .card-benefits')).toContainText('Réduction du coût de construction des vaisseaux');
  const levelOneEffects={engineering_foundations:'+0,56 %',naval_engineering:'+0,32 %',automated_defense_repair:'+1,6 %',nanomaterial_synthesis:'+0,32 %',vector_propulsion:'+0,2 %',weapon_calibration:'+0,12 %',target_acquisition:'+0,12 %',structural_armor:'+0,2 %',shield_harmonics:'+0,2 %',evasive_navigation:'+0,16 %',signature_reduction:'−0,2 %',rapid_fire_cycle:'+0,4 %',cryogenic_reserves:'+0,6 %',modular_cargo_bays:'+0,2 %',weapons_engineering:'+0,2 %'};
  for(const [slug,expected] of Object.entries(levelOneEffects))await expect(page.locator('#item-'+slug+'-basic .card-benefits')).toContainText(expected);

  await page.goto(planetPath+'?section=ships');
  const shipBenefits=page.locator('#item-fighter-basic .card-benefits');
  await expect(shipBenefits).not.toHaveAttribute('open');
  await expect(shipBenefits.locator('.card-benefits-content')).toBeHidden();
  await shipBenefits.locator('summary').click();
  await expect(shipBenefits.locator('.card-benefits-content')).toBeVisible();
  await page.goto(planetPath+'?section=defenses');
  const groups={ground_turret_anti_light:['anti-léger','intercepteur, chasseur, chasseur lourd, chasseur furtif'],ground_turret_anti_escort:['anti-escorteur','corvette, frégate, destroyer'],ground_turret_anti_heavy:['anti-lourd','croiseur, cuirassé'],ground_turret_anti_capital:['anti-capital','vaisseau capital']};
  await expect(page.locator('.building-rank')).toHaveCount(12);
  for(const [slug,[label,targets]] of Object.entries(groups)){
    const card=page.locator('.building-rank[id^="item-'+slug+'-"]').first();
    await expect(card).toBeVisible();
    await expect(card.locator('.catalog-card-heading > h3')).toHaveText('Canon laser '+label);
    await expect(card.locator('.catalog-level')).toContainText('Bonus contre : '+targets);
    await card.locator('.catalog-info-trigger').click();
    await expect(card.locator('dialog')).toContainText('Défense fixe spécialisée contre '+targets);
    await expect(card.locator('dialog')).toContainText('Elle peut aussi tirer sur d’autres cibles.');
    await page.keyboard.press('Escape');
    const benefits=card.locator('.card-benefits');
    await expect(benefits).not.toHaveAttribute('open');
    await benefits.locator('summary').click();
    await expect(benefits.locator('.card-benefits-content')).toBeVisible();
    await expect(benefits).toContainText('Structure maximale');
    await expect(benefits).toContainText('Bouclier maximal');
    await expect(benefits).toContainText('Suivi de cible');
    await expect(benefits).toContainText('Taux actuel de reconstruction');
    await benefits.locator('summary').click();
    await expect(benefits).not.toHaveAttribute('open');
  }
  await expect.poll(()=>page.evaluate(()=>document.documentElement.scrollWidth)).toBeLessThanOrEqual(1440);
  await page.setViewportSize({width:390,height:844});
  await page.reload();
  await expect.poll(()=>page.evaluate(()=>document.documentElement.scrollWidth)).toBeLessThanOrEqual(390);
});
