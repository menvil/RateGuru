// The site's own scripts, resources/js, held to every rule below with nothing on
// record: there is no eslint-suppressions.json, and CI fails if one comes back,
// since ESLint would take whatever it records as allowed. Never make one with
// --suppress-all or --suppress-rule: fix the problem. A line that truly must
// break a rule says so where it does, naming the rule and saying why after --:
//
//   // eslint-disable-next-line compat/compat -- <why it is safe here>
//
// A directive that gives no reason, or that disables nothing, fails the run.
import comments from '@eslint-community/eslint-plugin-eslint-comments';
import js from '@eslint/js';
import compat from 'eslint-plugin-compat';
import globals from 'globals';

// What the site's scripts hang on window for the pages' markup and for one
// another: Alpine expressions, Blade's inline handlers and other modules call
// them by name. Kept as a list so a new one is chosen on purpose: a script that
// sets a window.rg* not named here fails the check below.
const siteGlobals = [
    // The administration's: the editor pages' bindings count unsaved changes with the first two, and Translation
    // Center and the site texts leave the last two for the screen drawn after a language is switched; rgAdminSent is told
    // of a value a field sends by itself (admin/drawn-fields.js).
    'rgAdminEditorChanges',
    'rgAdminEditorListChanges',
    'rgAdminSent',
    'rgAdminSiteTextsRefocus',
    'rgAdminTranslationCenterRefocus',
    'rgApp',
    'rgAskEmailStep',
    'rgAuthModal',
    'rgBrandDrawnWhole',
    'rgCardVoting',
    'rgEmailFirst',
    'rgFitHeader',
    'rgFocusWhenShown',
    'rgGameSignIn',
    'rgMountTurnstile',
    'rgNativeShare',
    'rgOpenAuthModal',
    'rgPlaceModalBelowHeader',
    'rgPush',
    'rgSetTheme',
    'rgSharePicture',
    'rgSheetSwipe',
    'rgTrafficSignal',
    'rgWriteComment',
];

const siteGlobalPattern = `/^(${siteGlobals.join('|')})$/`;
const newSiteGlobal = 'A new window.rg* global: add it to siteGlobals in eslint.config.js, or keep it inside its module.';

export default [
    {
        // The built bundle, and everything a package or a tool brings.
        ignores: ['public/**', 'vendor/**', 'node_modules/**', 'storage/**', 'bootstrap/cache/**'],
    },
    {
        files: ['resources/js/**/*.js'],
        ...js.configs.recommended,
    },
    {
        files: ['resources/js/**/*.js'],
        // The browsers the site supports, from .browserslistrc: an
        // API one of them lacks is reported where it is used.
        ...compat.configs['flat/recommended'],
    },
    {
        files: ['resources/js/**/*.js'],
        languageOptions: {
            ecmaVersion: 'latest',
            sourceType: 'module',
            globals: {
                ...globals.browser,
                ...Object.fromEntries(siteGlobals.map((name) => [name, 'readonly'])),
            },
        },
        linterOptions: {
            reportUnusedDisableDirectives: 'error',
        },
        plugins: {
            '@eslint-community/eslint-comments': comments,
        },
        rules: {
            // Every directive says why, after --. An eslint-enable only ends a
            // disable, which carries the reason.
            '@eslint-community/eslint-comments/require-description': ['error', { ignore: ['eslint-enable'] }],
            // A name that starts with _ is one the code has on purpose and does
            // not read: a callback's first argument when only the second counts,
            // or an error caught to be let go. A plain `catch {` says the same.
            'no-unused-vars': ['error', { argsIgnorePattern: '^_', caughtErrors: 'all', caughtErrorsIgnorePattern: '^_' }],
            // Set as window.rgName or as window['rgName']: the name is the property's in the one, the string's in the
            // other. window[name], with a variable, names nothing here.
            'no-restricted-syntax': [
                'error',
                {
                    selector: `AssignmentExpression > MemberExpression.left[object.name='window'][computed=false][property.name=/^rg/]:not([property.name=${siteGlobalPattern}])`,
                    message: newSiteGlobal,
                },
                {
                    selector: `AssignmentExpression > MemberExpression.left[object.name='window'][computed=true][property.type='Literal'][property.value=/^rg/]:not([property.value=${siteGlobalPattern}])`,
                    message: newSiteGlobal,
                },
            ],
        },
    },
    {
        // Inlined into each layout's head as a classic script, before the CSS, so
        // the theme is set before anything is drawn (layouts.app): no import or
        // export, and nothing a module would have.
        files: ['resources/js/theme-bootstrap.js'],
        languageOptions: {
            sourceType: 'script',
        },
    },
];
