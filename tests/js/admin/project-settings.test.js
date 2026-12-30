import { describe, expect, it, vi } from 'vitest';
import { differsFromPreset, projectSettings, projectSettingsPreset, shownSetting, valueAtPath } from '../../../resources/js/admin/project-settings.js';
import { box, component, html, sized } from '../support.js';

// The installation preset as Project settings passes it, by path.
const PRESET = { site_name: 'RateGuru', default_theme: 'dark', 'feature_flags.show_comments': true };

function settings(data) {
    const $wire = { data, set: vi.fn() };

    return { page: component(projectSettings({ preset: PRESET, presetLabels: { site_name: 'Site name' } }), { $wire }), $wire };
}

describe('Project settings against the installation preset', () => {
    it('reads a value by its dotted path, nothing where there is none', () => {
        const data = { feature_flags: { show_comments: false }, site_name: 'X' };

        expect(valueAtPath(data, 'feature_flags.show_comments')).toBe(false);
        expect(valueAtPath(data, 'site_name')).toBe('X');
        expect(valueAtPath(data, 'missing.deeper')).toBeUndefined();
    });

    it('compares a value with the preset’s as text, nothing as empty', () => {
        expect(differsFromPreset(4, '4')).toBe(false);
        expect(differsFromPreset(null, '')).toBe(false);
        expect(differsFromPreset(undefined, 'x')).toBe(true);
        expect(differsFromPreset(false, true)).toBe(true);
    });

    it.each([
        ['feature_flags.show_comments', true, 'On'],
        ['feature_flags.show_comments', false, 'Off'],
        ['default_theme', 'dark', 'Dark'],
        ['default_sort', 'new', 'New'],
        ['site_name', 'RateGuru', '“RateGuru”'],
        ['site_name', null, '“”'],
    ])('says %s set to %o as %s', (path, value, text) => {
        expect(shownSetting(path, value)).toBe(text);
        expect(settings({}).page.shown(path, value)).toBe(text);
    });

    it('lists the settings the preset controls that the draft changed', () => {
        const { page } = settings({ site_name: 'RateGuru', default_theme: 'light', feature_flags: { show_comments: false }, other: 'x' });

        expect(page.differences).toEqual(['default_theme', 'feature_flags.show_comments']);
        expect(page.valueAt('default_theme')).toBe('light');
        expect(page.differs('other')).toBe(false);
    });

    it('lists none while the draft is the preset', () => {
        expect(settings({ site_name: 'RateGuru', default_theme: 'dark', feature_flags: { show_comments: true } }).page.differences).toEqual([]);
    });

    it('puts the preset’s value back in the draft without a request', () => {
        const { page, $wire } = settings({ default_theme: 'light' });

        page.revert('default_theme');

        expect($wire.set).toHaveBeenCalledWith('data.default_theme', 'dark', false);
    });

    it('opens the preset’s panel under its button, or over it near the window’s foot', () => {
        const preset = component(projectSettingsPreset());
        const trigger = html('<button></button>');
        const panel = sized(html('<div></div>'), { offsetHeight: 300 });

        trigger.getBoundingClientRect = box({ top: 100, bottom: 130 });
        preset.place(trigger, panel);
        expect([preset.open, preset.upward, panel.style.maxHeight]).toEqual([false, false, '622px']);

        trigger.getBoundingClientRect = box({ top: 600, bottom: 630 });
        preset.place(trigger, panel);
        expect(preset.upward).toBe(true);
    });
});
