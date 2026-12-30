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
            // Being rebuilt now — the feed and its cards, and the admin's scripts — and tested with that work: counted
            // from the change that brings their tests.
            exclude: ['resources/js/endless-feed.js', 'resources/js/card-voting.js', 'resources/js/admin/**'],
            reporter: ['text', 'json-summary'],
            reportsDirectory: 'coverage/js',
            // What the suite has reached, rounded down: CI fails a change that takes it lower. Raised as tests are
            // added, never lowered.
            thresholds: {
                statements: 96,
                branches: 90,
                functions: 95,
                lines: 97,
            },
        },
    },
});
