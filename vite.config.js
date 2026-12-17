import react from '@vitejs/plugin-react';
import laravel from 'laravel-vite-plugin';
import { execSync } from 'node:child_process';
import { readFileSync, readdirSync, statSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { brotliCompressSync, gzipSync, constants as zlibConstants } from 'node:zlib';
import { defineConfig } from 'vite';

// App version shown in the UI (side navigation footer): `version` from
// package.json — bump it with `npm version patch|minor|major` — plus the short
// git commit, so a screenshot tells exactly which build a server is running.
const { version } = JSON.parse(readFileSync(new URL('./package.json', import.meta.url), 'utf-8'));
let commit = '';
try {
    commit = execSync('git rev-parse --short HEAD', { stdio: ['ignore', 'pipe', 'ignore'] })
        .toString()
        .trim();
} catch {
    // building outside a git checkout — show the version alone
}

// Writes a .br and a .gz next to every built JS/CSS/SVG/JSON file. public/.htaccess serves them
// (with Content-Encoding) to browsers that accept it, so assets go out compressed even where the
// web server's own mod_deflate/mod_brotli is off — the app's JS shrinks to roughly a quarter.
/** @returns {import('vite').Plugin} */
function precompress() {
    let outDir = '';
    let ssr = false;
    return {
        name: 'pim-precompress',
        apply: 'build',
        configResolved(config) {
            outDir = config.build.outDir;
            ssr = Boolean(config.build.ssr);
        },
        closeBundle() {
            if (ssr) return; // the SSR bundle is never sent to a browser
            /** @param {string} dir @returns {string[]} */
            const walk = (dir) =>
                readdirSync(dir).flatMap((name) => {
                    const path = join(dir, name);
                    return statSync(path).isDirectory() ? walk(path) : [path];
                });
            for (const file of walk(outDir)) {
                if (!/\.(js|css|svg|json)$/.test(file) || file.endsWith('manifest.json')) continue;
                const data = readFileSync(file);
                if (data.length < 1024) continue; // not worth an extra file
                writeFileSync(`${file}.gz`, gzipSync(data, { level: 9 }));
                writeFileSync(
                    `${file}.br`,
                    brotliCompressSync(data, {
                        params: { [zlibConstants.BROTLI_PARAM_QUALITY]: 11, [zlibConstants.BROTLI_PARAM_SIZE_HINT]: data.length },
                    }),
                );
            }
        },
    };
}

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.tsx'],
            ssr: 'resources/js/ssr.jsx',
            refresh: true,
        }),
        react(),
        precompress(),
    ],
    define: {
        __APP_VERSION__: JSON.stringify(version),
        __APP_COMMIT__: JSON.stringify(commit),
    },
    esbuild: {
        jsx: 'automatic',
    },
    build: {
        rollupOptions: {
            output: {
                // one chunk per UI language (resources/js/lib/i18n.ts loads a language's namespaces
                // together — one request instead of one per namespace)
                manualChunks(id) {
                    const locale = id.replace(/\\/g, '/').match(/\/resources\/js\/locales\/([^/]+)\/[^/]+\.json$/);
                    if (locale) return `locale-${locale[1]}`;
                },
            },
        },
    },
    // Pages are lazy-loaded and each one side-effect imports its own
    // @ui5/webcomponents-icons modules. Without scanning every page up front,
    // Vite discovers those deps only when a page is first opened, re-optimizes
    // mid-session and aborts in-flight imports with "504 Outdated Optimize Dep"
    // (e.g. the redirect to home.tsx after logout fails to load).
    optimizeDeps: {
        entries: ['resources/js/app.tsx', 'resources/js/pages/**/*.tsx'],
    },
    server: {
        host: '0.0.0.0',
        port: 2000,
        cors: true,
        hmr: {
            host: '192.168.9.32',
        },
    },
});
