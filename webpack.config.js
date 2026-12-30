const path = require('node:path');
const { createHash } = require('node:crypto');
const { DefinePlugin, HotModuleReplacementPlugin, Compilation, sources } = require('webpack');
const { VueLoaderPlugin } = require('vue-loader');
const MiniCssExtractPlugin = require('mini-css-extract-plugin');

// Keep the existing Blade mix() URLs and cache-busting contract.
const manifest = {
    apply(compiler) {
        compiler.hooks.thisCompilation.tap('MixManifest', compilation => {
            compilation.hooks.processAssets.tap({
                name: 'MixManifest',
                stage: Compilation.PROCESS_ASSETS_STAGE_REPORT,
            }, assets => {
                const urls = {};
                for (const [file, source] of Object.entries(assets)) {
                    if (!/^(js|css)\/.+\.(js|css)$/.test(file)) continue;
                    const id = createHash('sha256').update(source.buffer()).digest('hex').slice(0, 20);
                    urls['/' + file] = '/' + file + '?id=' + id;
                }
                compilation.emitAsset('mix-manifest.json', new sources.RawSource(JSON.stringify(urls, null, 2)));
            });
        });
    },
};

// Poll the existing application origin in hot mode. No secondary development server is exposed.
module.exports = ({ hot = false } = {}) => {
    const runtime = hot ? ['webpack/hot/poll?2000'] : [];

    return {
        entry: {
            frontend: [...runtime, './resources/js/frontend/app.js', './resources/sass/frontend/app.scss'],
            opcache: [...runtime, './resources/js/opcache.js'],
            backend: [...runtime, './resources/js/backend/app.js', './resources/sass/backend/app.scss'],
        },
        output: {
            path: path.resolve(__dirname, 'public'),
            publicPath: '/',
            hotUpdateChunkFilename: 'js/[id].[fullhash].hot-update.js',
            hotUpdateMainFilename: 'js/[runtime].[fullhash].hot-update.json',
            filename: 'js/[name].js',
            chunkFilename: 'js/[name].[contenthash:12].js',
            assetModuleFilename: 'fonts/[contenthash][ext]',
        },
        devtool: false,
        module: {
            rules: [
                { test: /\.vue$/, loader: 'vue-loader', options: { transformAssetUrls: false } },
                {
                    test: /\.s?css$/,
                    use: [
                        MiniCssExtractPlugin.loader,
                        { loader: 'css-loader', options: { url: { filter: url => !url.startsWith('/') } } },
                        { loader: 'sass-loader', options: { sassOptions: { quietDeps: true, silenceDeprecations: ['import'] } } },
                    ],
                },
                { test: /\.(woff2?|eot|ttf|svg|png|gif)$/, type: 'asset/resource' },
            ],
        },
        optimization: {
            runtimeChunk: { name: 'manifest' },
            splitChunks: {
                cacheGroups: {
                    default: false,
                    defaultVendors: false,
                    vendor: {
                        name: 'vendor',
                        test: /[\\/]node_modules[\\/](jquery|sweetalert2|popper\.js|axios|bootstrap)[\\/]/,
                        type: 'javascript/auto',
                        chunks: 'all',
                        enforce: true,
                    },
                },
            },
        },
        plugins: [
            ...(hot ? [new HotModuleReplacementPlugin()] : []),
            new VueLoaderPlugin(),
            new MiniCssExtractPlugin({ filename: 'css/[name].css', chunkFilename: 'css/[name].[contenthash:12].css' }),
            new DefinePlugin({
                __VUE_OPTIONS_API__: true,
                __VUE_PROD_DEVTOOLS__: false,
                __VUE_PROD_HYDRATION_MISMATCH_DETAILS__: false,
            }),
            manifest,
        ],
    };
};
