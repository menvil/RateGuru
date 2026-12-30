/*
 * A textarea of the kit's with a counter or presets (x-admin.ui.textarea): the length of its text, kept by its own
 * input listener as code points, as Laravel's max rule counts them, against its limit; and the text itself, so the
 * preset it holds shows as chosen. Choosing a preset puts it in the field as if it were typed.
 *
 * The field passes its text's length, its limit and its text.
 */
export const textarea = (config) => ({
    length: config.length,
    limit: config.limit,
    current: config.current,
    choose(text) {
        // Called from a preset's chip: there $el is the chip, and the field is the component's own, under $root.
        const field = this.$root.querySelector('textarea');

        field.value = text;
        field.dispatchEvent(new Event('input', { bubbles: true }));
        field.focus();
    },
});
