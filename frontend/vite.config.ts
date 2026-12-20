import { defineConfig, loadEnv, type Plugin } from 'vite';
import react from '@vitejs/plugin-react';

/**
 * Build id = this build of the web app. It is baked into the JS and written to /version.json,
 * which is never cached: a page still running an older build sees the difference and refreshes
 * itself (src/lib/freshness.ts), so a release never leaves old screens or images on a device.
 */
function versionFile(BUILD_ID: string, VERSION: string): Plugin {
  return {
    name: 'xpos-version-file',
    apply: 'build',
    generateBundle() {
      this.emitFile({ type: 'asset', fileName: 'version.json', source: JSON.stringify({ build: BUILD_ID, version: VERSION }) });
    },
  };
}

export default defineConfig(({ mode }) => {
  const env = loadEnv(mode, '.', ''); // '' = every variable, the process environment included
  const BUILD_ID = env.VITE_BUILD_ID || new Date().toISOString().replace(/\D/g, '').slice(0, 14);

  return {
    plugins: [react(), versionFile(BUILD_ID, env.XPOS_VERSION || 'dev')],
    define: { __XPOS_BUILD__: JSON.stringify(BUILD_ID) },
    server: {
      port: 5173,
      // Dev: forward /api to the Laravel backend (php artisan serve)
      proxy: { '/api': { target: env.VITE_DEV_API_PROXY || 'http://127.0.0.1:8000', changeOrigin: true } },
    },
  };
});
