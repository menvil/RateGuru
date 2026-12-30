// Engagement → Signals' own script, loaded on that screen alone (AdminPanelProvider) beside the admin's: the signals'
// table, filtered in the browser.
import { onAlpine } from '../register.js';
import { engagementSignals } from '../engagement-signals.js';

onAlpine((Alpine) => Alpine.data('rgAdminEngagementSignals', engagementSignals));
