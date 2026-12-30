// The site's own stylesheets, resources/css. The rules are stylelint-config-standard's
// that find mistakes (an unknown property, a selector that can never match, a
// duplicate that overrides another); the ones that only choose between two ways of
// writing the same thing are off, since nothing here formats the CSS.
//
// What was already there when these rules came in is recorded, file by file and
// rule by rule, in stylelint-suppressions.json: a file may keep that many of those
// problems and no more, so new CSS is held to every rule while the old is cleaned
// up as it is touched. Stylelint keeps a suppression after its problem is fixed,
// so CI rebuilds the record and fails if it comes out smaller. Once the lint is
// clean, the record is brought up to date with
//
//   npm run lint:css -- --suppress
//
// which records whatever is there: never run it over a new problem. Fix that.

// The files that define the colour tokens. Everywhere else a colour is one of
// them, read with var(): a literal there is a colour the themes cannot change.
const tokenFiles = ['resources/css/theme.css', 'resources/css/filament/admin/tokens.css'];

const fromTokens = 'A colour outside the token files is a token, read with var(): add it to theme.css (the site) or filament/admin/tokens.css (the admin)';

// Tailwind's own at-rules (tailwindcss.com/docs/functions-and-directives).
const tailwindAtRules = ['apply', 'config', 'custom-variant', 'plugin', 'reference', 'source', 'theme', 'utility', 'variant'];

/** @type {import('stylelint').Config} */
export default {
    extends: ['stylelint-config-standard'],
    ignoreFiles: ['public/**', 'vendor/**', 'node_modules/**'],
    rules: {
        'at-rule-no-unknown': [true, { ignoreAtRules: tailwindAtRules }],
        // Tailwind reads every @import itself and puts the file in its place, so
        // one after its own at-rules (a @theme block, a @source line) is not
        // dropped as a browser would drop it.
        'no-invalid-position-at-import-rule': [true, { ignoreAtRules: tailwindAtRules }],
        // Tailwind's own at-rules take what Tailwind reads, not CSS: `@apply flex`
        // is a list of its utilities, which no browser grammar describes.
        'at-rule-prelude-no-invalid': [true, { ignoreAtRules: tailwindAtRules }],

        // Colours come from the tokens.
        'color-no-hex': [true, { message: fromTokens }],
        'color-named': ['never', { message: fromTokens }],
        // CSS names its functions in any case: RGB() is rgb(). color-mix() of tokens is not among them.
        'function-disallowed-list': [['/^rgba?$/i', '/^hsla?$/i', '/^hwb$/i', '/^(ok)?lab$/i', '/^(ok)?lch$/i', '/^color$/i'], { message: fromTokens }],

        // How a thing is written, not whether it works: off.
        'alpha-value-notation': null,
        'at-rule-empty-line-before': null,
        'color-function-alias-notation': null,
        'color-function-notation': null,
        'color-hex-length': null,
        'comment-empty-line-before': null,
        'comment-whitespace-inside': null,
        'container-name-pattern': null,
        'custom-media-pattern': null,
        'custom-property-empty-line-before': null,
        'custom-property-pattern': null,
        'declaration-block-no-redundant-longhand-properties': null,
        'declaration-empty-line-before': null,
        'font-family-name-quotes': null,
        'function-name-case': null,
        'function-url-quotes': null,
        'hue-degree-notation': null,
        'import-notation': null,
        'keyframe-selector-notation': null,
        'keyframes-name-pattern': null,
        'layer-name-pattern': null,
        'length-zero-no-unit': null,
        'lightness-notation': null,
        'media-feature-range-notation': null,
        'number-max-precision': null,
        'rule-empty-line-before': null,
        'selector-attribute-quotes': null,
        'selector-class-pattern': null,
        'selector-id-pattern': null,
        'selector-not-notation': null,
        'selector-pseudo-element-colon-notation': null,
        'selector-type-case': null,
        'shorthand-property-no-redundant-values': null,
        'value-keyword-case': null,

        // It compares a selector with any more specific one written above it,
        // whether or not the two can ever match the same element at the same
        // time: `.rg-admin-button` below the shared `:focus-visible` rule at the
        // top of the admin's components, say. Of its reports here nearly all are
        // about the order the files keep their subjects in, not a rule that loses.
        'no-descending-specificity': null,

        // These ask for a vendor prefix to go by a list of their own, not by the
        // browsers in .browserslistrc: Safari before 18 still needs
        // -webkit-backdrop-filter, and every Safari needs ::-webkit-scrollbar's
        // kin and -webkit-line-clamp. Off, so a prefix the site needs is not
        // taken out to please them.
        'at-rule-no-vendor-prefix': null,
        'media-feature-name-no-vendor-prefix': null,
        'property-no-vendor-prefix': null,
        'selector-no-vendor-prefix': null,
        'value-no-vendor-prefix': null,
    },
    overrides: [
        {
            files: tokenFiles,
            rules: {
                'color-no-hex': null,
                'color-named': null,
                'function-disallowed-list': null,
            },
        },
    ],
};
