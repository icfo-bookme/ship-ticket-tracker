import './bootstrap';

import Alpine from 'alpinejs';
import { initializePermissionVisibility } from './services/authorization.js';
import { initializeGlobalSaleSearch } from './components/global-sale-search.js';

window.Alpine = Alpine;

Alpine.start();

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => { initializePermissionVisibility(); initializeGlobalSaleSearch(); }, { once: true });
} else {
    initializePermissionVisibility();
    initializeGlobalSaleSearch();
}
