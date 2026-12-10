import { test, expect } from './support/isolated-test.mjs';
import AxeBuilder from '@axe-core/playwright';

test('Pages publiques : métadonnées initiales, clavier, contrastes et petits écrans', async ({ page }, testInfo) => {
  for (const path of ['/', '/inscription', '/connexion']) {
    const response = await page.goto(path);
    const html = await response.text();
    expect(html).toContain(path === '/connexion' ? 'name="robots" content="noindex"' : 'property="og:image"');
    await expect(page.locator('link[rel=stylesheet][href*="/public-pages"]')).toHaveCount(1);
    await expect(page.locator('link[rel=stylesheet][href*="/game-pages"], link[rel=stylesheet][href*="/wiki-market-styles"]')).toHaveCount(0);
    await expect(page.locator('main h1')).toHaveCount(1);
    if (path !== '/connexion') {
      await page.keyboard.press('Tab');
      await expect(page.getByRole('link', { name: 'Aller au contenu' })).toBeFocused();
      await page.keyboard.press('Enter');
      await page.keyboard.press('Tab');
      await expect(page.locator('main a, main input').first()).toBeFocused();
      const outline = await page.locator(':focus').evaluate(el => getComputedStyle(el).outlineStyle);
      expect(outline).toBe('solid');
      const image = await page.locator('meta[property="og:image"]').getAttribute('content');
      const result = await page.evaluate(async path => {
        const response = await fetch(path);
        return { ok: response.ok, type: response.headers.get('content-type') };
      }, new URL(image).pathname);
      expect(result.ok).toBeTruthy();
      expect(result.type).toContain('image/');
    }
    for (const width of [1440, 390]) {
      await page.setViewportSize({ width, height: 900 });
      expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
      const results = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21aa']).analyze();
      expect(results.violations).toEqual([]);
      await page.screenshot({ path: testInfo.outputPath(`public-${path.replaceAll('/', '') || 'home'}-${width}.png`), fullPage: true });
    }
  }
});

test('Installation mobile depuis l’accueil public et la connexion', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto('/');
  const help = page.getByText('Installer le jeu sur mobile', { exact: true });
  await help.focus();
  await page.keyboard.press('Enter');
  await expect(page.getByText('Android avec Chrome.')).toBeVisible();
  await expect(page.getByText('iPhone avec Safari.')).toBeVisible();
  await expect(page.getByText('Une connexion Internet est nécessaire pour jouer.')).toBeVisible();
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390);

  await page.getByRole('link', { name: 'Déjà commandant ? Connexion' }).click();
  const client = await page.context().newCDPSession(page);
  const manifest = await client.send('Page.getAppManifest');
  expect(manifest.errors).toEqual([]);
  const { installabilityErrors } = await client.send('Page.getInstallabilityErrors');
  expect(installabilityErrors).toEqual([]);
  const app = JSON.parse(manifest.data);
  expect(app).toMatchObject({ name: 'Genesis Reborn', start_url: '/', id: '/', scope: '/', display: 'standalone' });
  const sizes = await page.evaluate(async ({ icons, manifestUrl }) => {
    const urls = icons.map(icon => new URL(icon.src, manifestUrl));
    urls.push(document.querySelector('link[rel="apple-touch-icon"]').href);
    return Promise.all(urls.map(async url => {
      const image = new Image();
      image.src = url;
      await image.decode();
      return [image.naturalWidth, image.naturalHeight];
    }));
  }, { icons: app.icons, manifestUrl: manifest.url });
  expect(sizes).toEqual(expect.arrayContaining([[192, 192], [512, 512], [180, 180]]));
  await page.goto(new URL(app.start_url, manifest.url).href);
  await expect(page.getByRole('link', { name: 'Créer mon compte' })).toBeVisible();
});
