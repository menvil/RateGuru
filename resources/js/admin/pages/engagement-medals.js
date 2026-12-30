// Engagement → Medals' own script, loaded on that screen alone (AdminPanelProvider) beside the admin's: the medals'
// table, filtered in the browser.
import { onAlpine } from '../register.js';
import { engagementMedals } from '../engagement-medals.js';

onAlpine((Alpine) => Alpine.data('rgAdminEngagementMedals', engagementMedals));
