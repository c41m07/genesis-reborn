import { fileURLToPath } from 'node:url';
import Encore from '@symfony/webpack-encore';

if (!Encore.isRuntimeEnvironmentConfigured()) {
    Encore.configureRuntimeEnvironment(process.env.NODE_ENV || 'dev');
}

Encore
    .setOutputPath('public/build/')
    .setPublicPath('/build')
    .configureCssLoader(options => { options.url = false; })
    .addEntry('app', './assets/app.js')
    .addEntry('game-interface', './assets/interface/game-interface.js')
    .addEntry('admin-interface', './assets/interface/admin-interface.js')
    .addEntry('market-interface', './assets/interface/market-interface.js')
    .addEntry('campaign-interface', './assets/interface/campaign-interface.js')
    .addEntry('report-interface', './assets/interface/report-interface.js')
    .addEntry('inventory-interface', './assets/interface/inventory-interface.js')
    .addEntry('fleet-interface', './assets/interface/fleet-interface.js')
    .addEntry('catalog-interface', './assets/interface/catalog-interface.js')
    .addEntry('guide-interface', './assets/interface/guide-interface.js')
    .addEntry('guild-interface', './assets/interface/guild-interface.js')
    .addStyleEntry('game-pages', [
        './assets/styles/combat-simulation.css',
        './assets/styles/resource-strip.css',
        './assets/styles/quantity.css',
        './assets/styles/catalogue-details.css',
        './assets/styles/technology-tree.css',
        './assets/styles/empire-overview.css',
        './assets/styles/tabs.css',
        './assets/styles/building-catalog.css',
        './assets/styles/mission-reports.css',
        './assets/styles/game-typography.css',
        './assets/styles/messaging.css',
        './assets/styles/empire-details.css',
        './assets/styles/fleet-destinations.css',
        './assets/styles/report-archives.css',
        './assets/styles/player-reports.css',
        './assets/styles/fleet-recall.css',
        './assets/styles/incoming-attacks.css',
        './assets/styles/colony-abandon.css',
        './assets/styles/player-pages.css',
        './assets/styles/ranking-sort.css',
        './assets/styles/diplomacy-tabs.css',
        './assets/styles/journey.css',
        './assets/styles/approved-pages.css',
        './assets/styles/strategic-tools.css',
        './assets/styles/social-profiles.css',
        './assets/styles/guild-workspace.css',
        './assets/styles/guild-discovery.css',
        './assets/styles/space-navigation-menu.css',
        './assets/styles/guild-control.css',
        './assets/styles/fleet-workspace.css',
        './assets/styles/fleet-harbour.css',
        './assets/styles/fleet-compositions.css',
        './assets/styles/inventory-workspace.css',
        './assets/styles/account-workspace.css',
        './assets/styles/guild-project-workspace.css',
        './assets/styles/event-workspace.css',
        './assets/styles/pirate-campaign.css',
        './assets/styles/colony-workspace.css',
        './assets/styles/catalogue-workspace.css',
        './assets/styles/report-workspace.css',
        './assets/styles/social-workspace.css',
        './assets/styles/guild-approved.css',
        './assets/styles/entry-workspace.css',
        './assets/styles/information-workspace.css',
    ])
    // Garder l’ordre de la cascade du jeu quand webpack regroupe les modules communs.
    .addStyleEntry('public-pages', [
        './assets/styles/journey.css?public',
        './assets/styles/approved-pages.css?public',
        './assets/styles/entry-workspace.css?public',
        './assets/styles/information-workspace.css?public',
    ])
    .addStyleEntry('galaxy-map', [
        './assets/styles/galaxy-v2.css',
        './assets/styles/galaxy-workspace.css',
    ])
    .addStyleEntry('admin-workspaces', [
        './assets/styles/admin-workspace.css',
        './assets/styles/admin-player-workspace.css',
        './assets/styles/admin-moderation-workspace.css',
        './assets/styles/admin-case-workspace.css',
        './assets/styles/admin-surveillance-workspace.css',
        './assets/styles/admin-universe-workspace.css',
        './assets/styles/admin-balance-workspace.css',
        './assets/styles/admin-universe-observatory.css',
        './assets/styles/admin-boxes-workspace.css',
        './assets/styles/admin-events-workspace.css',
        './assets/styles/admin-projects-workspace.css',
        './assets/styles/admin-rotations-workspace.css',
        './assets/styles/admin-challenges-workspace.css',
        './assets/styles/admin-patchnotes-workspace.css',
        './assets/styles/admin-ops-workspace.css',
    ])
    .addStyleEntry('wiki-market-styles', [
        './assets/styles/wiki-workspace.css',
        './assets/styles/market-workspace.css',
    ])
    .addStyleEntry('bootstrap-game', './assets/styles/bootstrap.scss')
    .enableSassLoader(options => {
        const bootstrapEntry = fileURLToPath(new URL('./assets/styles/bootstrap.scss', import.meta.url));
        const defaults = options.sassOptions;
        // Bootstrap 5.3 partage ses variables entre partiels par @import.
        // Garder tous les autres diagnostics Sass, y compris dans le thème.
        options.sassOptions = ({ resourcePath }) => ({
            ...defaults,
            quietDeps: true,
            silenceDeprecations: resourcePath === bootstrapEntry ? ['import'] : [],
        });
    }, { resolveUrlLoader: false })
    .splitEntryChunks()
    .enableStimulusBridge('./assets/controllers.json')
    .enableSingleRuntimeChunk()
    .cleanupOutputBeforeBuild()
    .enableSourceMaps(!Encore.isProduction())
    .enableVersioning(Encore.isProduction())
    .configureBabel(config => {
        config.plugins.push(['polyfill-corejs3', { method: 'usage-global', version: '3.49' }]);
    });

export default await Encore.getWebpackConfig();
