// A game's Preview's own script, loaded on that screen alone (AdminPanelProvider) beside the admin's: the game on the
// stage and Journey beside it.
import { onAlpine } from '../register.js';
import { gamePreview } from '../game-preview.js';

onAlpine((Alpine) => Alpine.data('rgAdminGamePreview', gamePreview));
