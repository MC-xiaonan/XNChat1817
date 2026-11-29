import webpack from 'webpack';
import TerserPlugin from 'terser-webpack-plugin';
import configFactory from 'flarum-webpack-config';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
process.chdir(fileURLToPath(new URL('../js', import.meta.url)));
const config = configFactory();
config.mode = 'production';
config.devtool = false;
config.context = process.cwd();
config.optimization = { ...(config.optimization || {}), minimize: true, minimizer: [new TerserPlugin({ parallel: false, extractComments: false })] }; // No worker subprocesses.
config.externals.unshift({ mithril: 'm' });
config.output.path = path.resolve('dist');
await new Promise((resolve, reject) => {
  const compiler = webpack(config);
  compiler.run((error, stats) => {
    compiler.close(closeError => {
      if (error || closeError) return reject(error || closeError);
      if (!stats) return reject(new Error('Flarum frontend build returned no statistics'));
      console.log(stats.toString({ colors: false, modules: false, chunks: false }));
      if (stats.hasErrors()) reject(new Error('Flarum frontend build failed'));
      else resolve();
    });
  });
});
