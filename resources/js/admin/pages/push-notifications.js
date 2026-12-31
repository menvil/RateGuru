// Growth → Notifications' own script, loaded on that screen alone (AdminPanelProvider) beside the admin's: what
// subscribes this browser.
import { onAlpine } from '../register.js';
import { pushDevice } from '../push-device.js';

onAlpine((Alpine) => Alpine.data('rgAdminPushDevice', pushDevice));
