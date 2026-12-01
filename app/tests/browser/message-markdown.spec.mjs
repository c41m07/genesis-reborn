import { test, expect } from './support/isolated-test.mjs';
import { queryIsolatedSql, runIsolatedSql } from './support/game-fixtures.mjs';
import AxeBuilder from '@axe-core/playwright';

async function register(page) {
    const key = crypto.randomUUID().slice(0, 8);
    const password = crypto.randomUUID() + 'aA1!';
    const email = 'markdown-' + key + '@example.test', name = 'Markdown-' + key;
    await page.goto('/inscription');
    await page.getByLabel('Adresse email').fill(email);await page.getByLabel('Nom de commandant').fill(name);
    await page.getByLabel('Mot de passe (12 caractères minimum)', { exact: true }).fill(password);
    await page.getByLabel('Confirmer le mot de passe').fill(password);
    await page.getByRole('button', { name: 'Créer mon compte' }).click();
    await page.getByLabel('Adresse email').fill(email);await page.getByLabel('Mot de passe', { exact: true }).fill(password);
    await page.getByRole('button', { name: /Connexion/ }).click();
    await page.locator('.universe-card').filter({ has: page.getByRole('heading', { name: /Omega/ }) }).getByRole('button').click();
    await expect(page).toHaveURL(/planetes\/\d+$/);
    const planet = Number(new URL(page.url()).pathname.split('/').pop());
    return { name, member: Number(queryIsolatedSql(process.env.BROWSER_ROUTER, `SELECT owner_id FROM planet WHERE id=${planet}`)) };
}

for (const channel of ['private', 'guild', 'global']) {
    test(`Messagerie ${channel} : Ctrl+Entrée, Markdown sûr, historique et doubles envois`, async ({ page, browser, baseURL }, testInfo) => {
        test.setTimeout(180000);
        const owner = await register(page), context = await browser.newContext({ baseURL });
        try {
            const peer = await register(await context.newPage()), project = process.env.BROWSER_ROUTER;
            if (channel === 'guild') {
                await page.goto('/guildes/creer');
                await page.getByLabel('Nom de votre nouvelle guilde').fill('Markdown Guild ' + crypto.randomUUID().slice(0, 8));
                await page.getByLabel('Tag de la guilde', { exact: true }).fill('MDK');
                await page.getByRole('button', { name: 'Fonder une guilde' }).click();
                const guild = Number(queryIsolatedSql(project, `SELECT id FROM guild WHERE leader_id=${owner.member}`));
                runIsolatedSql(project, `INSERT INTO guild_member (guild_id,player_universe_id) VALUES (${guild},${peer.member})`);
            }
            const guildSql = channel === 'guild' ? `(SELECT id FROM guild WHERE leader_id=${owner.member})` : 'NULL';
            const recipientSql = channel === 'private' ? peer.member : 'NULL';
            runIsolatedSql(project, `INSERT INTO social_message (sender_id,recipient_id,guild_id,content,content_format,created_at) VALUES (${owner.member},${recipientSql},${guildSql},'**Ancien**  texte\nsuite','plain',UTC_TIMESTAMP())`);
            if (channel === 'private') {
                // De nombreux anciens contacts reproduisent la liste longue du retour joueur.
                const latest = Number(queryIsolatedSql(project, 'SELECT MAX(id) FROM player_universe'));
                const universe = Number(queryIsolatedSql(project, 'SELECT universe_id FROM player_universe WHERE id=' + owner.member));
                runIsolatedSql(project, 'INSERT INTO player_universe (universe_id,joined_at,catalog_unlocks) VALUES ' +
                    Array.from({ length: 12 }, () => `(${universe},UTC_TIMESTAMP(),'{}')`).join(','));
                runIsolatedSql(project, `INSERT INTO social_message (sender_id,recipient_id,content,content_format,created_at)
                    SELECT id,${owner.member},'Conversation témoin','plain',UTC_TIMESTAMP() FROM player_universe
                    WHERE id>${latest} AND universe_id=${universe}`);
            }
            const url = channel === 'private' ? '/messages?with=' + peer.member : '/messages?channel=' + channel;
            await page.goto(url);
            const form = page.locator('.message-compose'), textarea = form.locator('textarea'), button = form.getByRole('button', { name: 'Envoyer' });
            await expect(page.locator('.message-plain')).toHaveCSS('white-space', 'pre-wrap');
            expect(await page.locator('.message-plain').textContent()).toContain('**Ancien**  texte\nsuite');
            await expect(page.locator('.message-content strong')).toHaveCount(0);
            let posts = 0;
            await page.route('**/messages**', async route => {
                if (route.request().method() === 'POST') posts++;
                await route.continue();
            });
            await textarea.press('Control+Enter');expect(posts).toBe(0);await expect(button).toBeEnabled();
            await textarea.fill('**Bonjour**');await textarea.press('Enter');
            await textarea.press('Enter');await textarea.type('- liste\n\n> citation\n\n`code`\n\n[site](https://example.test) [interdit](javascript:alert%281%29)\n\n<script>window.messageXss=true</script> ![pixel](https://example.test/pixel.png)');
            expect(await textarea.inputValue()).toContain('**Bonjour**\n\n- liste');
            await textarea.evaluate(element => {
                element.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', ctrlKey: true, isComposing: true, bubbles: true }));
                element.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', ctrlKey: true, repeat: true, bubbles: true }));
            });
            expect(posts).toBe(0);
            await textarea.press('Control+Enter');
            await expect(page.locator('.message-content strong')).toHaveText('Bonjour');
            // Le HTML peut être visible avant le branchement du contrôleur sur la nouvelle page.
            await page.waitForLoadState('load');
            expect(posts).toBe(1);
            await page.locator('.message-compose textarea').fill('Envoi unique');
            const duringSubmission = await page.locator('.message-compose').evaluate(element => {
                const textarea = element.querySelector('textarea'), button = element.querySelector('button[type=submit]');
                textarea.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', ctrlKey: true, bubbles: true }));
                const state = { disabled: button.disabled, busy: element.getAttribute('aria-busy') };
                textarea.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', ctrlKey: true, bubbles: true }));
                button.click();
                element.requestSubmit(button);
                return state;
            });
            expect(duringSubmission).toEqual({ disabled: true, busy: 'true' });
            await expect(page.locator('.message-content').filter({ hasText: 'Envoi unique' })).toHaveCount(1);
            expect(posts).toBe(2);
            expect(Number(queryIsolatedSql(project, 'SELECT COUNT(*) FROM social_message WHERE sender_id=' + owner.member))).toBe(3);
            for (const selector of ['ul', 'blockquote', 'code']) await expect(page.locator('.message-content ' + selector)).toHaveCount(1);
            await expect(page.locator('.message-content a[href]')).toHaveCount(1);
            await expect(page.locator('.message-content a[href]')).toHaveAttribute('href', 'https://example.test');
            await expect(page.locator('.message-content :is(script,img,svg,iframe)')).toHaveCount(0);
            expect(await page.evaluate(() => window.messageXss)).toBeUndefined();
            for (const [label, input, expected] of [
                ['Gras', 'Texte', '**Texte**'], ['Italique', 'Texte', '*Texte*'],
                ['Citation', 'un\ndeux', '> un\n> deux'], ['Liste', 'un\ndeux', '- un\n- deux'],
                ['Code', 'Max', '`Max`'], ['Lien', 'Guide', '[Guide](https://)'],
            ]) {
                await textarea.fill(input);
                await textarea.evaluate(field => field.select());
                await form.getByRole('button', {name:label, exact:true}).click();
                await expect(textarea).toHaveValue(expected);
            }
            await textarea.fill('');
            await page.locator('.message-composer').screenshot({path:testInfo.outputPath('redaction-' + channel + '.png')});
            const imageFile = { name: 'capture.png', mimeType: 'image/png', buffer: await form.screenshot() };
            if (channel === 'guild') {
                await textarea.evaluate((field, encoded) => {
                    const bytes = Uint8Array.from(atob(encoded), c => c.charCodeAt(0));
                    const data = new DataTransfer();
                    data.items.add(new File([bytes], 'capture.png', {type:'image/png'}));
                    field.dispatchEvent(new ClipboardEvent('paste', {clipboardData:data, bubbles:true, cancelable:true}));
                }, imageFile.buffer.toString('base64'));
            } else {
                await form.locator('input[type=file]').setInputFiles(imageFile);
            }
            await expect(form.getByAltText('Aperçu de l’image à envoyer')).toBeVisible();
            await button.click();
            const thumbnail = page.locator('.message-content .message-image img');
            await expect(thumbnail).toBeVisible();
            expect(await thumbnail.evaluate(async image => { await image.decode(); return image.naturalWidth; })).toBeGreaterThan(0);
            const received = await context.pages()[0].evaluate(async path => {
                const response = await fetch(path);
                return {status: response.status, type: response.headers.get('Content-Type'), cache: response.headers.get('Cache-Control')};
            }, await thumbnail.getAttribute('src'));
            expect(received).toMatchObject({status:200, type:'image/webp'});
            expect(received.cache).toContain('no-store');
            for (const theme of ['dark', 'light']) {
                await page.goto('/profil/preferences');await page.getByLabel('Thème de l’interface').selectOption(theme);
                await page.getByRole('button', { name: 'Enregistrer les paramètres' }).click();await page.goto(url);
                for (const width of [320, 390, 768, 1440, 1920]) {
                    await page.setViewportSize({ width, height: width === 1920 ? 1080 : 900 });
                    await page.locator('.message-pane').scrollIntoViewIfNeeded();
                    await page.evaluate(() => document.fonts.ready.then(() => undefined));
                    const icons = form.locator('.message-tools .icon');
                    await expect(icons).toHaveCount(7);
                    await expect.poll(() => icons.evaluateAll(elements => elements.every(icon =>
                        icon.getBoundingClientRect().width > 0 && icon.getBBox().width > 0
                    ))).toBe(true);
                    // Au redimensionnement mobile, le fil peut encore faire défiler la page.
                    // Mesurer les trois éléments dans le même repère, au cours d'une seule lecture.
                    await expect.poll(() => page.evaluate(() => {
                        const pane = document.querySelector('.message-pane')?.getBoundingClientRect();
                        const thread = document.querySelector('.message-thread')?.getBoundingClientRect();
                        const composer = document.querySelector('.message-composer')?.getBoundingClientRect();
                        const fitsViewport = document.documentElement.scrollWidth <= innerWidth;
                        if (!pane?.height || !thread?.height || !composer?.height) return { ready: false, fitsViewport };
                        const gapFromThread = composer.top - thread.bottom;
                        const gapToPaneBottom = Math.abs(pane.bottom - composer.bottom);
                        return {
                            ready: true, fitsViewport, width: innerWidth, scrollY,
                            gapFromThread, gapToPaneBottom,
                            composerBelowThread: gapFromThread >= -1,
                            composerAtBottom: gapToPaneBottom <= 2,
                        };
                    }), { message: `Disposition du canal ${channel}, ${theme}, ${width} px` }).toMatchObject({
                        ready: true, width, fitsViewport: true, composerBelowThread: true, composerAtBottom: true,
                    });
                    if (channel === 'guild' && width === 390) {
                        await form.screenshot({path: testInfo.outputPath(`redaction-guilde-mobile-${theme}.png`)});
                    }
                    if (channel === 'private') {
                        await expect(page.locator('.inbox-item')).toHaveCount(14);
                        const picker = page.locator('.inbox-picker');
                        const summary = picker.locator('summary');
                        if (width <= 600) {
                            await expect(picker).not.toHaveAttribute('open', '');
                            await summary.focus();
                            await page.keyboard.press('Enter');
                            await expect(picker).toHaveAttribute('open', '');
                        }
                        expect(await page.locator('.inbox-sidebar').evaluate(sidebar => sidebar.scrollHeight > sidebar.clientHeight)).toBe(true);
                        if (width <= 600) {
                            await page.locator('.inbox-item').first().focus();
                            await page.keyboard.press('Escape');
                            await expect(picker).not.toHaveAttribute('open', '');
                            await expect(summary).toBeFocused();
                        }
                    }
                    if (width === 1920) {
                        // Même taille CSS que S12/S13/S14, sans agrandissement de la capture.
                        expect(await page.evaluate(() => innerHeight)).toBe(1080);
                        await page.evaluate(() => window.scrollTo(0, 0));
                        await page.screenshot({ path: testInfo.outputPath(`social-${channel}-${theme}-1920x1080.png`), animations: 'disabled' });
                    }
                    if (width === 320 || width === 1440) {
                        expect((await new AxeBuilder({ page }).include('main').analyze()).violations).toEqual([]);
                        if (channel === 'private') {
                            const bold = form.getByRole('button', { name: 'Gras', exact: true });
                            await textarea.fill('essai');
                            await textarea.evaluate(field => field.select());
                            await bold.focus();
                            await page.keyboard.press('Enter');
                            await expect(textarea).toHaveValue('**essai**');
                            await expect(textarea).toBeFocused();
                            await textarea.fill('');
                            await page.evaluate(() => document.activeElement?.blur());
                            await expect.poll(() => page.evaluate(async () => {
                                const nextFrame = () => new Promise(resolve => requestAnimationFrame(resolve));
                                await nextFrame();
                                await nextFrame();
                                if (window.scrollY !== 0) window.scrollTo({ top: 0, behavior: 'instant' });
                                await nextFrame();
                                const first = window.scrollY;
                                await nextFrame();
                                return [first, window.scrollY];
                            }), { message: `Cadrage de la capture messagerie : ${theme}, ${width} px` }).toEqual([0, 0]);
                            await page.screenshot({ path: testInfo.outputPath(`messages-${theme}-${width}.png`), fullPage: true, animations: 'disabled' });
                        }
                    }
                }
            }
        } finally { await context.close(); }
    });
}

test('Messagerie : bouton fonctionnel sans JavaScript et Markdown côté serveur', async ({ page, browser, baseURL }) => {
    await register(page);
    const context = await browser.newContext({ baseURL, javaScriptEnabled: false, storageState: await page.context().storageState() });
    try {
        const noJs = await context.newPage();await noJs.goto('/messages?channel=global');
        await noJs.locator('.message-compose textarea').fill('Sans JavaScript\n**Envoyé**');
        await noJs.getByRole('button', { name: 'Envoyer' }).click();
        await expect(noJs.locator('.message-content strong')).toHaveText('Envoyé');
        await expect(noJs.locator('.message-content br')).toHaveCount(1);
        await noJs.getByLabel('Joindre une image').setInputFiles({
            name: 'capture.png', mimeType:'image/png', buffer: await noJs.locator('.message-compose').screenshot(),
        });
        await noJs.getByRole('button', {name:'Envoyer'}).click();
        await expect(noJs.locator('.message-image img')).toBeVisible();
    } finally { await context.close(); }
});
