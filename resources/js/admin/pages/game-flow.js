// A game's flow editor's own script, loaded on that screen alone (AdminPanelProvider) beside the admin's: the flow's
// goal over the canvas and the menu that switches between the game's flows.
import { onAlpine } from '../register.js';
import { gameFlowFlows } from '../game-flow-flows.js';
import { gameFlowGoal } from '../game-flow-goal.js';

onAlpine((Alpine) => {
    Alpine.data('rgAdminGameFlowGoal', gameFlowGoal);
    Alpine.data('rgAdminGameFlowFlows', gameFlowFlows);
});
