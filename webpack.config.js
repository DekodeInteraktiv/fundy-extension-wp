const defaultConfig = require('@wordpress/scripts/config/webpack.config');

module.exports = {
	...defaultConfig,
	entry: () => ({
		...defaultConfig.entry(),
		'sentinel/index': './src/sentinel/index.js',
	}),
};
