import { createHash } from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import { bunny } from 'laravel-vite-plugin/fonts';
import tailwindcss from '@tailwindcss/vite';

/**
 * Menyinkronkan daftar aset hasil build Vite serta hash versi cache ke public/sw.js
 * setiap kali perintah produksi (`npm run build`) selesai dijalankan.
 */
function pwaPrecacheSyncPlugin() {
    return {
        name: 'meta-umbulan-pwa-precache-sync',
        apply: 'build',
        closeBundle() {
            const swPath = path.resolve(process.cwd(), 'public/sw.js');
            const manifestPath = path.resolve(process.cwd(), 'public/build/manifest.json');
            if (!fs.existsSync(swPath) || !fs.existsSync(manifestPath)) {
                return;
            }

            const assetSet = new Set();
            const manifest = JSON.parse(fs.readFileSync(manifestPath, 'utf8'));
            for (const entry of Object.values(manifest)) {
                if (entry?.file) assetSet.add(`/build/${entry.file}`);
                if (Array.isArray(entry?.css)) {
                    entry.css.forEach((cssFile) => assetSet.add(`/build/${cssFile}`));
                }
                if (Array.isArray(entry?.assets)) {
                    entry.assets.forEach((assetFile) => assetSet.add(`/build/${assetFile}`));
                }
            }

            const fontsManifestPath = path.resolve(process.cwd(), 'public/build/fonts-manifest.json');
            if (fs.existsSync(fontsManifestPath)) {
                const fontsManifest = JSON.parse(fs.readFileSync(fontsManifestPath, 'utf8'));
                for (const fontList of Object.values(fontsManifest)) {
                    if (!Array.isArray(fontList)) continue;
                    for (const fontItem of fontList) {
                        if (fontItem?.path) {
                            assetSet.add(`/build/assets/${path.basename(fontItem.path)}`);
                        }
                    }
                }
            }

            const sortedAssets = Array.from(assetSet).sort();
            const hash = createHash('sha256');
            hash.update(JSON.stringify(sortedAssets));
            for (const staticFile of ['public/offline.html', 'public/manifest.webmanifest', 'public/pwa-register.js']) {
                const full = path.resolve(process.cwd(), staticFile);
                if (fs.existsSync(full)) {
                    hash.update(fs.readFileSync(full));
                }
            }
            const cacheVersion = `v-${hash.digest('hex').slice(0, 10)}`;

            let swSource = fs.readFileSync(swPath, 'utf8');
            swSource = swSource.replace(
                /const CACHE_VERSION = '[^']*'; \/\/ __SW_VERSION_MARKER__/,
                `const CACHE_VERSION = '${cacheVersion}'; // __SW_VERSION_MARKER__`
            );

            const formattedAssets = sortedAssets.map((url) => `    '${url}',`).join('\n');
            swSource = swSource.replace(
                /\/\*__VITE_PRECACHE_START__\*\/[\s\S]*?\/\*__VITE_PRECACHE_END__\*\//,
                `/*__VITE_PRECACHE_START__*/\n${formattedAssets}\n    /*__VITE_PRECACHE_END__*/`
            );

            fs.writeFileSync(swPath, swSource, 'utf8');
        },
    };
}

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js'],
            refresh: true,
            fonts: [
                bunny('Instrument Sans', {
                    weights: [400, 500, 600],
                }),
            ],
        }),
        tailwindcss(),
        pwaPrecacheSyncPlugin(),
    ],
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
