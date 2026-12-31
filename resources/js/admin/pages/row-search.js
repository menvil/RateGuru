// Categories', Tags' and Languages' own script, loaded on those screens alone (AdminPanelProvider) beside the admin's:
// the browser's search over their rows.
import { onAlpine } from '../register.js';
import { rowSearch } from '../row-search.js';

onAlpine((Alpine) => Alpine.data('rgAdminRowSearch', rowSearch));
