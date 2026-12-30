// A publication's editor's own script, loaded on that screen alone (AdminPanelProvider) beside the admin's.
import { onAlpine } from '../register.js';
import { studioCommentMoment, studioCommentPriority, studioParentPicker, studioPostedSpread } from '../studio-discussion.js';
import { studioOffsetField } from '../studio-offset-field.js';
import { registerStudioPlanStores, studioAuthorPicker, studioMedia } from '../studio-plan.js';

onAlpine((Alpine) => {
    registerStudioPlanStores(Alpine);
    Alpine.data('rgAdminStudioAuthorPicker', studioAuthorPicker);
    Alpine.data('rgAdminStudioMedia', studioMedia);
    Alpine.data('rgAdminStudioParentPicker', studioParentPicker);
    Alpine.data('rgAdminStudioCommentMoment', studioCommentMoment);
    Alpine.data('rgAdminStudioPostedSpread', studioPostedSpread);
    Alpine.data('rgAdminStudioCommentPriority', studioCommentPriority);
    Alpine.data('rgAdminStudioOffsetField', studioOffsetField);
});
