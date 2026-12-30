// A game's flow editor's own script, loaded on that screen alone (AdminPanelProvider) beside the admin's: the flow's
// goal over the canvas.
import { onAlpine } from '../register.js';
import { gameFlowGoal } from '../game-flow-goal.js';

onAlpine((Alpine) => Alpine.data('rgAdminGameFlowGoal', gameFlowGoal));
