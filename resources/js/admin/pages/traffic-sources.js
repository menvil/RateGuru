// Traffic sources' own script, loaded on that screen alone (AdminPanelProvider) beside the admin's: the card a Sites &
// zones row's flagged visits open.
import { onAlpine } from '../register.js';
import { trafficFlaggedCell } from '../traffic-flagged-cell.js';

onAlpine((Alpine) => Alpine.data('rgAdminTrafficFlaggedCell', trafficFlaggedCell));
