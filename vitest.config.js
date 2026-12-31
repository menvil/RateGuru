import { fileURLToPath } from 'node:url';
import { defineConfig } from 'vitest/config';

// The site's own scripts (resources/js) tested in a browser jsdom stands in for: tests/js. Apart from vite.config.js,
// so that a test run builds nothing and needs no PHP dependency.
export default defineConfig({
    resolve: {
        // Livewire's bundle comes with its PHP package, which a test run does not install.
        alias: [{ find: /^.*\/vendor\/livewire\/livewire\/dist\/livewire\.js$/, replacement: fileURLToPath(new URL('./tests/js/stubs/livewire.js', import.meta.url)) }],
    },
    test: {
        environment: 'jsdom',
        include: ['tests/js/**/*.test.js'],
        setupFiles: ['tests/js/setup.js'],
        coverage: {
            provider: 'v8',
            include: ['resources/js/**/*.js'],
            // Being rebuilt now — the feed and its cards — and tested with that work: counted from the change that
            // brings their tests.
            exclude: ['resources/js/endless-feed.js', 'resources/js/card-voting.js'],
            reporter: ['text', 'json-summary'],
            reportsDirectory: 'coverage/js',
            // CI fails a change that takes coverage under these. Keyed by glob: numbers at this level Vitest checks
            // against every file, the admin's included, whatever a glob holds those to.
            thresholds: {
                // The site's scripts outside the admin, taken together: what they have reached, rounded down. Raised
                // as tests are added, never lowered.
                '!resources/js/admin/**': {
                    statements: 96,
                    branches: 90,
                    functions: 95,
                    lines: 97,
                },
                // The admin's scripts, each file on its own, so that one well tested never makes up for another: a
                // floor for every one of them, a new one included.
                'resources/js/admin/**': {
                    perFile: true,
                    lines: 80,
                    branches: 80,
                },
            },
        },
    },
});
