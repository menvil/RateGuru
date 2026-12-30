// The administration's own scripts, loaded on every admin page by the panel (AdminPanelProvider) as the admin theme
// is: the Alpine components its kit draws with, and the lock that keeps the page still under its dialogs and drawers.
// A page's x-data names a component and passes it the page's data; what it does is here, never in the page.
//
// A module runs once the page is parsed, after Livewire's own script has set window.Alpine and before
// DOMContentLoaded, when Livewire starts Alpine: so every component is registered before Alpine draws the page.
import { combobox } from './combobox.js';
import { dateRangeField } from './date-range-field.js';
import { dateTimeField } from './date-time-field.js';
import { filterDropdown } from './filter-dropdown.js';
import { periodPicker } from './period-picker.js';
import { rowMenu } from './row-menu.js';
import { registerScrollLock, watchScrollLock } from './scroll-lock.js';
import { sidebar } from './sidebar.js';
import { toastStack } from './toast-stack.js';

const register = (Alpine) => {
    registerScrollLock(Alpine);
    Alpine.data('rgAdminDateTimeField', dateTimeField);
    Alpine.data('rgAdminDateRangeField', dateRangeField);
    Alpine.data('rgAdminRowMenu', rowMenu);
    Alpine.data('rgAdminCombobox', combobox);
    Alpine.data('rgAdminFilterDropdown', filterDropdown);
    Alpine.data('rgAdminToastStack', toastStack);
    Alpine.data('rgAdminSidebar', sidebar);
    Alpine.data('rgAdminPeriodPicker', periodPicker);
};

window.Alpine ? register(window.Alpine) : document.addEventListener('alpine:init', () => register(window.Alpine), { once: true });

watchScrollLock();
