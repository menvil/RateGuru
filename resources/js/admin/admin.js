// The administration's own scripts, loaded on every admin page by the panel (AdminPanelProvider) as the admin theme
// is: the Alpine components its kit draws with, the lock that keeps the page still under its dialogs and drawers, and
// what an editor page counts its unsaved changes with. A page's x-data names a component and passes it the page's
// data; what it does is here, never in the page. A screen with a component of its own loads it beside this one, from
// pages/.
import { onAlpine } from './register.js';
import { combobox } from './combobox.js';
import { dateRangeField } from './date-range-field.js';
import { dateTimeField } from './date-time-field.js';
import { sent, watchDrawnFields } from './drawn-fields.js';
import { registerEditorStore, savedValuesChanged, valuesChanged } from './editor.js';
import { filterDropdown } from './filter-dropdown.js';
import { numberStepper } from './number-stepper.js';
import { overlay } from './overlay.js';
import { clientPagination } from './pagination.js';
import { periodPicker } from './period-picker.js';
import { radioGroup } from './radio-group.js';
import { rowMenu } from './row-menu.js';
import { registerScrollLock, watchScrollLock } from './scroll-lock.js';
import { sidebar } from './sidebar.js';
import { textarea } from './textarea.js';
import { toastStack } from './toast-stack.js';

// Called by name from the pages' own bindings.
window.rgAdminEditorChanges = savedValuesChanged;
window.rgAdminEditorListChanges = valuesChanged;
window.rgAdminSent = sent;

onAlpine((Alpine) => {
    registerScrollLock(Alpine);
    registerEditorStore(Alpine);
    Alpine.data('rgAdminDateTimeField', dateTimeField);
    Alpine.data('rgAdminDateRangeField', dateRangeField);
    Alpine.data('rgAdminRowMenu', rowMenu);
    Alpine.data('rgAdminCombobox', combobox);
    Alpine.data('rgAdminFilterDropdown', filterDropdown);
    Alpine.data('rgAdminToastStack', toastStack);
    Alpine.data('rgAdminSidebar', sidebar);
    Alpine.data('rgAdminPeriodPicker', periodPicker);
    Alpine.data('rgAdminNumberStepper', numberStepper);
    Alpine.data('rgAdminPagination', clientPagination);
    Alpine.data('rgAdminOverlay', overlay);
    Alpine.data('rgAdminRadioGroup', radioGroup);
    Alpine.data('rgAdminTextarea', textarea);
});

watchScrollLock();
watchDrawnFields();
