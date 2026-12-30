// Growth → Analytics' own script, loaded on that screen alone (AdminPanelProvider) beside the admin's: Overview's
// chart, the radio groups of Retention and Site engagement, and the focus Funnels gives back as it draws anew.
import { onAlpine } from '../register.js';
import { analyticsChart } from '../analytics-chart.js';
import { analyticsChoice } from '../analytics-choice.js';
import { analyticsFunnels } from '../analytics-funnels.js';

onAlpine((Alpine) => {
    Alpine.data('rgAdminAnalyticsChart', analyticsChart);
    Alpine.data('rgAdminAnalyticsChoice', analyticsChoice);
    Alpine.data('rgAdminAnalyticsFunnels', analyticsFunnels);
});
