// The Dev UI kit's own script, loaded on that page alone (AdminPanelProvider) beside the admin's: its index's
// search.
import { onAlpine } from '../register.js';
import { adminUiKit } from '../admin-ui-kit.js';

onAlpine((Alpine) => Alpine.data('rgAdminUiKit', adminUiKit));
