const path = require('path');
const defaultConfig = require('@wordpress/scripts/config/webpack.config');

// The default DependencyExtractionWebpackPlugin loads react/jsx-runtime from
// WordPress (registered since 6.6, the plugin's minimum) instead of bundling it.
const plugins = defaultConfig.plugins;

// @wordpress/scripts skips the index.* fallback when block.json files are found.
// Use an async entry function so the default entries resolve AFTER --webpack-src-dir
// has set WP_SOURCE_PATH. Then explicitly add the panel entry alongside block entries.
module.exports = {
  ...defaultConfig,
  entry: async () => {
    const base = typeof defaultConfig.entry === 'function'
      ? await defaultConfig.entry()
      : defaultConfig.entry;
    return {
      ...base,
      index: path.resolve(__dirname, 'panel/js/index.tsx'),
    };
  },
  plugins,
};