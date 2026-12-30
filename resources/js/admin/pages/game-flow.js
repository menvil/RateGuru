// A game's flow editor's own script, loaded on that screen alone (AdminPanelProvider) beside the admin's: the flow's
// goal over the canvas, the menu that switches between the game's flows, the steps a connector's + offers and the
// theme of the step preview's frame.
import { onAlpine } from '../register.js';
import { gameFlowFlows } from '../game-flow-flows.js';
import { gameFlowGoal } from '../game-flow-goal.js';
import { gameFlowInsert } from '../game-flow-insert.js';
import { gameFrameTheme } from '../game-frame-theme.js';

onAlpine((Alpine) => {
    Alpine.data('rgAdminGameFlowGoal', gameFlowGoal);
    Alpine.data('rgAdminGameFlowFlows', gameFlowFlows);
    Alpine.data('rgAdminGameFlowInsert', gameFlowInsert);
    Alpine.data('rgAdminGameFrameTheme', gameFrameTheme);
});
