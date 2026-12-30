// The sample library's own script, loaded on that screen alone (AdminPanelProvider) beside the admin's: Add samples'
// drop zone.
import { onAlpine } from '../register.js';
import { studioSampleDropzone } from '../studio-sample-dropzone.js';

onAlpine((Alpine) => Alpine.data('rgAdminStudioSampleDropzone', studioSampleDropzone));
