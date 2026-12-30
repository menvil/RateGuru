/*
 * The browser's half of an editor page that saves from the top bar: how
 * many of the draft's values differ from what is saved, and whether Save
 * may run, for the top bar — a component of its own, which reads them from
 * the `adminEditor` store. The page's root sets them with x-effect from its
 * $wire draft and the server's `saved` copy, so a save, a discard or a value
 * the server moved puts them back in step.
 *
 * Values compare as text, so 4 typed into a field and 4 saved are the same;
 * nested values (a page's title, a feature flag) count one by one.
 * rgAdminEditorChanges counts the saved values that changed, for a draft of
 * a fixed shape; rgAdminEditorListChanges also counts the values only the
 * draft has, for a draft whose lists grow — a game's rounds, a flow's steps.
 * The pages' bindings call them by those names, so the admin's script sets
 * them on window.
 *
 * `leaving` is set while the page goes away with nothing to keep — its draft
 * deleted — so no part of it asks before the browser leaves.
 */

// Every plain value of a draft by its path ("page.title"), as text: null and undefined as the empty text.
export function leaves(value, path = '', into = {}) {
    if (value !== null && typeof value === 'object') {
        Object.keys(value).forEach((key) => leaves(value[key], path === '' ? key : `${path}.${key}`, into));
    } else {
        into[path] = value === null || value === undefined ? '' : String(value);
    }

    return into;
}

// How many of the saved values the draft has changed.
export function savedValuesChanged(draft, saved) {
    const now = leaves(draft ?? {});
    const before = leaves(saved ?? {});

    return Object.keys(before).filter((path) => (now[path] ?? '') !== before[path]).length;
}

// How many values the draft and the saved copy differ in, those only one of them has counted too.
export function valuesChanged(draft, saved) {
    const now = leaves(draft ?? {});
    const before = leaves(saved ?? {});

    return [...new Set([...Object.keys(now), ...Object.keys(before)])]
        .filter((path) => (now[path] ?? '') !== (before[path] ?? ''))
        .length;
}

// The store the top bar reads, made once.
export function registerEditorStore(Alpine) {
    if (! Alpine.store('adminEditor')) {
        Alpine.store('adminEditor', { changes: 0, blocked: false, saveLabel: null, leaving: false });
    }
}
