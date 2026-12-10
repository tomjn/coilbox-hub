import { fileURLToPath } from 'node:url';
import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    plugins: [
        // The Laravel plugin refuses to start when CI is set, and the tests do not need it.
        !process.env.VITEST && laravel({
            input: ['resources/css/app.css', 'resources/js/app.js', 'resources/js/gallery/index.ts', 'resources/js/maps/listing.js', 'resources/js/maps/page.js', 'resources/js/games/edit.ts', 'resources/js/games/compareSuggestions.ts', 'resources/js/replays/units.ts', 'resources/js/replays/stats-grid.ts', 'resources/js/replays/side-bars.ts', 'resources/js/replays/armies.ts', 'resources/js/replays/battles.ts', 'resources/js/widgets/gamePicker.ts', 'resources/js/ops/trend.ts'],
            refresh: true,
        }),
        tailwindcss(),
    ],
    resolve: {
        alias: {
            '@/lib': fileURLToPath(new URL('./resources/js/gallery/vendor/lib', import.meta.url)),
            '@lingui/core/macro': fileURLToPath(new URL('./resources/js/gallery/shims/lingui-macro.ts', import.meta.url)),
        },
    },
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
