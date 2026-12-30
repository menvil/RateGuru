// Growth → Analytics' own script, loaded on that screen alone (AdminPanelProvider) beside the admin's: Overview's
// chart, and the radio groups of Retention and Site engagement.
import { onAlpine } from '../register.js';
import { analyticsChart } from '../analytics-chart.js';
import { analyticsChoice } from '../analytics-choice.js';

onAlpine((Alpine) => {
    Alpine.data('rgAdminAnalyticsChart', analyticsChart);
    Alpine.data('rgAdminAnalyticsChoice', analyticsChoice);
});
