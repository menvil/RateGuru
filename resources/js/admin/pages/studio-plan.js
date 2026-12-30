// A publication's editor's own script, loaded on that screen alone (AdminPanelProvider) beside the admin's.
import { onAlpine } from '../register.js';
import { registerStudioPlanStores, studioAuthorPicker, studioMedia } from '../studio-plan.js';

onAlpine((Alpine) => {
    registerStudioPlanStores(Alpine);
    Alpine.data('rgAdminStudioAuthorPicker', studioAuthorPicker);
    Alpine.data('rgAdminStudioMedia', studioMedia);
});
