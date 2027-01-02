import { describe, expect, it, vi } from 'vitest';
import { load, loaded, stubAlpine } from '../support.js';

// The kit's components by the names the views' x-data give them, and the modules that make them.
const COMPONENTS = {
    rgAdminDateTimeField: ['date-time-field', 'dateTimeField'],
    rgAdminDateRangeField: ['date-range-field', 'dateRangeField'],
    rgAdminRowMenu: ['row-menu', 'rowMenu'],
    rgAdminCombobox: ['combobox', 'combobox'],
    rgAdminFilterDropdown: ['filter-dropdown', 'filterDropdown'],
    rgAdminToastStack: ['toast-stack', 'toastStack'],
    rgAdminSidebar: ['sidebar', 'sidebar'],
    rgAdminPeriodPicker: ['period-picker', 'periodPicker'],
    rgAdminNumberStepper: ['number-stepper', 'numberStepper'],
    rgAdminPagination: ['pagination', 'clientPagination'],
    rgAdminOverlay: ['overlay', 'overlay'],
    rgAdminRadioGroup: ['radio-group', 'radioGroup'],
    rgAdminTextarea: ['textarea', 'textarea'],
};

describe('the admin’s script on every admin page', () => {
    it('registers the kit’s components by the names the views use', async () => {
        const alpine = stubAlpine();

        await load('admin/admin');

        expect(Object.keys(alpine.factories).sort()).toEqual(Object.keys(COMPONENTS).sort());

        for (const [name, [module, factory]] of Object.entries(COMPONENTS)) {
            expect(alpine.factories[name]).toBe((await loaded(`admin/${module}`))[factory]);
        }
    });

    it('makes the editor’s store and the scroll lock’s directive', async () => {
        const alpine = stubAlpine();

        await load('admin/admin');

        expect(alpine.stores.adminEditor).toEqual({ changes: 0, blocked: false, saveLabel: null, leaving: false });
        expect(Object.keys(alpine.directives)).toEqual(['admin-scroll-lock']);
    });

    it('waits for Alpine where it is not there yet', async () => {
        await load('admin/admin');
        const alpine = stubAlpine();

        document.dispatchEvent(new Event('alpine:init'));

        expect(alpine.factories.rgAdminRowMenu).toBeTypeOf('function');
    });

    it('counts an editor page’s changes for its bindings, by the names they call', async () => {
        stubAlpine();

        await load('admin/admin');

        // A value only the draft has counts for a draft whose lists grow, not for one of a fixed shape.
        expect(window.rgAdminEditorChanges({ title: 'Cats', order: 4, extra: 'x' }, { title: 'Dogs', order: '4' })).toBe(1);
        expect(window.rgAdminEditorListChanges({ rounds: ['One', 'Two'] }, { rounds: ['One'] })).toBe(1);
        expect(window.rgAdminSent).toBeTypeOf('function');
    });

    it('watches the scroll lock once Livewire starts', async () => {
        stubAlpine();
        await load('admin/admin');
        const hook = vi.fn();

        window.Livewire = { hook };
        document.dispatchEvent(new Event('livewire:init'));

        expect(hook).toHaveBeenCalledWith('morphed', expect.any(Function));
    });
});
