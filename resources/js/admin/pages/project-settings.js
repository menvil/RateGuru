// Project settings' own script, loaded on that screen alone (AdminPanelProvider) beside the admin's: the draft
// compared with the installation preset, and the preset's panel.
import { onAlpine } from '../register.js';
import { projectSettings, projectSettingsPreset } from '../project-settings.js';

onAlpine((Alpine) => {
    Alpine.data('rgAdminProjectSettings', projectSettings);
    Alpine.data('rgAdminProjectSettingsPreset', projectSettingsPreset);
});
