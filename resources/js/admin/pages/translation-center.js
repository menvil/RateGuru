// Translation Center's own script, loaded on that screen alone (AdminPanelProvider) beside the admin's.
import { onAlpine } from '../register.js';
import { translationCenter } from '../translation-center.js';

onAlpine((Alpine) => Alpine.data('rgAdminTranslationCenter', translationCenter));
