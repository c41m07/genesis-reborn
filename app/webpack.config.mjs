import Encore from '@symfony/webpack-encore';

if (!Encore.isRuntimeEnvironmentConfigured()) {
    Encore.configureRuntimeEnvironment(process.env.NODE_ENV || 'dev');
}

Encore
    .setOutputPath('public/build/')
    .setPublicPath('/build')
    .configureCssLoader(options => { options.url = false; })
    .addEntry('app', './assets/app.js')
    .addStyleEntry('bootstrap-game', './assets/styles/bootstrap.scss')
    .enableSassLoader(options => {
        options.sassOptions.quietDeps = true;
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
