import { placePanel, windowBars } from './placement.js';

// The value at a dotted `path` in `data` (feature_flags.show_comments, say), or undefined where there is none.
export function valueAtPath(data, path) {
    return path.split('.').reduce((value, key) => value?.[key], data);
}

// Whether a setting's `value` in the draft differs from the preset's, `presetValue`: compared as text, nothing as ''.
export function differsFromPreset(value, presetValue) {
    return String(value ?? '') !== String(presetValue);
}

// A setting's value as the preset's panel says it: a switch On or Off, the theme or the sort capitalised, anything
// else in quotes.
export function shownSetting(path, value) {
    if (typeof value === 'boolean') {
        return value ? 'On' : 'Off';
    }

    if (path === 'default_theme' || path === 'default_sort') {
        return String(value).charAt(0).toUpperCase() + String(value).slice(1);
    }

    return `“${value ?? ''}”`;
}

/*
 * Project settings (filament.pages.project-settings): the draft compared with the installation preset as it is typed.
 * Which of the settings the preset controls differ from it, each said as the preset has it and as the draft does, with
 * a way to put the preset's value back in the draft.
 *
 * The page passes the preset's values and the settings' labels, by path.
 */
export const projectSettings = (config) => ({
    preset: config.preset,
    presetLabels: config.presetLabels,
    valueAt(path) {
        return valueAtPath(this.$wire.data, path);
    },
    differs(path) {
        return path in this.preset && differsFromPreset(this.valueAt(path), this.preset[path]);
    },
    shown(path, value) {
        return shownSetting(path, value);
    },
    get differences() {
        return Object.keys(this.preset).filter((path) => this.differs(path));
    },
    revert(path) {
        this.$wire.set(`data.${path}`, this.preset[path], false);
    },
});

/*
 * The installation preset's button in Project settings' header (filament.pages.project-settings.preset): its panel,
 * which lists the settings that differ from it, opens under the button, or over it, as the filter menu's
 * (placePanel).
 */
export const projectSettingsPreset = () => ({
    open: false,
    upward: false,
    place(trigger, panel) {
        this.upward = placePanel(trigger, panel, windowBars());
    },
});
