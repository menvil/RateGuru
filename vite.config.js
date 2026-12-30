import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    plugins: [
        laravel({
            // game.css, games.js and push.js load only on the pages that name them in their head (layouts.app); the
            // admin theme and the admin's scripts only on the admin panel (AdminPanelProvider).
            input: [
                'resources/css/app.css',
                'resources/css/game.css',
                'resources/js/app.js',
                'resources/js/games.js',
                'resources/js/push.js',
                'resources/css/filament/admin/theme.css',
                'resources/js/admin/admin.js',
                'resources/js/admin/pages/translation-center.js',
                'resources/js/admin/pages/site-texts.js',
                'resources/js/admin/pages/studio-plan.js',
                'resources/js/admin/pages/rating-group.js',
                'resources/js/admin/pages/push-notifications.js',
                'resources/js/admin/pages/traffic-sources.js',
                'resources/js/admin/pages/game-flow.js',
                'resources/js/admin/pages/engagement-medals.js',
                'resources/js/admin/pages/row-search.js',
                'resources/js/admin/pages/engagement-signals.js',
                'resources/js/admin/pages/game-content.js',
                'resources/js/admin/pages/game-preview.js',
                'resources/js/admin/pages/project-settings.js',
                'resources/js/admin/pages/analytics.js',
                'resources/js/admin/pages/reports.js',
                'resources/js/admin/pages/studio-sample-library.js',
                'resources/js/admin/pages/admin-ui-kit.js',
            ],
            refresh: true,
        }),
        tailwindcss(),
    ],
    experimental: {
        // A script names the ones it loads later by where it was itself loaded from: the site, or the static address
        // (docs/architecture/static-files.md).
        renderBuiltUrl: (filename, { hostType }) => (hostType === 'js' ? { relative: true } : undefined),
    },
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
