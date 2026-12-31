// A game's content editor's own script, loaded on that screen alone (AdminPanelProvider) beside the admin's: the
// theme of the live preview's frame.
import { onAlpine } from '../register.js';
import { gameFrameTheme } from '../game-frame-theme.js';

onAlpine((Alpine) => Alpine.data('rgAdminGameFrameTheme', gameFrameTheme));
