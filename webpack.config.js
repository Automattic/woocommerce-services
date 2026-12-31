/* eslint-disable import/no-nodejs-modules */
const webpack = require( 'webpack' );
const path = require( 'path' );
const MiniCssExtractPlugin = require( 'mini-css-extract-plugin' );
const autoprefixer = require( 'autoprefixer' );
const customProperties = require( 'postcss-custom-properties' );
const TerserPlugin = require( 'terser-webpack-plugin' );
const os = require( 'os' );
const BundleAnalyzerPlugin = require('webpack-bundle-analyzer').BundleAnalyzerPlugin;
const MomentTimezoneDataPlugin = require( 'moment-timezone-data-webpack-plugin' );
const CssMinimizerPlugin = require( 'css-minimizer-webpack-plugin' );

const isProd = 'production' === process.env.NODE_ENV;
const isI18n = 'i18n' === process.env.NODE_ENV;
const isDev = ! isProd && ! isI18n;

const browsers = 'last 2 versions, not ie_mob 10, not ie 10';

const cssLoaders = [
	isDev ? 'style-loader' : MiniCssExtractPlugin.loader,
	{
		loader: 'css-loader',
		options: {
			esModule: false,
			// Preserve the absolute URLs that css-loader 3 left for the browser.
			url: { filter: ( url ) => ! url.startsWith( '/' ) },
		},
	},
	{
		loader: 'postcss-loader',
		options: {
			postcssOptions: {
				plugins: [
					autoprefixer( { overrideBrowserslist: browsers } ),
					customProperties( { preserve: false } ),
					{
						postcssPlugin: 'remove-resolved-custom-properties',
						// postcss-custom-properties 8 removed only `:root`/`html` declarations;
						// 15 keeps them. Remove all custom properties, including the Calypso
						// `.color-scheme.is-*` blocks that trunk also shipped, to prevent global leaks.
						// The bundle test checks that no unresolved var() references remain.
						OnceExit( root ) {
							root.walkDecls( /^--/, declaration => {
								const rule = declaration.parent;
								declaration.remove();
								if ( rule.type === 'rule' && ! rule.nodes.length ) {
									rule.remove();
								}
							} );
						},
					},
				],
			},
		},
	},
	{
		loader: 'sass-loader',
		options: {
			// dart-sass; node-sass has no build for modern Node ABIs or for arm64
			implementation: require( 'sass' ),
			sassOptions: {
				// These deprecations are all scheduled for Dart Sass 3.0, and `sass` is pinned to
				// 1.x in package.json, so none of them can break this build without a deliberate
				// major bump. They are silenced by name rather than with `quietDeps`, which would
				// also hide every other deprecation in any stylesheet reached through includePaths
				// - including this repo's own - so a new kind of deprecation still shows up.
				//
				// - import: not mechanically migratable here. The styles are scoped by nesting
				//   `@import` inside `.wp-core-ui.wp-admin .wcc-root { ... }` (style.scss, and the
				//   wrap-loader prelude below), and `@use` cannot be nested or share globals.
				// - global-builtin, color-functions: the vendored Calypso partials, including the
				//   copy of calypso-color-schemes under assets/stylesheets/vendor, call
				//   red()/green()/blue() and friends.
				// - legacy-js-api: sass-loader 10 drives dart-sass through it; not configurable.
				silenceDeprecations: [ 'import', 'global-builtin', 'color-functions', 'legacy-js-api' ],
				includePaths: [
					path.resolve( __dirname, 'client' ),
					path.resolve( __dirname, 'client', 'extensions' ),
					path.resolve( __dirname, 'assets', 'stylesheets' ),
					path.resolve( __dirname, 'client', 'calypso' ),
				],
			},
		},
	},
];

module.exports = {
	bail: ! isDev,
	context: __dirname,
	target: [ 'web', 'es5' ],
	experiments: { css: false },
	mode: isDev ? 'development' : 'production',
	devtool: isDev ? 'inline-source-map' : false,
	cache: true,
	entry: {
		'woocommerce-services': [
			'./client/provide-public-path.js',
			'./client/main.js'
		],
		'woocommerce-services-banner': [ './client/banner.js' ],
		'woocommerce-services-admin-pointers': [ './client/admin-pointers.js' ],
		'woocommerce-services-new-order-taxjar': [ './client/new-order-taxjar.js' ],
		'woocommerce-services-wcshipping-migration-admin-notice': [
			'./client/provide-public-path.js',
			'./client/wcshipping-migration-admin-notice.js'
		],
		'woocommerce-services-store-notices': [ './client/store-notices.js' ],
	},
	output: Object.assign(
			{},
			{
			path: path.join( __dirname, 'dist' ),
			hashFunction: 'sha256',
			filename: '[name]-' + process.env.npm_package_version + '.js',
			chunkFilename: 'chunks/[chunkhash].min.js',
			devtoolModuleFilenameTemplate: 'app:///[resource-path]',
		},
		isDev ? {
			publicPath: 'http://localhost:8085/'
		} : {}
	),
	optimization: {
		minimize: ! isDev,
		minimizer: [
			new TerserPlugin( {
				parallel: true,
				// Terser extracts /*! */ comments into .LICENSE.txt sidecars by
				// default; the previous config stripped comments outright, so keep dist/ as it was.
				extractComments: false,
				terserOptions: {
					parse: {
		              // We want terser to parse ecma 8 code. However, we don't want it
		              // to apply any minification steps that turns valid ecma 5 code
		              // into invalid ecma 5 code. This is why the 'compress' and 'output'
		              // sections only apply transformations that are ecma 5 safe
		              // https://github.com/facebook/create-react-app/pull/4234
		              ecma: 8,
		            },
					compress: {
		              ecma: 5,
		              warnings: false,
		              // Disabled because of an issue with Uglify breaking seemingly valid code:
		              // https://github.com/facebook/create-react-app/issues/2376
		              // Pending further investigation:
		              // https://github.com/mishoo/UglifyJS2/issues/2011
		              comparisons: false,
		              // Disabled because of an issue with Terser breaking valid code:
		              // https://github.com/facebook/create-react-app/issues/5250
		              // Pending further investigation:
		              // https://github.com/terser-js/terser/issues/120
		              inline: 2,
		            },
					keep_classnames: false,
					keep_fnames: false,
					mangle: {
						reserved: isI18n ? [ 'translate' ] : [],
						safari10: true,
					},
					output: {
						ecma: 5,
						comments: false,
						// Turned on because emoji and regex is not minified properly using default
						// https://github.com/facebook/create-react-app/issues/2488
						ascii_only: true,
					}
				},
			} ),
			new CssMinimizerPlugin( {
				minimizerOptions: {
					processorOptions: { parser: 'postcss-safe-parser' },
					preset: [ 'default', { minifyFontValues: { removeQuotes: false } } ],
				},
			} ),
		],
	},
	performance: { hints: false },
	devServer: {
		static: { directory: path.join( __dirname, 'dist' ) },
		client: { overlay: { errors: true, warnings: false } },
		allowedHosts: [ 'localhost', '127.0.0.1' ],
		headers: ( request ) => {
			const origin = request.headers.origin || '';
			return /^https?:\/\/(localhost|127\.0\.0\.1)(:\d+)?$/.test( origin ) ?
				{ 'Access-Control-Allow-Origin': origin, Vary: 'Origin' } : { Vary: 'Origin' };
		},
		hot: true,
		liveReload: false,
	},
	externals: Object.assign(
		{},
		{
			'jquery': 'jQuery',
			'cheerio': 'window',
			'react/addons': true,
			'react/lib/ExecutionEnvironment': true,
			'react/lib/ReactContext': true,
			moment: 'moment',
			lodash: 'lodash',
			// WordPress components are too heavy to extern because we only use a few components.
		},
		! isDev ? {
			// Dev mode cannot use external react-dom because HMR requires patched @hot-loader/react-dom
			react: 'React',
			'react-dom': 'ReactDOM',
		} : undefined
	),
	module: {
		rules: [
			{
				test: /\.jsx?$/,
				parser: { amd: false },
			},
			{
				test: /\.jsx?$/,
				enforce: 'pre',
				use: {
					loader: 'eslint-loader',
					options: {
						emitWarning: true,
					},
				},
				include: path.resolve( __dirname, 'client' ),
			},
			{
				test: /\.scss$/,
				include: path.resolve( __dirname, 'assets', 'stylesheets' ),
				use: cssLoaders,
			},
			{
				test: /\.scss$/,
				include: [
					path.resolve( __dirname, 'client' ),
				],
				use: cssLoaders.concat( [
					{
						loader: 'wrap-loader',
						options: {
							before: [
								"@import 'shared/utils';\n" +
								"@import 'colors';\n" +
								"@import 'vendor/calypso-color-schemes/shared/color-schemes';\n" +
								"@import '~@automattic/color-studio/dist/color-variables';\n",
								'.wp-core-ui.wp-admin .wcc-root {',
							],
							after: '}',
						},
					},
				] ),
			},
			{
				test: /\.jsx?$/,
				enforce: 'post',
				use: [
					{
						loader: 'thread-loader',
						options: {
							workers: Math.max( 2, Math.floor( os.cpus().length / 2 ) ),
						},
					},
					{
						loader: 'babel-loader',
						options: {
							configFile: path.resolve( __dirname, 'babel.config.js' ),
							cacheDirectory: true,
							cacheIdentifier: require( './tasks/babel/cache-identifier' ),
							plugins: ["react-hot-loader/babel"]
						},
					}
				],
				include: [
					path.resolve( __dirname, 'client' ),
				],
			},
			{
				test: /\.(png|jpe?g|gif|svg)$/i,
				use: [
				  {
					loader: 'file-loader',
						options: {
						outputPath: 'images',
					},
				  },
				],
			},
		],
	},
	resolve: {
		fallback: { fs: false, util: require.resolve( 'util/' ), url: require.resolve( 'url/' ) },
		extensions: [ '.json', '.js', '.jsx' ],
		modules: [
			path.resolve( __dirname, 'client' ),
			path.resolve( __dirname, 'client', 'calypso-stubs' ),
			path.resolve( __dirname, 'client', 'calypso-stubs', 'extensions' ),
			path.resolve( __dirname, 'node_modules' ),
			path.resolve( __dirname, 'client', 'extensions' ),
			path.resolve( __dirname, 'client', 'calypso' ),
		],
		symlinks: false,
		alias: {
			'react-dom': '@hot-loader/react-dom',
			'wcs-client': path.resolve( __dirname, 'client' ),
		},
	},
	plugins: [
		new webpack.ProvidePlugin( {
			'fetch': [ path.resolve( __dirname, 'client/lib/fetch.js' ), 'default' ],
			'process': 'process/browser',
		} ),
		! isDev && new MiniCssExtractPlugin( {
			filename: '[name]-' + process.env.npm_package_version + '.css',
			chunkFilename: 'chunks/[chunkhash].css'
		} ),
		new webpack.DefinePlugin( {
			'process.env.NODE_ENV': isDev ? '"development"' : '"production"',
			'typeof window': '"object"',
			global: 'window',
		} ),
		new webpack.LoaderOptionsPlugin( { minimize: ! isDev } ),
		new webpack.NormalModuleReplacementPlugin( /^path$/, 'path-browserify' ),
		new webpack.IgnorePlugin( { resourceRegExp: /^props$/ } ),
		new webpack.IgnorePlugin( { resourceRegExp: /^\.\/locale$/, contextRegExp: /moment$/ } ),
		new MomentTimezoneDataPlugin( {
			// Without an endYear the plugin bundles every future transition moment-timezone
			// ships, so a data refresh silently grows the bundle - going from 0.5.33 to
			// 0.5.48 added ~315 KB. Labels and tax records are near-term, and zones past the
			// cap fall back to their last known rule.
			startYear: 2000,
			endYear: 2040,
		} ),
		process.env.ANALYZE && new BundleAnalyzerPlugin(),
	].filter(Boolean),
};
