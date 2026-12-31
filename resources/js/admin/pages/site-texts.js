// The site texts screen's own script, loaded on that screen alone (AdminPanelProvider) beside the admin's.
import { onAlpine } from '../register.js';
import { siteTexts } from '../site-texts.js';

onAlpine((Alpine) => Alpine.data('rgAdminSiteTexts', siteTexts));
