import { test, expect } from './support/isolated-test.mjs';
import { prepareOwnedColony, queryIsolatedSql, runIsolatedSql } from './support/game-fixtures.mjs';
import { readdirSync } from 'node:fs';
import AxeBuilder from '@axe-core/playwright';

async function enter(page, { starter = false } = {}) {
    const suffix = crypto.randomUUID().slice(0, 8);
    const email = `catalog-workspace-${suffix}@example.test`;
    const password = crypto.randomUUID() + 'aA1!';
    await page.goto('/inscription');
    await page.getByLabel('Adresse email').fill(email);
    await page.getByLabel('Nom de commandant').fill('Catalogue-' + suffix);
    await page.getByLabel('Mot de passe (12 caractères minimum)', { exact: true }).fill(password);
    await page.getByLabel('Confirmer le mot de passe').fill(password);
    await page.getByRole('button', { name: 'Créer mon compte' }).click();
    await page.getByLabel('Adresse email').fill(email);
    await page.getByLabel('Mot de passe', { exact: true }).fill(password);
    await page.getByRole('button', { name: /Connexion/ }).click();
    await page.locator('.universe-card').filter({ has: page.getByRole('heading', { name: /Omega/ }) }).getByRole('button').click();
    await expect(page).toHaveURL(/planetes\/\d+$/);
    const path = new URL(page.url()).pathname;
    const planet = Number(path.split('/').pop());
    const project = process.env.BROWSER_ROUTER;
    const member = Number(queryIsolatedSql(project, `SELECT owner_id FROM planet WHERE id=${planet}`));
    if (starter) return { email, planet, member, project, path };
    prepareOwnedColony(project, email, { stock: 100000000, showLockedItems: true });
    // Ces niveaux synthétiques ne sont écrits que dans la base jetable du parcours.
    for (const [group, table, owner] of [['buildings', 'planet_building', `planet_id`], ['technologies', 'player_technology', `player_universe_id`]]) {
        const names = readdirSync(new URL(`../../config/game/${group}/`, import.meta.url)).map(name => name.replace('.yaml', ''));
        // La navigation a un seul rang et n’est pas activée dans cette recette générale.
        const ranked = names.filter(slug => group !== 'technologies' || slug !== 'intergalactic_navigation');
        const values = ranked.flatMap(slug => ['basic', 'intermediate', 'superior'].map(tier => `(${group === 'buildings' ? planet : member},'${slug}','${tier}',25)`));
        runIsolatedSql(project, `INSERT INTO ${table}(${owner},slug,tier,level) VALUES ${values.join(',')} ON DUPLICATE KEY UPDATE level=VALUES(level)`);
    }
    runIsolatedSql(project, `UPDATE planet_building SET level=5 WHERE planet_id=${planet} AND slug='mine_metal' AND tier='intermediate'`);
    runIsolatedSql(project, `UPDATE player_technology SET level=5 WHERE player_universe_id=${member} AND slug='engineering_foundations' AND tier='superior'`);
    return { email, planet, member, project, path };
}

test('Sur téléphone, le premier nom et son coût restent au-dessus de la navigation', async ({page}, info) => {
    const user = await enter(page, {starter: true});
    await page.setViewportSize({width: 390, height: 900});
    for (const section of ['buildings', 'technologies', 'ships', 'defenses']) {
        await page.goto(user.path + '?section=' + section + '&showLockedItems=1');
        const panel = page.locator('.building-catalog-ready');
        await expect(panel).toBeVisible();
        const card = panel.locator('.building-card:visible').first();
        const name = card.getByRole('heading', {level: 3});
        const price = card.locator('.building-costs > span:visible').first();
        const nav = page.getByRole('navigation', {name: 'Navigation mobile'});
        await page.evaluate(() => document.fonts.ready);
        for (const item of [name, price]) {
            const box = await item.boundingBox();
            expect(box.y, section).toBeGreaterThanOrEqual(0);
            expect(box.y + box.height, section).toBeLessThanOrEqual((await nav.boundingBox()).y);
        }
        await page.screenshot({path: info.outputPath(section + '-390.png'), animations: 'disabled'});
        const settings = panel.locator('.catalog-preferences > summary');
        await settings.press('Enter');
        await expect(panel.getByRole('switch', {name: 'Afficher les éléments verrouillés'})).toHaveAttribute('aria-checked', 'true');
        await expect(panel.getByRole('switch', {name: 'Vue condensée'})).toHaveAttribute('aria-checked', 'false');
        await settings.press('Enter');
    }
});

async function capture(page, info, name, width) {
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
    await page.locator('.catalog-card-art img:visible').evaluateAll(images => Promise.all(images.map(image => {
        image.loading = 'eager';
        return image.decode().catch(() => {});
    })));
    await page.screenshot({ path: info.outputPath(`jeu-L7B-${name}-${width}.png`), fullPage: true, animations: 'disabled' });
}

test('L7B : quatre cartes, vraies lignes et cinq coûts lisibles sur quatre formats', async ({ page }, info) => {
    test.setTimeout(240000);
    const user = await enter(page);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    for (const width of [1440, 768, 390, 320]) {
        await page.setViewportSize({ width, height: 1000 });
        for (const group of ['buildings', 'technologies', 'ships', 'defenses']) {
            await page.goto(`${user.path}?section=${group}`);
            await expect(page.locator('.building-catalog-ready')).toBeVisible();
            if (group === 'buildings') {
                const gain = page.locator('#item-mine_metal-basic [data-catalogue-main-gain]');
                await expect(gain.locator('.core-catalogue-gain-label')).toHaveText(['Production nominale', 'Électricité consommée']);
            }
            if (group === 'defenses') {
                const attack = page.locator('#item-ground_turret_anti_light-basic [data-catalogue-main-gain]');
                await expect(attack).toContainText('Attaque moyenne');
                await expect(attack.locator('strong')).toContainText('135 par round');
            }
            if (width <= 600) await page.locator('.catalog-preferences > summary').press('Enter');
            const compact = page.getByRole('switch', { name: 'Vue condensée' });
            if (await compact.getAttribute('aria-checked') === 'true') await compact.click();
            const cards = page.locator('.building-card:visible');
            // Le jeu de données a terminé toutes les recherches basiques. Ce rang propose encore un niveau à payer.
            if (group === 'technologies') await page.locator('#building-tab-engineering_foundations-superior').click();
            const tile = cards.locator('.building-costs > [data-resource]:visible').first();
            await expect(tile).toHaveAccessibleName(await tile.getAttribute('title'));
            await expect(tile).toHaveText(await tile.locator('[data-cost-amount]').textContent());
            await expect(tile.locator('.icon')).toBeVisible();
            if (width === 1440) {
                const boxes = await cards.evaluateAll(nodes => nodes.slice(0, 4).map(n => n.getBoundingClientRect().top));
                expect(new Set(boxes).size).toBe(1);
            }
            if (width !== 320) await capture(page, info, group + '-cartes', width);
            await compact.click();
            const first = cards.first(), second = cards.nth(1);
            expect((await second.boundingBox()).y).toBeGreaterThanOrEqual((await first.boundingBox()).y + (await first.boundingBox()).height);
            await expect(first.locator('.building-rank:not([hidden]) .catalog-card-art')).toBeVisible();
            if (group === 'ships' || group === 'defenses') {
                const panel = first.getByRole('tabpanel');
                const details = panel.locator('.core-unit-details');
                await expect(details.locator('summary')).toHaveText('Détails');
                await details.locator('summary').press('Enter');
                await expect(details.locator('[data-construction-quantity-target="points"]')).toBeVisible();
                await expect(details).not.toContainText(/prix unitaire/i);
                const splitLabels = await details.locator('.card-benefits-content > div > span:visible').evaluateAll(labels =>
                    labels.filter(label => {
                        const range = document.createRange();
                        range.selectNodeContents(label);
                        return range.getClientRects().length > 1 || label.scrollWidth > label.clientWidth;
                    }).map(label => label.textContent.trim())
                );
                expect(splitLabels).toEqual([]);
                await details.locator('summary').press('Enter');
                await panel.getByRole('button', {name: /^Informations sur/}).press('Enter');
                const dialog = page.getByRole('dialog');
                await expect(dialog.getByRole('heading', {name: 'Durée de construction'})).toBeVisible();
                await expect(dialog.getByRole('heading', {name: 'Coût pour une unité de ce rang'})).toBeVisible();
                await expect(dialog.locator('.catalog-info-costs > li').first()).toBeVisible();
                await page.keyboard.press('Escape');
                const heading = panel.locator('.catalogue-card-identity');
                const field = heading.getByRole('spinbutton', { name: 'Quantité' });
                await field.click();
                await expect(field).toBeFocused();
                const maximum = heading.getByRole('button', { name: /^Max/ });
                if (width === 390) {
                    await maximum.click();
                    await expect.poll(async () => Number(await field.inputValue())).toBeGreaterThan(1);
                    await expect(heading.locator('.quantity-status')).toBeEmpty();
                } else {
                    await maximum.click({ trial: true });
                }
            }
            const priceErrors = await page.locator('.building-rank:not([hidden]) .building-costs').evaluateAll(strips => strips.flatMap(strip => {
                const cells = [...strip.children].filter(cell => !cell.hidden);
                const boxes = cells.map(cell => cell.getBoundingClientRect());
                const overlap = boxes.some((box, index) => boxes.slice(index + 1).some(other =>
                    box.left < other.right && other.left < box.right && box.top < other.bottom && other.top < box.bottom
                ));
                const clipped = cells.some(cell => cell.scrollWidth > cell.clientWidth + 1);
                return cells.length > 5 || overlap || clipped ? [strip.closest('.building-rank').id] : [];
            }));
            expect(priceErrors).toEqual([]);
            const barOrder = await page.locator('.resource-summary [data-compact-resource]')
                .evaluateAll(cells => cells.map(cell => cell.dataset.compactResource));
            expect(barOrder).toEqual(['metal', 'nano', 'hydrogen', 'antimatter', 'electricity']);
            const cardOrders = await cards.locator('.building-costs')
                .evaluateAll(strips => strips.map(strip => [...strip.children].map(cell => cell.dataset.resource)));
            expect(cardOrders.length).toBeGreaterThan(0);
            for (const order of cardOrders) {
                expect(order).toEqual(barOrder.filter(resource => order.includes(resource)));
            }
            const clippedGains = await cards.locator('[data-catalogue-main-gain] .core-catalogue-gain-row:visible').evaluateAll(rows => rows.flatMap(row => {
                const label = row.querySelector('.core-catalogue-gain-label');
                const value = row.querySelector('strong');
                if (!label || !value) return [];
                const bounds = row.getBoundingClientRect();
                const l = label.getBoundingClientRect();
                const v = value.getBoundingClientRect();
                const overlapped = l.right > v.left + 1 && l.left < v.right - 1 && l.bottom > v.top + 1 && l.top < v.bottom - 1;
                return row.scrollWidth > row.clientWidth + 1 || l.right > bounds.right + 1 || v.right > bounds.right + 1 || overlapped
                    ? [label.textContent.trim()] : [];
            }));
            expect(clippedGains, group + ' ' + width).toEqual([]);
            if (width !== 320) await capture(page, info, group + '-lignes', width);
            if (width === 390 && group === 'buildings') {
                expect((await new AxeBuilder({ page }).include('.catalog-workspace').include('.catalog-operations-rail').analyze()).violations).toEqual([]);
            }
        }
    }
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto(`${user.path}?section=technologies`);
    await page.locator('#building-tab-engineering_foundations-superior').click();
    await page.reload();
    await expect(page.locator('#item-engineering_foundations-superior')).toBeVisible();
    await page.locator('.catalog-preferences > summary').press('Enter');
    await expect(page.getByRole('switch', { name: 'Vue condensée' })).toHaveAttribute('aria-checked', 'true');
    runIsolatedSql(user.project, `UPDATE player SET preferences=JSON_SET(preferences,'$.theme','light') WHERE email='${user.email}'`);
    await page.reload();
    await capture(page, info, 'recherche-superieure-clair', 390);
    expect((await new AxeBuilder({ page }).include('.catalog-workspace').include('.catalog-operations-rail').analyze()).violations).toEqual([]);
    expect(errors).toEqual([]);
});

test('L7B : manques multiples, devis de lot et suivi dépliable conservés après actualisation', async ({ page }, info) => {
    test.setTimeout(180000);
    const user = await enter(page);
    await page.setViewportSize({ width: 1440, height: 1000 });
    await page.goto(`${user.path}?section=ships`);
    const ship = page.locator('#item-fighter-basic');
    await expect(ship.locator('[data-catalogue-main-gain]')).toContainText('Attaque moyenne');
    await expect(ship.locator('[data-catalogue-main-gain] strong')).toContainText('par round');
    await expect(ship.getByRole('button', { name: 'Construire : Chasseur de patrouille × 1', exact: true })).toBeVisible();
    await ship.getByLabel('Quantité', { exact: true }).fill('5');
    const previewResponse = page.waitForResponse(response => response.url().includes('/construction-maximum'));
    await ship.getByLabel('Quantité', { exact: true }).press('Tab');
    const preview = await (await previewResponse).json();
    await expect(ship.locator('[data-construction-quantity-target=costHeading]')).toHaveText('Coût du lot × 5');
    await ship.locator('.core-unit-details summary').click();
    await expect(ship.locator('.core-unit-details')).not.toContainText(/prix unitaire/i);
    await expect(ship.locator('.card-benefits [data-construction-quantity-target="points"]')).toBeVisible();
    await ship.locator('.core-unit-details summary').click();
    for (const [resource, amount] of Object.entries(preview.costs).filter(([,amount]) => amount > 0)) {
        const title = await ship.locator(`.building-costs>[data-resource=${resource}]`).getAttribute('title');
        expect(Number(title.split(' : ')[1].replace(/\s/g, ''))).toBe(amount);
    }
    await page.evaluate(() => window.dispatchEvent(new Event('genesis:refresh')));
    await expect(ship.getByLabel('Quantité', { exact: true })).toHaveValue('5');
    await expect(ship.locator('.card-benefits [data-construction-quantity-target="points"]')).toHaveText('150');
    await capture(page, info, 'lot-cinq-unites', 1440);
    await ship.getByRole('button', { name: 'Construire : Chasseur de patrouille × 5', exact: true }).click();
    const queue = page.locator('[data-catalog-disclosure=queue-shipyard]');
    await expect(queue).toHaveAttribute('data-queue-occupied', 'true');
    await expect(queue.locator(':scope>summary')).toContainText('1 en cours');
    const queuedAction = ship.getByRole('button', { name: 'Ajouter : Chasseur de patrouille × 1', exact: true });
    await expect(queuedAction).toBeVisible();
    await expect(queuedAction.locator('.catalog-action-label > span').first()).toHaveCSS('white-space', 'nowrap');
    await queue.locator(':scope>summary').click();
    await expect(queue.locator('.queue-detail-list')).toContainText('× 5');
    await expect(queue.getByRole('link', { name: /Préparer l’annulation/ })).toBeVisible();
    await page.evaluate(() => document.activeElement?.blur());
    const liveResponse = page.waitForResponse(response => response.request().headers()['x-genesis-live'] === '1');
    await page.evaluate(() => window.dispatchEvent(new Event('genesis:refresh')));
    await liveResponse;
    await expect(queue).toHaveAttribute('open', '');
    await capture(page, info, 'file-complete', 1440);
    await queue.getByRole('link', { name: /Préparer l’annulation/ }).click();
    await expect(page.getByRole('heading', { name: 'Vérifier l’annulation' })).toBeVisible();
    await expect(page.locator('.sensitive-actions')).toContainText('25 %');
    await page.getByRole('link', { name: 'Conserver les commandes' }).click();
    await page.locator('[data-catalog-disclosure=flights]>summary').click();
    await expect(page.locator('[data-catalog-disclosure=flights]')).toHaveAttribute('open', '');
    await page.keyboard.press('Escape');
    await expect(page.locator('[data-catalog-disclosure=flights]')).not.toHaveAttribute('open');
    await expect(page.locator('[data-catalog-disclosure=flights]>summary')).toBeFocused();

    runIsolatedSql(user.project, `UPDATE planet_resource SET current_stock=0,last_updated_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 HOUR) WHERE planet_id=${user.planet}`);
    await page.goto(`${user.path}?section=technologies#item-engineering_foundations-superior`);
    const civilAction = page.locator('#item-engineering_foundations-superior .catalog-build-action');
    await expect(civilAction).toBeDisabled();
    await expect(civilAction.locator('.catalog-missing-resource')).toHaveCount(3);
    await expect(civilAction).not.toContainText(/Antimatière|Hydrogène/);

    // La recette de colonisation supérieure demande toujours quatre matériaux et l’électricité.
    runIsolatedSql(user.project, `UPDATE player_technology SET level=5 WHERE player_universe_id=${user.member} AND slug='colonial_expansion' AND tier='superior'`);
    // Un changement de fragment ne recharge pas la page après la préparation SQL.
    await page.reload();
    await page.goto(`${user.path}?section=technologies#item-colonial_expansion-superior`);
    const research = page.locator('#item-colonial_expansion-superior');
    const action = research.locator('.catalog-build-action');
    await expect(action).toBeDisabled();
    await expect(action).toContainText('Il manque :');
    await expect(action.locator('.catalog-missing-resource')).toHaveCount(5);
    expect(await action.locator('.catalog-missing-resource').evaluateAll(cells => cells.map(cell => cell.dataset.resource)))
        .toEqual(['metal', 'nano', 'hydrogen', 'antimatter', 'electricity']);
    await expect(action).toContainText('Antimatière :');
    await expect(action).toContainText('Hydrogène :');
    for (const width of [1440, 390, 320]) {
        await page.setViewportSize({ width, height: 844 });
        expect(await action.evaluate(el => el.scrollHeight <= el.clientHeight + 1 && el.scrollWidth <= el.clientWidth + 1)).toBe(true);
        await capture(page, info, 'cinq-ressources-manquantes', width);
    }
    await page.evaluate(() => window.scrollTo(0, document.body.scrollHeight));
    const rail = await page.locator('.catalog-operations-rail').boundingBox();
    expect(rail.y).toBeGreaterThanOrEqual(0);
    expect(rail.y + rail.height).toBeLessThan(700);
    await page.locator('[data-catalog-disclosure=incoming]>summary').click();
    await expect(page.locator('.incoming-empty-message')).toBeVisible();
    await page.goto(`${user.path}?section=ships`);
    // Le bombardier demande les cinq ressources : le devis JS doit garder l’ordre du rendu initial.
    const unavailable = page.locator('#item-bomber-basic');
    const fullOrder = ['metal', 'nano', 'hydrogen', 'antimatter', 'electricity'];
    expect(await unavailable.locator('.building-costs > [data-resource]').evaluateAll(cells => cells.map(cell => cell.dataset.resource)))
        .toEqual(fullOrder);
    await expect(unavailable.getByRole('button', { name: /Max :/ })).toBeDisabled();
    const unavailableResponse = page.waitForResponse(response => response.url().includes('/construction-maximum'));
    const unavailableQuantity = unavailable.getByLabel('Quantité', { exact: true });
    await unavailableQuantity.fill('2');
    await unavailableQuantity.press('Tab');
    const quote = await (await unavailableResponse).json();
    expect(quote.maximum).toBe(0);
    expect(Object.keys(quote.missingResources).length).toBe(5);
    await expect.poll(() => unavailable.locator('.catalog-missing-resource')
        .evaluateAll(cells => cells.map(cell => cell.dataset.resource))).toEqual(fullOrder);
    for (const resource of Object.values(quote.missingResources)) {
        await expect(unavailable.locator('.catalog-build-action')).toContainText(new RegExp(resource.label + ' :'));
        expect(resource.amount).toBeGreaterThan(0);
    }
    await expect(unavailable.locator('.catalog-build-action')).toBeDisabled();
    await expect(unavailable.locator('[data-construction-quantity-target=costHeading]')).toHaveText('Coût d’une unité');
});

test('Fidélité catalogues : même composition en Full HD et actions lisibles sur téléphone', async ({ page }, info) => {
    test.setTimeout(150000);
    const user = await enter(page);
    const sections = { buildings: 'building', technologies: 'research', ships: 'shipyard', defenses: 'shipyard' };
    for (const theme of ['dark', 'light']) {
        runIsolatedSql(user.project, "UPDATE player SET preferences=JSON_SET(CASE WHEN JSON_TYPE(preferences)='OBJECT' THEN preferences ELSE JSON_OBJECT() END,'$.theme','" + theme + "') WHERE email='" + user.email + "'");
        for (const width of [1920, 390]) {
            await page.setViewportSize({ width, height: width === 1920 ? 1080 : 844 });
            for (const [section, firstQueue] of Object.entries(sections)) {
                await page.goto(user.path + '?section=' + section);
                const catalog = page.locator('.catalog-workspace');
                await expect(page.locator('body')).toHaveAttribute('data-theme', theme);
                await expect(catalog.locator('.building-catalog-ready')).toBeVisible();
                const guide = page.locator('.first-steps-popup[open] > summary');
                if (await guide.isVisible()) await guide.click();
                await expect(page.locator('.core-catalogue-header .development-navigation')).toHaveCount(0);
                const rail = page.locator('.app-frame > .catalog-operations-rail');
                const queues = rail.locator('.catalog-queue-ribbon');
                await expect(queues.locator('[data-queue-type]')).toHaveCount(3);
                await expect(queues.locator('[data-queue-type]').first()).toHaveAttribute('data-queue-type', firstQueue);
                if (width === 390) {
                    await expect(queues).toBeVisible();
                    await page.getByRole('button', { name: /afficher ou masquer les détails/ }).press('Enter');
                    await expect(queues).toBeVisible();
                }
                const widthDelta = (await rail.boundingBox()).width - (await queues.boundingBox()).width;
                expect(Math.abs(widthDelta)).toBeLessThanOrEqual(1);
                if (width === 390) {
                    await page.locator('.resource-toggle').press('Enter');
                    await expect(queues).toBeVisible();
                }
                await expect(rail.locator('[data-catalog-disclosure="incoming"] > summary')).toBeVisible();
                if (section === 'buildings') {
                    const banner = page.locator('.core-catalogue-header-art');
                    await expect(banner).toHaveAttribute('src', /horizon-batiments[.]webp$/);
                    expect(await banner.evaluate(async image => { await image.decode(); return image.naturalWidth; })).toBe(2172);
                }
                const cards = catalog.locator('.building-card:visible');
                const panel = cards.first().getByRole('tabpanel');
                const identity = panel.locator('.catalogue-card-identity');
                if (section === 'ships' || section === 'defenses') {
                    await expect(identity.getByRole('spinbutton', { name: 'Quantité' })).toBeVisible();
                } else {
                    await expect(identity.locator('.catalogue-level-badge')).toBeVisible();
                }
                const art = await panel.locator('.catalogue-card-visual').boundingBox();
                const tabs = await cards.first().locator('.building-rank-tabs').boundingBox();
                expect(art.y + art.height).toBeLessThanOrEqual(tabs.y + 1);
                expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
                if (width === 1920) {
                    const firstRow = await cards.evaluateAll(nodes => nodes.slice(0, 4).map(node => node.getBoundingClientRect().top));
                    expect(firstRow).toHaveLength(4);
                    expect(new Set(firstRow).size).toBe(1);
                    expect(firstRow[0], 'Les quatre premières illustrations commencent dans la première moitié de l’écran').toBeLessThanOrEqual(560);
                    if (section === 'buildings') {
                        const action = panel.locator('button.catalog-build-action');
                        await expect(action).toBeVisible();
                        const box = await action.boundingBox();
                        expect(box.y + box.height, 'La première action de construction tient dans le viewport').toBeLessThanOrEqual(1080);
                    }
                }
                // Une capture correspond à la taille CSS affichée, pas à la page déroulée.
                await cards.locator('.building-rank:not([hidden]) .catalog-card-art img').evaluateAll(async images => {
                    const position = { left: scrollX, top: scrollY, behavior: 'instant' };
                    for (const image of images.slice(0, 4)) {
                        image.scrollIntoView({ block: 'nearest', behavior: 'instant' });
                        await image.decode();
                    }
                    scrollTo(position);
                });
                await page.screenshot({ path: info.outputPath('CATALOGUE_' + section + '_' + theme + '_' + width + '.png'), animations: 'disabled', fullPage: false, scale: 'css' });
                if (width === 390 && theme === 'dark') {
                    await panel.locator('.catalogue-card-identity').scrollIntoViewIfNeeded();
                    await page.screenshot({ path: info.outputPath('CATALOGUE_' + section + '_dark_390_CARD.png'), animations: 'disabled', fullPage: false, scale: 'css' });
                }
            }
        }
    }
    await page.goto(user.path + '?section=technologies#item-colonial_expansion-basic');
    const maximum = page.locator('#item-colonial_expansion-basic');
    await expect(maximum.locator('.catalogue-family-mark')).toContainText('Au maximum');
    await expect(maximum.locator('[data-catalogue-main-gain]')).toContainText('Effet acquis');
    await expect(maximum.locator('.catalogue-no-quote dd')).toHaveText(['—', '—']);
    await expect(maximum.locator('.catalog-blocked-action')).toBeDisabled();
    const next = maximum.getByRole('link', { name: /^Rang suivant :/ });
    await expect(next).toHaveAttribute('href', /#item-colonial_expansion-intermediate$/);
    await next.press('Enter');
    await expect(page.locator('#building-tab-colonial_expansion-intermediate')).toHaveAttribute('aria-selected', 'true');
});


test('Sur mobile, les ressources et la file partagent un volet sans modifier les commandes', async ({ page, browser }, info) => {
    const user = await enter(page);
    const url = user.path + '?section=ships';
    await page.setViewportSize({ width: 1920, height: 1080 });
    await page.goto(url);
    const strip = page.locator('.resource-strip--collapsible');
    const details = page.locator('#resource-details .resource-name').first();
    const queue = page.locator('#colony-catalog-queues');
    const followups = page.locator('.catalog-flight-followups');
    const toggle = page.locator('.resource-toggle');
    await expect(strip).toBeVisible();
    await expect(queue).toBeVisible();
    await expect(details).toBeVisible();
    await expect(toggle).toBeHidden();
    // Une vraie commande, faite uniquement sur la colonie de fixture, puis aucun lancement mobile.
    await page.locator('#item-fighter-basic').getByRole('button', { name: 'Construire : Chasseur de patrouille × 1', exact: true }).click();
    const shipyard = queue.locator('[data-queue-type="shipyard"]');
    await expect(shipyard).toHaveAttribute('data-queue-occupied', 'true');

    // La largeur limite replie les ressources. Les files restent consultables aux deux largeurs.
    await page.setViewportSize({ width: 741, height: 844 });
    await expect(queue).toBeVisible();
    await expect(toggle).toBeHidden();
    await page.setViewportSize({ width: 740, height: 844 });
    await expect(toggle).toBeVisible();
    await expect(queue).toBeVisible();

    await page.setViewportSize({ width: 390, height: 844 });
    await page.reload();
    await expect(queue).toBeVisible();
    await expect(details).toBeHidden();
    await expect(followups).toBeVisible();
    await expect(page.locator('.resource-summary')).toBeVisible();
    await expect(toggle).toHaveAccessibleName(/afficher ou masquer les détails/);
    await expect(toggle).toHaveAttribute('aria-controls', 'resource-details');
    await expect(toggle).toHaveAttribute('aria-expanded', 'false');
    const cards = page.locator('.colony-catalog');
    const compactAt = await cards.evaluate(element => element.getBoundingClientRect().top + scrollY);
    await page.screenshot({ path: info.outputPath('files-mobile-repliees.png') });

    await toggle.press('Enter');
    await expect(toggle).toBeFocused();
    await expect(toggle).toHaveAttribute('aria-expanded', 'true');
    await expect(details).toBeVisible();
    await expect(queue).toBeVisible();
    const expandedAt = await cards.evaluate(element => element.getBoundingClientRect().top + scrollY);
    expect(expandedAt - compactAt).toBeGreaterThan(100);
    await shipyard.locator(':scope > summary').press('Enter');
    await expect(shipyard.getByRole('link', { name: /Préparer l’annulation/ })).toBeVisible();
    await expect(shipyard.locator('.queue-capacity')).toHaveText('1/10 commandes');

    // Pendant une vraie réponse partielle, la région du bouton tenu au clavier n’est pas remplacée.
    await toggle.focus();
    const focusedQueue = await queue.elementHandle();
    const refresh = page.waitForResponse(response =>
        response.request().method() === 'GET' && new URL(response.url()).pathname === user.path
        && response.request().headers()['x-genesis-live'] === '1'
    );
    await page.evaluate(() => window.dispatchEvent(new Event('genesis:refresh')));
    expect((await refresh).ok()).toBe(true);
    await expect.poll(() => focusedQueue.evaluate(el => el.isConnected)).toBe(false);
    await expect(toggle).toBeFocused();
    await expect(toggle).toHaveAttribute('aria-expanded', 'true');

    // Le serveur remplace les deux fragments comme lors d'une fin de commande.
    const oldStrip = await strip.elementHandle();
    const oldQueue = await queue.elementHandle();
    await page.evaluate(() => { document.activeElement.blur(); window.dispatchEvent(new Event('genesis:refresh')); });
    await expect.poll(() => oldStrip.evaluate(el => el.isConnected)).toBe(false);
    await expect.poll(() => oldQueue.evaluate(el => el.isConnected)).toBe(false);
    await expect(toggle).toHaveAttribute('aria-expanded', 'true');
    await expect(details).toBeVisible();
    await expect(shipyard.getByRole('link', { name: /Préparer l’annulation/ })).toBeVisible();
    await page.evaluate(() => scrollTo(0, 0));
    await page.screenshot({ path: info.outputPath('files-mobile-deployees.png') });

    await toggle.press('Space');
    await expect(toggle).toBeFocused();
    await expect(toggle).toHaveAttribute('aria-expanded', 'false');
    await expect(queue).toBeVisible();
    await expect(details).toBeHidden();
    await expect(followups).toBeVisible();

    await page.setViewportSize({ width: 1920, height: 1080 });
    await expect(queue).toBeVisible();
    await expect(details).toBeVisible();
    await expect(toggle).toBeHidden();

    const noScript = await browser.newContext({ javaScriptEnabled: false, viewport: { width: 390, height: 844 }, storageState: await page.context().storageState() });
    try {
        const native = await noScript.newPage();
        await native.goto(new URL(url, page.url()).href);
        await expect(native.locator('.resource-toggle')).toBeHidden();
        await expect(native.locator('#resource-details .resource-name').first()).toBeVisible();
        const nativeQueue = native.locator('#colony-catalog-queues [data-queue-type="shipyard"]');
        await nativeQueue.locator(':scope > summary').click();
        await expect(nativeQueue.getByRole('link', { name: /Préparer l’annulation/ })).toBeVisible();
    } finally {
        await noScript.close();
    }

    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto(user.path);
    await expect(toggle).toHaveAttribute('aria-controls', 'resource-details');
    await expect(page.locator('.pont-files [data-live-region=queues]')).toBeVisible();
    await expect(queue).toHaveCount(0);
});

async function expectUncoveredHeading(rank) {
    const title = rank.getByRole('heading').first();
    await expect(title).toBeInViewport({ ratio: 1 });
    await expect.poll(() => title.evaluate(element => {
        const rect = element.getBoundingClientRect();
        const top = element.ownerDocument.elementFromPoint(rect.x + rect.width / 2, rect.y + rect.height / 2);
        if (element.contains(top)) return null;
        return { rank: location.hash, y: Math.round(rect.y), obstruction: top?.id || top?.className || top?.tagName || 'hors écran' };
    })).toBeNull();
}

test('Chantier mobile : atteindre un rang éloigné et lire sa fiche au clavier', async ({ page, browser }) => {
    await page.setViewportSize({ width: 390, height: 900 });
    const user = await enter(page, { starter: true });
    const path = user.path + '?section=ships&showLockedItems=1';
    await page.goto(path);
    const lastFamily = page.locator('.building-card.card--ships').last();
    const deferredFamily = page.locator('.building-card.card--ships:not([data-economic-unit])').last();
    await expect(deferredFamily).toHaveCSS('content-visibility', 'auto');
    await expect(page.locator('.building-card[data-slug=hydrogen_collector]')).toHaveCSS('content-visibility', 'visible');
    await expect(page.locator('.building-card[data-slug=solar_satellite]')).toHaveCSS('content-visibility', 'visible');

    const native = await browser.newContext({ javaScriptEnabled: false, viewport: { width: 390, height: 900 }, storageState: await page.context().storageState() });
    try {
        const document = await native.newPage();
        for (const family of [deferredFamily, lastFamily]) {
            const rank = family.locator('[data-building-catalog-target=panel][data-tier=superior]');
            const id = await rank.getAttribute('id');
            await page.goto(path + '&focusItem=1#' + id);
            await expect(deferredFamily).toHaveCSS('content-visibility', 'visible');
            await expect(family.getByRole('tab', { selected: true })).toBeFocused();
            await expectUncoveredHeading(rank);
            const info = rank.getByRole('button', { name: /Informations sur/ });
            await expect(info).toBeVisible();
            await info.focus();
            await info.press('Enter');
            await expect(rank.getByRole('dialog')).toBeVisible();
            await page.keyboard.press('Escape');
            await expect(info).toBeFocused();

            await document.goto(path + '#' + id);
            await document.evaluate(() => window.document.fonts.ready);
            await expectUncoveredHeading(document.locator('#' + id));
        }
    } finally {
        await native.close();
    }
});

test('Les gains et leurs valeurs restent lisibles de la carte à la fiche', async ({page}, info) => {
    test.setTimeout(180000);
    const user = await enter(page, {starter: true});
    const samples = [
        ['buildings', 'shipyard', 'basic'],
        ['technologies', 'cryogenic_reserves', 'superior'],
        ['technologies', 'naval_engineering', 'intermediate'],
        ['technologies', 'tactical_intelligence', 'superior'],
        ['ships', 'hydrogen_collector', 'intermediate'],
        ['ships', 'destroyer', 'intermediate'],
        ['defenses', 'ground_turret_anti_light', 'superior'],
    ];
    for (const [width, theme] of [[1920, 'dark'], [390, 'dark'], [390, 'light'], [1920, 'light']]) {
        runIsolatedSql(user.project, `UPDATE player SET preferences=JSON_SET(CASE WHEN JSON_TYPE(preferences)='OBJECT' THEN preferences ELSE JSON_OBJECT() END,'$.theme','${theme}') WHERE email='${user.email}'`);
        await page.setViewportSize({width, height: width === 1920 ? 1080 : 844});
        for (const [section, slug, rank] of samples) {
            const id = 'item-' + slug + '-' + rank;
            await page.goto(user.path + '?section=' + section + '&showLockedItems=1&focusItem=1#' + id);
            await expect(page.locator('body')).toHaveAttribute('data-theme', theme);
            const panel = page.locator('#' + id);
            const gain = panel.locator('[data-catalogue-main-gain]');
            await expect(gain).toBeVisible();
            await page.evaluate(() => document.fonts.ready);
            const labels = await gain.locator('.core-catalogue-gain-label').allTextContents();
            expect(labels.length).toBeGreaterThan(0);
            const overflow = await gain.locator('.core-catalogue-gain-row > *').evaluateAll(nodes => nodes.filter(node => {
                const range = document.createRange();
                range.selectNodeContents(node);
                const rect = range.getBoundingClientRect();
                const row = node.parentElement.getBoundingClientRect();
                return range.getClientRects().length !== 1 || rect.left < row.left - 1 || rect.right > row.right + 1;
            }).map(node => node.textContent.trim()));
            expect(overflow, id + ' à ' + width + ' px').toEqual([]);
            if (width === 390) {
                const value = gain.locator('.core-catalogue-gain-row strong').first();
                const handle = page.locator('.first-steps-popup-enhanced > summary');
                await expect(handle).toBeVisible();
                const handleBox = await handle.boundingBox();
                const visibleAtGuide = await value.evaluate((node, y) => {
                    const range = document.createRange();
                    range.selectNodeContents(node);
                    const before = range.getBoundingClientRect();
                    window.scrollBy({top: before.top + before.height / 2 - y, behavior: 'instant'});
                    const rect = range.getBoundingClientRect();
                    return node.contains(document.elementFromPoint(rect.right - 1, rect.top + rect.height / 2));
                }, handleBox.y + handleBox.height / 2);
                expect(visibleAtGuide, id + ' à hauteur de la poignée Premiers pas').toBe(true);
                await gain.evaluate(node => node.scrollIntoView({block: 'center', behavior: 'instant'}));
            }
            const preview = width === 390 ? gain : panel;
            await preview.screenshot({path: info.outputPath(slug + '-' + width + '-' + theme + '.png'), animations: 'disabled'});
            const opener = panel.getByRole('button', {name: /^Informations sur/});
            await opener.press('Enter');
            const dialog = panel.getByRole('dialog');
            await expect(dialog).toBeVisible();
            if (['buildings', 'technologies'].includes(section)) {
                await expect(dialog.locator('.catalog-info-benefits strong')).toHaveText(labels);
                await expect(dialog.getByRole('rowheader')).toHaveText(labels);
            } else {
                for (const label of labels) {
                    await expect(dialog.getByText(label, {exact: true}).and(dialog.locator('dt, th[scope="row"]'))).toBeVisible();
                }
            }
            if (slug === 'destroyer') {
                const secondary = dialog.getByText('Écart de précision secondaire', {exact: true});
                await expect(secondary.locator('..').locator('dd')).toHaveText('50 points');
            }
            const wrapped = await dialog.getByRole('rowheader').evaluateAll(cells => cells.filter(cell => {
                const text = document.createRange();
                text.selectNodeContents(cell);
                return text.getClientRects().length > 1;
            }).map(cell => cell.textContent));
            expect(wrapped, id + ' à ' + width + ' px').toEqual([]);
            const values = dialog.locator('.catalog-info-table-wrap, .catalog-info-stats');
            for (const block of await values.all()) {
                expect(await block.evaluate(node => node.scrollWidth - node.clientWidth), id).toBeLessThanOrEqual(1);
            }
            const sectionTable = slug === 'hydrogen_collector'
                ? dialog.locator('section').filter({has: page.getByRole('heading', {name: 'Production et places locales'})}).locator('dl')
                : dialog.locator('.catalog-info-table').first();
            await sectionTable.screenshot({path: info.outputPath(slug + '-fiche-' + width + '-' + theme + '.png')});
            await page.keyboard.press('Escape');
            await expect(opener).toBeFocused();
        }
    }
});

test('Masquer les éléments maxés conserve la file et se combine avec les autres choix', async ({page}, info) => {
    test.setTimeout(120000);
    const {path, planet, project, member} = await enter(page, {starter: true});
    runIsolatedSql(project, `
        INSERT INTO planet_building(planet_id,slug,tier,level) VALUES
          (${planet},'mine_metal','basic',49),(${planet},'power_plant','basic',51),(${planet},'mine_nano','basic',50)
          ON DUPLICATE KEY UPDATE level=VALUES(level);
        INSERT INTO queue_item(planet_id,player_universe_id,queue_type,item_slug,tier,item_level,quantity,duration_seconds,paid_costs,queued_at,started_at,dispatch_token)
          VALUES(${planet},${member},'building','mine_metal','basic',50,1,86400,'{}',UTC_TIMESTAMP(),UTC_TIMESTAMP(),'production-max-${planet}');
        UPDATE planet SET building_queue_started_at=UTC_TIMESTAMP() WHERE id=${planet};
    `);
    await page.setViewportSize({width:1920, height:1080});
    await page.goto(path+'?section=buildings');
    const panel = page.locator('#panel-buildings');
    const setting = name => panel.getByRole('switch', {name, exact:true});
    const compact = setting('Vue condensée');
    const locked = setting('Afficher les éléments verrouillés');
    const hide = setting('Masquer les éléments maxés');
    await expect(hide).toHaveAttribute('aria-checked','false');
    await expect(panel.locator('#item-mine_nano-basic')).toContainText('Niveau max');
    await expect(panel.locator('#item-mine_nano-basic .catalog-build-action')).toHaveCount(0);
    await panel.locator('.catalog-toolbar').screenshot({path:info.outputPath('affichage-1920.png')});
    await locked.focus();
    await page.keyboard.press('Tab');
    await expect(hide).toBeFocused();
    expect(await hide.evaluate(el => el.matches(':focus-visible') && (getComputedStyle(el).outlineStyle !== 'none' || getComputedStyle(el).boxShadow !== 'none'))).toBe(true);
    await page.keyboard.press('Space');
    await expect(hide).toBeFocused();
    await expect(hide).toHaveAttribute('aria-checked','true');
    await page.reload();
    await expect(hide).toHaveAttribute('aria-checked','true');
    for (const condensed of [true,false]) {
        await compact.press('Enter');
        await expect(panel).toHaveClass(condensed ? /catalog-condensed/ : /^(?!.*catalog-condensed)/);
        for (const showLocked of [false,true]) {
            if (await locked.getAttribute('aria-checked') !== String(showLocked)) await locked.click();
            for (const hidden of [false,true]) {
                await hide.press('Enter');
                await expect(hide).toHaveAttribute('aria-checked',String(hidden));
                for (const slug of ['power_plant','mine_nano']) {
                    await expect(panel.locator('#building-tab-'+slug+'-basic')).toBeVisible({visible:!hidden});
                }
                await expect(panel.locator('#building-tab-power_plant-intermediate')).toBeVisible({visible:showLocked});
                await expect(panel.locator('#item-mine_metal-basic')).toContainText('Maximum en file');
            }
        }
    }
    await locked.click();
    await panel.locator('[data-category="energy"][aria-pressed]').click();
    await expect(panel.locator('[data-catalog-empty]')).toBeVisible();
    await expect(panel.locator('[data-catalog-empty]')).toContainText('filtres');
    const queue = page.locator('[data-queue-type="building"]').first();
    await expect(queue).toHaveAttribute('data-queue-occupied','true');
    await queue.locator(':scope > summary').click();
    await expect(queue.locator('.queue-detail-list')).toBeVisible();
    await expect(queue.locator('.queue-detail-list')).toContainText('50');
    await queue.locator(':scope > summary').click();
    await hide.click();
    await expect(panel.locator('#item-power_plant-basic')).toBeVisible();
    await expect(panel.locator('[data-catalog-empty]')).toBeHidden();
    for (const width of [390,320]) {
        await page.setViewportSize({width,height:900});
        const details = panel.locator('.catalog-preferences');
        if (!await details.evaluate(el => el.open)) await details.locator('summary').press('Enter');
        await expect(hide).toBeVisible();
        await hide.press('Space');
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
        await panel.locator('.catalog-toolbar').screenshot({path:info.outputPath('affichage-'+width+'.png')});
    }
    expect((await new AxeBuilder({page}).include('.catalog-preferences').analyze()).violations).toEqual([]);
    runIsolatedSql(project, `
        UPDATE universe SET game_settings=JSON_MERGE_PATCH(COALESCE(game_settings,'{}'),'{"features":{"intergalactic_navigation":true}}')
          WHERE id=(SELECT universe_id FROM player_universe WHERE id=${member});
        INSERT INTO player_technology(player_universe_id,slug,tier,level) VALUES(${member},'intergalactic_navigation','basic',5);
    `);
    await page.setViewportSize({width:1920,height:1080});
    await page.goto(path+'?section=technologies&showLockedItems=1');
    const researchFilter = page.getByRole('switch', {name:'Masquer les éléments maxés'});
    await expect(researchFilter).toHaveAttribute('aria-checked','false');
    const navigation = page.locator('[data-slug="intergalactic_navigation"]');
    await expect(navigation).toBeVisible();
    await researchFilter.click();
    await expect(navigation).toBeHidden();
    await expect(page.locator('#building-tab-vector_propulsion-basic')).toBeVisible();
});
