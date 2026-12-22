import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { App } from './App';
import { installLatinDigits } from './lib/latinDigits';
import { watchForNewBuild } from './lib/freshness';
import { watchSession } from './auth/refresh';
import { applyDocumentLang } from './i18n';
import { initTheme } from './lib/theme';
import './styles/theme.css';
import './styles/components.css';
import './styles/auth.css';
import './styles/app.css';
import './styles/home.css';
import './styles/sales.css';
import './styles/customers.css';
import './styles/products.css';
import './styles/suppliers.css';
import './styles/admin.css';
import './styles/ops.css';
import './styles/store.css';
import './styles/controls.css';
import './styles/media.css';
import './styles/repairs.css';
import './styles/stocktake.css';

initTheme();
applyDocumentLang();
installLatinDigits();
watchForNewBuild();
watchSession(); // permissions added by an update show without signing out
// Inside an older XPOS app a scan button floats over the bottom of the page: keep room for it (newer apps remove this class)
if ((window as unknown as { XposNative?: unknown }).XposNative) document.documentElement.classList.add('has-fab', 'in-app');

createRoot(document.getElementById('root')!).render(
  <StrictMode>
    <App />
  </StrictMode>,
);
