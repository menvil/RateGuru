import { describe, expect, it } from 'vitest';
import { leaves, registerEditorStore, savedValuesChanged, valuesChanged } from '../../../resources/js/admin/editor.js';
import { stubAlpine } from '../support.js';

describe('an editor page’s unsaved changes', () => {
    it('reads every plain value of a draft by its path, as text', () => {
        expect(leaves({ title: 'Dogs', page: { title: 'Dogs', order: 4 }, flags: [true, null], note: undefined })).toEqual({
            title: 'Dogs',
            'page.title': 'Dogs',
            'page.order': '4',
            'flags.0': 'true',
            'flags.1': '',
            note: '',
        });
    });

    it('reads a value that is no object as itself', () => {
        expect(leaves(7)).toEqual({ '': '7' });
    });

    describe('a draft of a fixed shape', () => {
        const saved = { title: 'Dogs', order: 4, page: { title: 'Dogs', hidden: false } };

        it('has changed none of the saved values while they read the same as text', () => {
            expect(savedValuesChanged({ title: 'Dogs', order: '4', page: { title: 'Dogs', hidden: 'false' } }, saved)).toBe(0);
        });

        it('counts each saved value changed, nested ones one by one', () => {
            expect(savedValuesChanged({ title: 'Cats', order: 4, page: { title: 'Cats', hidden: true } }, saved)).toBe(3);
        });

        it('counts a saved value the draft no longer has, and not one only the draft has', () => {
            expect(savedValuesChanged({ title: 'Dogs', page: { title: 'Dogs', hidden: false }, extra: 'x' }, saved)).toBe(1);
        });

        it('counts nothing with no draft or nothing saved, and everything saved against no draft', () => {
            expect(savedValuesChanged(null, null)).toBe(0);
            expect(savedValuesChanged(undefined, { title: 'Dogs' })).toBe(1);
            expect(savedValuesChanged({ title: 'Dogs' }, null)).toBe(0);
        });

        it('takes a saved empty value and a missing one as the same', () => {
            expect(savedValuesChanged({}, { note: null })).toBe(0);
        });
    });

    describe('a draft whose lists grow', () => {
        const saved = { rounds: [{ name: 'One' }, { name: 'Two' }] };

        it('counts the values only the draft has too', () => {
            expect(valuesChanged({ rounds: [{ name: 'One' }, { name: 'Two' }, { name: 'Three' }] }, saved)).toBe(1);
        });

        it('counts the values only the saved copy has, and those changed', () => {
            expect(valuesChanged({ rounds: [{ name: 'Uno' }] }, saved)).toBe(2);
        });

        it('counts nothing for the same values, nor for an empty one only one side has', () => {
            expect(valuesChanged({ rounds: [{ name: 'One' }, { name: 'Two' }], note: '' }, saved)).toBe(0);
            expect(valuesChanged(null, undefined)).toBe(0);
        });
    });

    describe('the store the top bar reads', () => {
        it('is made with nothing changed and Save free', () => {
            const alpine = stubAlpine();

            registerEditorStore(window.Alpine);

            expect(alpine.stores.adminEditor).toEqual({ changes: 0, blocked: false, saveLabel: null, leaving: false });
        });

        it('is made once, a page that registers it again keeping what it holds', () => {
            const alpine = stubAlpine();
            registerEditorStore(window.Alpine);
            alpine.stores.adminEditor.changes = 3;

            registerEditorStore(window.Alpine);

            expect(alpine.stores.adminEditor.changes).toBe(3);
        });
    });
});
