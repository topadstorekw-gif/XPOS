import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { App } from './App';
import { installLatinDigits } from './lib/latinDigits';
import './styles/theme.css';
import './styles/components.css';
import './styles/auth.css';
import './styles/app.css';
import './styles/sales.css';
import './styles/customers.css';
import './styles/products.css';
import './styles/suppliers.css';
import './styles/admin.css';
import './styles/ops.css';
import './styles/store.css';

installLatinDigits();

createRoot(document.getElementById('root')!).render(
  <StrictMode>
    <App />
  </StrictMode>,
);
