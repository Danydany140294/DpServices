const Encore = require('@symfony/webpack-encore');

Encore
    .setOutputPath('public/build/')
    .setPublicPath('/build')
    .addEntry('app', './assets/app.js')
    .addEntry('calendar', './assets/calendrier.js')
    .splitEntryChunks()
    .enableSingleRuntimeChunk()
    .cleanupOutputBeforeBuild()
    .enableBuildNotifications()
    .enableSourceMaps(!Encore.isProduction())
    .enableVersioning(Encore.isProduction())
    // Lot 2 : les adresses absolues (/assets/images/logologo.png, hors de Git) restent servies telles quelles.
    .configureCssLoader((options) => { options.url = { filter: (url) => !url.startsWith('/') }; })
;

module.exports = Encore.getWebpackConfig();