import { test, expect } from './support/isolated-test.mjs';
import { queryIsolatedSql, runIsolatedSql, revealNpcPlanet } from './support/game-fixtures.mjs';
import AxeBuilder from '@axe-core/playwright';

test.use({ hasTouch:true });

async function enter(page) {
    const id=crypto.randomUUID().slice(0,8),email=`galaxy-workspace-${id}@example.test`,password=crypto.randomUUID()+'aA1!';
    await page.goto('/inscription');
    await page.getByLabel('Adresse email').fill(email);
    await page.getByLabel('Nom de commandant').fill('Galaxie-'+id);
    await page.getByLabel('Mot de passe (12 caractères minimum)',{exact:true}).fill(password);
    await page.getByLabel('Confirmer le mot de passe').fill(password);
    await page.getByRole('button',{name:'Créer mon compte'}).click();
    await page.getByLabel('Adresse email').fill(email);
    await page.getByLabel('Mot de passe',{exact:true}).fill(password);
    await page.getByRole('button',{name:/Connexion/}).click();
    await page.locator('.universe-card').filter({has:page.getByRole('heading',{name:/Omega/})}).getByRole('button').click();
    await expect(page).toHaveURL(/planetes\/\d+$/);
    const planet=Number(new URL(page.url()).pathname.split('/').pop()),project=process.env.BROWSER_ROUTER;
    const galaxy=Number(queryIsolatedSql(project,`SELECT s.galaxy_id FROM planet p JOIN solar_system s ON s.id=p.solar_system_id WHERE p.id=${planet}`));
    // La carte importée place ses douze premiers numéros sur une ligne ; la fixture utilise dix colonnes.
    runIsolatedSql(project,`UPDATE solar_system SET coord_y=coord_y+FLOOR(coord_x/30)*3,coord_x=MOD(coord_x,30) WHERE galaxy_id=${galaxy} AND coord_x>=30`);
    const rows=Array.from({length:80},(_,i)=>`SELECT ${i+1} AS number,${i%10*3} AS grid_x,${Math.floor(i/10)*3} AS grid_y`).join(' UNION ALL ');
    runIsolatedSql(project,`INSERT INTO solar_system(galaxy_id,name,coord_x,coord_y) SELECT ${galaxy},CONCAT('Système test ',points.number),points.grid_x,points.grid_y FROM (${rows}) points WHERE NOT EXISTS(SELECT 1 FROM solar_system existing WHERE existing.galaxy_id=${galaxy} AND existing.coord_x=points.grid_x AND existing.coord_y=points.grid_y)`);
    return{project,galaxy,email};
}

test('L7C : 80 systèmes, deux vues persistantes, distances communes et signaux privés sur quatre formats',async({page},info)=>{
    test.setTimeout(240000);
    await page.emulateMedia({reducedMotion:'reduce'});
    await page.addInitScript(()=>{
        const arcs=new WeakMap(),arc=CanvasRenderingContext2D.prototype.arc,fill=CanvasRenderingContext2D.prototype.fill,clear=CanvasRenderingContext2D.prototype.clearRect;
        window.unknownBlackDisks=0;
        CanvasRenderingContext2D.prototype.arc=function(x,y,r,...args){arcs.set(this,{x,y,r});return arc.call(this,x,y,r,...args)};
        CanvasRenderingContext2D.prototype.fill=function(...args){if(this.canvas.classList.contains('gv2-canvas--galaxy')&&arcs.get(this)?.r===11&&this.fillStyle==='#000000')window.unknownBlackDisks++;return fill.apply(this,args)};
        CanvasRenderingContext2D.prototype.clearRect=function(...args){if(this.canvas.classList.contains('gv2-canvas--galaxy'))window.unknownBlackDisks=0;return clear.apply(this,args)};
    });
    const user=await enter(page),errors=[];page.on('pageerror',e=>errors.push(e.message));
    await page.goto('/carte-v2?galaxy='+user.galaxy);
    const map=page.locator('.gv2-workspace');
    await expect(map).toHaveAttribute('data-layout','spiral');
    const data=JSON.parse(await map.getAttribute('data-galaxy-v2-map-value'));
    expect(data.systems).toHaveLength(80);
    for(const system of data.systems){expect(Number.isFinite(system.physical.x)).toBe(true);if(!system.known)expect(system.planets).toEqual([])}
    const distances=data.systems.map(s=>s.distanceFromOrigin);
    await expect.poll(()=>page.evaluate(()=>window.unknownBlackDisks)).toBe(data.systems.filter(s=>!s.known).length);
    for(const width of [1440,768,390,320]){
        await page.setViewportSize({width,height:1000});
        for(const [layout,label] of [['spiral','Spirale réelle'],['grid','Grille de repérage']]){
            await page.getByRole('button',{name:label,exact:true}).click();
            await expect(map).toHaveAttribute('data-layout',layout);
            expect(JSON.parse(await map.getAttribute('data-galaxy-v2-map-value')).systems.map(s=>s.distanceFromOrigin)).toEqual(distances);
            expect(await page.evaluate(()=>document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
            await map.screenshot({path:info.outputPath(`jeu-L7C-${layout}-${width}.png`),animations:'disabled'});
        }
    }
    await page.reload();await expect(map).toHaveAttribute('data-layout','grid');
    expect(Number(queryIsolatedSql(user.project,"SELECT COUNT(*) FROM fleet WHERE status='traveling'"))).toBe(0);
    expect((await new AxeBuilder({page}).include('.gv2-workspace').analyze()).violations.filter(v=>['serious','critical'].includes(v.impact))).toEqual([]);
    expect(errors).toEqual([]);
});

test('L7C : système et globe conservent clic, rotation, zoom, gestes tactiles et retour',async({page},info)=>{
    test.setTimeout(180000);
    await page.emulateMedia({reducedMotion:'reduce'});
    await page.addInitScript(()=>{
        const draw=CanvasRenderingContext2D.prototype.drawImage;
        CanvasRenderingContext2D.prototype.drawImage=function(...args){if(this.canvas.classList.contains('gv2-canvas--planet')&&args.length===5)window.planetRenderedSize=Number(args[3]);return draw.apply(this,args)};
    });
    const user=await enter(page),errors=[];page.on('pageerror',e=>errors.push(e.message));
    await page.goto('/carte-v2?galaxy='+user.galaxy);
    const map=page.locator('.gv2-workspace'),data=JSON.parse(await map.getAttribute('data-galaxy-v2-map-value'));
    const home=data.systems.find(s=>s.planets.some(p=>p.ownedByCurrentPlayer));
    await page.setViewportSize({width:1920,height:1080});
    await page.getByRole('searchbox').fill(home.name);
    await page.locator('.gv2-search-results button').filter({hasText:home.name}).first().click();
    await expect(map).toHaveAttribute('data-view','galaxy');
    await expect(page.locator('.core-galaxy-toolbar').getByRole('link', { name: 'Liste des systèmes' })).toBeVisible();
    await expect(page.locator('.gv2-inspection').getByText('Journal de flotte', { exact: false })).toBeVisible();
    const inspector=page.locator('.gv2-system-panel'), scene=page.locator('.gv2-scene');
    await expect(inspector).toContainText('Système sélectionné');
    await expect.poll(async()=>{const panel=await inspector.boundingBox(), canvas=await scene.boundingBox();return panel.x>=canvas.x+canvas.width;}).toBe(true);
    await page.setViewportSize({width:390,height:844});
    await expect.poll(async()=>{const panel=await inspector.boundingBox(), canvas=await scene.boundingBox();return panel.y+panel.height<=canvas.y;}).toBe(true);
    await expect.poll(() => page.evaluate(() => {
        const hud = document.querySelector('.gv2-hud');
        const search = hud.querySelector('.gv2-search').getBoundingClientRect();
        const coord = hud.querySelector('.gv2-coordinate');
        const rectangle = coord.getBoundingClientRect();
        const zoom = [...document.querySelectorAll('.gv2-map-controls button')].map(button => button.getBoundingClientRect());
        const canvas = document.querySelector('.gv2-scene').getBoundingClientRect();
        const selector = hud.querySelector('select');
        const input = hud.querySelector('input[type="search"]');
        function fits(field, text) {
            const style = getComputedStyle(field);
            const context = document.createElement('canvas').getContext('2d');
            context.font = style.font;
            return context.measureText(text).width <= field.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);
        }
        return rectangle.bottom <= search.top && selector.getBoundingClientRect().bottom <= search.top
          && fits(selector, 'Vue globale') && fits(input, input.placeholder)
          && coord.scrollWidth <= coord.clientWidth + 1
          && zoom.every(button => Math.abs(button.y - zoom[0].y) <= 1 && button.width >= 44 && button.bottom <= canvas.top);
    })).toBe(true);
    await inspector.getByRole('button',{name:'Fermer la fiche du système'}).focus();
    await page.keyboard.press('Tab');
    await expect(inspector.getByRole('button',{name:'Entrer dans le système',exact:true})).toBeFocused();
    await page.setViewportSize({width:1920,height:1080});
    await page.getByRole('button',{name:'Entrer dans le système',exact:true}).click();
    await expect(map).toHaveAttribute('data-view','system');
    const choice=page.locator('.gv2-planet-choice').filter({hasText:home.planets.find(p=>p.ownedByCurrentPlayer).name});
    await choice.click();
    await page.locator('.gv2-planet-panel').getByRole('button',{name:'◉ Vue rapprochée'}).click();
    await expect(map).toHaveAttribute('data-view','planet');
    const canvas=page.locator('.gv2-canvas--planet');await canvas.scrollIntoViewIfNeeded();
    const size=await page.evaluate(()=>window.planetRenderedSize);
    await page.getByRole('button',{name:'Zoomer',exact:true}).click();
    await expect.poll(()=>page.evaluate(()=>window.planetRenderedSize)).toBeGreaterThan(size);
    await canvas.scrollIntoViewIfNeeded();const r=await canvas.boundingBox();
    const before=await canvas.screenshot();await page.mouse.move(r.x+r.width/2,r.y+r.height/2);await page.mouse.down();await page.mouse.move(r.x+r.width/2+70,r.y+r.height/2,{steps:8});await page.mouse.up();
    expect(await canvas.screenshot()).not.toEqual(before);
    await page.screenshot({path:info.outputPath('jeu-L7C-globe-desktop.png'),fullPage:true,animations:'disabled'});
    await page.getByRole('button',{name:'Vue entière',exact:true}).click();
    await page.setViewportSize({width:390,height:1000});await canvas.scrollIntoViewIfNeeded();
    const touchBounds=await canvas.boundingBox(),session=await page.context().newCDPSession(page),initialSize=await page.evaluate(()=>window.planetRenderedSize);
    const planetPanelBounds=await page.locator('.gv2-planet-panel').boundingBox();
    expect(planetPanelBounds.y+planetPanelBounds.height).toBeLessThanOrEqual(touchBounds.y);
    const fingers=spread=>[{x:touchBounds.x+190-spread,y:touchBounds.y+210,id:1},{x:touchBounds.x+190+spread,y:touchBounds.y+210,id:2}];
    await session.send('Input.dispatchTouchEvent',{type:'touchStart',touchPoints:fingers(25)});await session.send('Input.dispatchTouchEvent',{type:'touchMove',touchPoints:fingers(50)});await session.send('Input.dispatchTouchEvent',{type:'touchEnd',touchPoints:[]});
    await expect.poll(()=>page.evaluate(()=>window.planetRenderedSize)).toBeGreaterThan(initialSize);
    await page.screenshot({path:info.outputPath('jeu-L7C-globe-mobile.png'),fullPage:true,animations:'disabled'});
    await page.locator('.gv2-planet-panel').getByRole('button',{name:/Revenir au système/}).click();await expect(map).toHaveAttribute('data-view','system');
    await expect(choice).toBeFocused();
    await page.locator('[data-galaxy-v2-target=systemBack]').click();await expect(map).toHaveAttribute('data-view','galaxy');
    const unknown=data.systems.find(s=>!s.known);await page.getByRole('searchbox').fill(unknown.name);await page.locator('.gv2-search-results button').filter({hasText:unknown.name}).first().click();
    await expect(map).toHaveAttribute('data-view','galaxy');await expect(page.locator('.gv2-system-panel')).toContainText('aucune planète révélée');
    const panel = page.locator('.gv2-system-panel');
    await expect(panel.locator('.gv2-planet-choice')).toHaveCount(0);
    await expect(panel.getByRole('button',{name:'Entrer dans le système',exact:true})).toHaveCount(0);
    await page.setViewportSize({width:320,height:800});
    await expect.poll(()=>page.evaluate(()=>document.documentElement.scrollWidth)).toBeLessThanOrEqual(320);
    await expect(panel).toBeVisible();
    await page.getByRole('button',{name:'Zoomer',exact:true}).tap();
    await page.getByRole('button',{name:'Dézoomer',exact:true}).tap();
    await expect(panel).toBeVisible();

    const selected = unknown.id;
    await page.locator('.core-galaxy-toolbar').getByRole('link', { name: 'Liste des systèmes' }).click();
    await expect(page).toHaveURL(url => url.pathname === '/carte' && Number(url.searchParams.get('system')) === selected);
    await expect(page.locator('.galaxy-index-table .active-row')).toContainText(unknown.name);
    await expect(page.locator('.galaxy-system-panel')).toContainText('ses planètes ne sont pas encore révélées');
    await expect(page.locator('.galaxy-index-planets')).toHaveCount(0);
    const filter = page.locator('.galaxy-list-toolbar').getByRole('searchbox', { name: 'Rechercher dans la liste' });
    await filter.fill('nom inexistant de recette');
    await expect(page.locator('.galaxy-index-results')).toHaveText('Aucun système trouvé.');
    await filter.fill(unknown.name);
    await expect(page.locator('.galaxy-index-table .active-row')).toBeVisible();
    await page.getByRole('link', { name: /Ouvrir la fiche sur la carte/ }).click();
    await expect(page).toHaveURL(url => url.pathname === '/carte-v2' && Number(url.searchParams.get('system')) === selected);
    await expect(page.locator('.gv2-system-panel')).toContainText('aucune planète révélée');
    await page.setViewportSize({width:360,height:800});
    runIsolatedSql(user.project, `UPDATE player SET preferences=JSON_SET(CASE WHEN JSON_TYPE(preferences)='OBJECT' THEN preferences ELSE JSON_OBJECT() END,'$.theme','light') WHERE email='${user.email}'`);
    await page.reload();
    await expect(page.locator('body')).toHaveAttribute('data-theme', 'light');
    await expect(page.getByRole('link', {name:'Liste des systèmes',exact:true})).toBeVisible();
    expect((await new AxeBuilder({page}).include('.gv2-workspace .galaxy-view-tabs').withRules(['color-contrast']).analyze()).violations).toEqual([]);
    expect(errors).toEqual([]);
});


test('Galaxie sur mobile : libellés complets et ouverture au clavier', async ({page}) => {
    const {project, galaxy} = await enter(page);
    runIsolatedSql(project, `INSERT INTO galaxy (universe_id,name) SELECT universe_id,'Zeta clavier' FROM galaxy WHERE id=${galaxy}`);
    const selector = page.getByRole('combobox', {name:'Choisir une galaxie'});
    for (const width of [320, 390]) {
        await page.setViewportSize({width, height: 900});
        await page.goto('/carte-v2?galaxy=0');
        await expect(selector).toHaveValue('0');
        const hud = page.locator('.gv2-hud');
        expect(await hud.evaluate(element => {
            const field = element.querySelector('input[type="search"]');
            const select = element.querySelector('select');
            function labelFits(control, label) {
                const style = getComputedStyle(control);
                const context = document.createElement('canvas').getContext('2d');
                context.font = style.font;
                return context.measureText(label).width <= control.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);
            }
            return labelFits(field, field.placeholder) && labelFits(select, select.selectedOptions[0].textContent);
        })).toBe(true);
        expect((await new AxeBuilder({page}).include('.gv2-hud').analyze()).violations).toEqual([]);
        await selector.press('ArrowDown');
        await expect(page).toHaveURL(url => url.searchParams.get('galaxy') === String(galaxy));
        const map = page.locator('.gv2-workspace');
        const data = JSON.parse(await map.getAttribute('data-galaxy-v2-map-value'));
        const homeSystem = data.systems.find(system => system.planets.some(planet => planet.ownedByCurrentPlayer));
        const search = page.getByRole('searchbox', {name:'Rechercher un système ou une planète connue'});
        await search.fill(homeSystem.name);
        await search.press('ArrowDown');
        const result = page.locator('.gv2-search-result').first();
        await expect(result).toBeFocused();
        await result.press('Enter');
        await page.getByRole('button', {name:'Entrer dans le système', exact:true}).press('Enter');
        await expect(map).toHaveAttribute('data-view', 'system');
        await expect(page.locator('.core-galaxy-toolbar').getByRole('link', {name:'Liste des systèmes'})).toBeVisible();
    }
});

test('Ma colonie retrouve la planète active et la fiche espionnage sélectionne les sondes par rang', async ({page}, info) => {
    await page.emulateMedia({reducedMotion:'reduce'});
    const {project, galaxy, email} = await enter(page);
    const home = Number(new URL(page.url()).pathname.split('/').pop());
    const sql = statement => runIsolatedSql(project, statement);
    const other = Number(queryIsolatedSql(project, `SELECT p.id FROM planet p JOIN solar_system s ON s.id=p.solar_system_id
        WHERE s.galaxy_id=${galaxy} AND p.owner_id IS NULL AND p.npc_planet=0
        AND s.id<>(SELECT solar_system_id FROM planet WHERE id=${home}) LIMIT 1`));
    expect(other).toBeGreaterThan(0);
    sql(`UPDATE planet p JOIN planet base ON base.id=${home} SET p.owner_id=base.owner_id WHERE p.id=${other}`);
    sql(`INSERT IGNORE INTO player_discovery (player_universe_id,solar_system_id) SELECT owner_id,solar_system_id FROM planet WHERE id=${other}`);
    sql(`INSERT INTO galaxy (universe_id,name) SELECT universe_id,'Galaxie témoin' FROM galaxy WHERE id=${galaxy}`);
    const elsewhere = Number(queryIsolatedSql(project,`SELECT g.id FROM galaxy g JOIN galaxy base ON base.universe_id=g.universe_id WHERE base.id=${galaxy} AND g.name='Galaxie témoin'`));
    sql(`INSERT INTO solar_system (galaxy_id,name,coord_x,coord_y) VALUES (${elsewhere},'Système témoin',0,0)`);
    await page.addInitScript(() => {
        const original = CanvasRenderingContext2D.prototype.fillText;
        window.galaxyLabels = {};
        CanvasRenderingContext2D.prototype.fillText = function(text, x, y, ...rest) {
            if (this.canvas.classList.contains('gv2-canvas--galaxy') && typeof text === 'string') {
                window.galaxyLabels[text] = { x, y };
            }
            return original.call(this, text, x, y, ...rest);
        };
    });
    await page.goto('/carte-v2');
    const selector = page.getByRole('combobox', {name:'Choisir une galaxie'});
    await expect(selector).toHaveValue('0');
    const payload = JSON.parse(await page.locator('.gv2-workspace').getAttribute('data-galaxy-v2-map-value'));
    const distant = payload.overviewSystems.find(system => system.galaxyId === elsewhere);
    expect(distant.known).toBe(false);
    expect(distant).not.toHaveProperty('planets');
    expect(distant).not.toHaveProperty('sectors');
    expect(distant).not.toHaveProperty('hasHall');
    const homeName = await selector.locator(`option[value="${galaxy}"]`).textContent();
    for (const width of [1440,390]) {
        await page.setViewportSize({width,height:900});
        await expect.poll(() => page.evaluate(homeName => {
            const canvas = document.querySelector('.gv2-canvas--galaxy');
            const left = window.galaxyLabels[homeName], right = window.galaxyLabels['Galaxie témoin'];
            return left && right && left.x > 0 && right.x < canvas.clientWidth && left.x < right.x
                && left.y > 0 && right.y > 0;
        }, homeName)).toBe(true);
        await page.locator('.gv2-map-stage').screenshot({path:info.outputPath('global-'+width+'.png')});
    }
    await page.getByRole('searchbox', {name:'Rechercher un système ou une planète connue'}).fill('Système témoin');
    await page.locator('.gv2-search-results button').filter({hasText:'Système témoin'}).click();
    await expect(selector).toHaveValue(String(elsewhere));
    await expect(page.locator('.gv2-system-panel')).toContainText('aucune planète révélée');
    const zoomOut = page.getByRole('button', {name:'Dézoomer',exact:true});
    await zoomOut.click();
    await zoomOut.click();
    await expect(page).toHaveURL(url => url.searchParams.get('galaxy') === '0');
    await page.reload();
    await expect(selector).toHaveValue('0');
    await page.setViewportSize({width:1440, height:900});
    for (const active of [other, home]) {
        await page.getByRole('combobox',{name:'Choisir une colonie'}).selectOption(String(active));
        await expect(page).toHaveURL(url => url.pathname === '/carte-v2' && Number(url.searchParams.get('colony')) === active);
        await page.getByRole('button',{name:'Ma colonie'}).click();
        await expect(page.locator('.gv2-planet-panel').getByRole('link',{name:/Gérer cette planète/})).toHaveAttribute('href','/planetes/'+active);
    }
    await page.locator('#gv2-galaxy').selectOption(String(elsewhere));
    await expect(page).toHaveURL(url => Number(url.searchParams.get('galaxy')) === elsewhere);
    await page.getByRole('button',{name:'Ma colonie'}).click();
    await expect(page.locator('.gv2-planet-panel').getByRole('link',{name:/Gérer cette planète/})).toHaveAttribute('href','/planetes/'+home);

    const target = revealNpcPlanet(project,email);
    const system = Number(queryIsolatedSql(project,`SELECT solar_system_id FROM planet WHERE id=${target.id}`));
    sql(`INSERT INTO fleet (player_universe_id,home_planet_id,status,mission,speed_ratio,cargo,reserved_fuel,orbit_fuel,orbit_duration_seconds,travel_seconds,dispatch_token)
        SELECT owner_id,id,'idle','idle',1,'{}',0,0,0,0,UUID() FROM planet WHERE id=${home}
        AND NOT EXISTS (SELECT 1 FROM fleet WHERE home_planet_id=${home} AND status='idle')`);
    for (const [rank, quantity] of [['basic',310],['superior',3]]) {
        sql(`INSERT INTO fleet_ship (fleet_id,slug,tier,quantity) SELECT id,'probe','${rank}',${quantity} FROM fleet WHERE home_planet_id=${home} AND status='idle' ON DUPLICATE KEY UPDATE quantity=VALUES(quantity)`);
    }
    await page.goto('/carte-v2?system='+system);
    await page.locator('.gv2-planet-choice[data-planet-id="'+target.id+'"]').click();
    await page.locator('.gv2-planet-panel').getByRole('link',{name:'Régler les valeurs par défaut'}).click();
    await expect(page).toHaveURL(/profil\/preferences#raccourcis-galaxie$/);
    const preferred = page.getByLabel('Nombre de sondes par défaut');
    await expect(preferred).toHaveValue('1');
    await preferred.fill('7');
    await page.getByRole('button', {name:'Enregistrer les paramètres'}).click();
    await expect(preferred).toHaveValue('7');
    const unexplored = Number(queryIsolatedSql(project, `SELECT s.id FROM solar_system s
        WHERE s.galaxy_id=${galaxy} AND NOT EXISTS (SELECT 1 FROM player_discovery d JOIN planet p ON p.owner_id=d.player_universe_id
        WHERE p.id=${home} AND d.solar_system_id=s.id) LIMIT 1`));
    expect(unexplored).toBeGreaterThan(0);
    const remoteSystem = Number(distant.id);
    // Le même formulaire fonctionne avec un système distant encore inconnu.
    sql(`UPDATE universe SET game_settings=JSON_MERGE_PATCH(game_settings,'{"features":{"intergalactic_navigation":true}}')
        WHERE id=(SELECT universe_id FROM galaxy WHERE id=${galaxy})`);
    for (const [width, theme] of [[1440,'dark'],[390,'light'],[320,'light']]) {
        sql(`UPDATE player SET preferences=JSON_SET(CASE WHEN JSON_TYPE(preferences)='OBJECT' THEN preferences ELSE JSON_OBJECT() END,'$.theme','${theme}') WHERE email='${email}'`);
        await page.setViewportSize({width,height:900});
        await page.goto('/carte-v2?system='+(width === 1440 ? unexplored : remoteSystem));
        const picker = page.locator('.gv2-system-panel .map-explore-picker');
        const choices = picker.getByRole('button');
        await expect(choices).toHaveCount(3);
        await expect(choices.nth(1)).toBeDisabled();
        await expect(choices.nth(2)).toContainText('Sonde d’exploration lointaine');
        await choices.nth(0).focus();
        await page.keyboard.press('Tab');
        await expect(choices.nth(2)).toBeFocused();
        const choicesBounds = await Promise.all((await choices.all()).map(el => el.boundingBox()));
        expect(choicesBounds.every(box => Math.abs(box.y - choicesBounds[0].y) < 1 && box.width >= 44)).toBe(true);
        await picker.screenshot({path:info.outputPath('exploration-'+width+'.png')});
        if (width === 390) {
            await choices.nth(2).press('Enter');
            await expect(page.getByRole('alert').filter({hasText:'Terminez la recherche Navigation intergalactique'})).toBeVisible();
        }
        await page.goto('/carte-v2?system='+system);
        await page.locator('.gv2-planet-choice[data-planet-id="'+target.id+'"]').click();
        const form = page.locator('.gv2-planet-panel .map-probe-picker');
        await expect(form.getByRole('table',{name:'Sonde de reconnaissance'})).toBeVisible();
        await expect(form.getByRole('columnheader')).toHaveCount(3);
        await expect(form.getByRole('cell').first()).toContainText('(310)');
        const columns = await Promise.all((await form.getByRole('spinbutton').all()).map(el => el.boundingBox()));
        expect(columns.every((box,i) => Math.abs(box.y - columns[0].y) < 1 && (!i || box.x >= columns[i-1].x + columns[i-1].width))).toBe(true);
        await expect(form.getByRole('spinbutton',{name:/T2/})).toBeDisabled();
        const settingsLink = form.getByRole('link', {name:'Régler les valeurs par défaut'});
        expect(await settingsLink.evaluate(link => getComputedStyle(link).color === getComputedStyle(link.parentElement).color)).toBe(true);
        const basic = form.getByRole('spinbutton',{name:/T1/});
        await expect(basic).toHaveValue('7');
        await basic.fill('291');
        await expect(basic).toHaveValue('100');
        await basic.fill('2');
        await form.getByRole('button',{name:/Max .*T3/}).focus();
        await page.keyboard.press('Enter');
        await expect(form.getByRole('spinbutton',{name:/T3/})).toHaveValue('3');
        await form.getByRole('button',{name:/Max .*T1/}).click();
        await expect(basic).toHaveValue('97');
        await expect(form.getByRole('button',{name:/Envoyer les sondes/})).toBeVisible();
        await form.screenshot({path:info.outputPath('sondes-'+width+'.png')});
        const stock = form.locator('tbody td strong').first();
        expect(await stock.evaluate(el=>parseFloat(getComputedStyle(el).fontSize))).toBeGreaterThanOrEqual(16);
        expect((await form.boundingBox()).width).toBeGreaterThan(205);
        expect(await form.evaluate(el=>el.scrollWidth<=el.clientWidth+1)).toBe(true);
        const attack = page.locator('.gv2-planet-panel').getByRole('link',{name:'Attaquer',exact:true});
        await expect(attack).toBeVisible();
        expect(await attack.evaluate(link => link.getBoundingClientRect().top >= link.parentNode.querySelector('form').getBoundingClientRect().bottom - 1)).toBe(true);
        await attack.focus();
        await page.keyboard.press('Enter');
        await expect(page).toHaveURL(url => url.pathname === '/flottes/preparer' && url.searchParams.get('origin') === String(home) && url.searchParams.get('planet') === String(target.id));
        await expect(page.locator('.fleet-form [name="mission"]').first()).toHaveValue('attack');
        await expect(page.locator('.fleet-form [name="npc_destination"]').first()).toHaveValue(String(target.id));
        expect(await page.evaluate(()=>document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
    }
    sql(`UPDATE fleet_ship fs JOIN fleet f ON f.id=fs.fleet_id SET fs.quantity=2 WHERE f.home_planet_id=${home} AND fs.slug='probe' AND fs.tier='basic'`);
    await page.goto('/carte?system='+system);
    const quick = page.locator('form.map-probe-picker').filter({has:page.locator('input[name="target"][value="'+target.id+'"]')});
    await expect(quick.locator('[name="probes[basic]"]')).toHaveValue('2');
    await expect(quick.locator('[name="probes[superior]"]')).toHaveValue('3');
});
