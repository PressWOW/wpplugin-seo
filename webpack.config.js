const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );
const path = require( 'path' );

module.exports = {
	...defaultConfig,
	entry: {
		'seo-sidebar/index': path.resolve(
			__dirname,
			'src/js/seo-sidebar/index.js'
		),
		'breadcrumb-block/index': path.resolve(
			__dirname,
			'src/js/breadcrumb-block/index.js'
		),
		'details-block/index': path.resolve(
			__dirname,
			'src/js/details-block/index.js'
		),
	},
	output: {
		...defaultConfig.output,
		path: path.resolve( __dirname, 'build' ),
		clean: false,
	},
};
