// Growth → Analytics' own script, loaded on that screen alone (AdminPanelProvider) beside the admin's: Overview's
// chart.
import { onAlpine } from '../register.js';
import { analyticsChart } from '../analytics-chart.js';

onAlpine((Alpine) => Alpine.data('rgAdminAnalyticsChart', analyticsChart));
