// A rating group's editor's own script, loaded on that screen alone (AdminPanelProvider) beside the admin's: its
// question's regional scales (RatingScalesEditor).
import { onAlpine } from '../register.js';
import { scaleMap, scaleRuler } from '../rating-scales.js';

onAlpine((Alpine) => {
    Alpine.data('rgAdminScaleMap', scaleMap);
    Alpine.data('rgAdminScaleRuler', scaleRuler);
});
