import './styles/app.css';

import { initWorkspace } from './js/workspace.js';
import { initSortMenu } from './js/sort-menu.js';
import { initPriceHistory } from './js/price-history.js';
import { initScanner } from './js/scanner.js';

document.addEventListener('DOMContentLoaded', () => {
    initWorkspace();
    initSortMenu();
    initPriceHistory();
    initScanner();
});
