// Reports' own script, loaded on that screen alone (AdminPanelProvider) beside the admin's: the chain docked beside
// the list where there is room, and J and K.
import { onAlpine } from '../register.js';
import { reports } from '../reports.js';

onAlpine((Alpine) => Alpine.data('rgAdminReports', reports));
