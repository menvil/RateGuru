// A game's flow editor's own script, loaded on that screen alone (AdminPanelProvider) beside the admin's: the flow's
// goal over the canvas, the menu that switches between the game's flows and the steps a connector's + offers.
import { onAlpine } from '../register.js';
import { gameFlowFlows } from '../game-flow-flows.js';
import { gameFlowGoal } from '../game-flow-goal.js';
import { gameFlowInsert } from '../game-flow-insert.js';

onAlpine((Alpine) => {
    Alpine.data('rgAdminGameFlowGoal', gameFlowGoal);
    Alpine.data('rgAdminGameFlowFlows', gameFlowFlows);
    Alpine.data('rgAdminGameFlowInsert', gameFlowInsert);
});
