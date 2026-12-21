import { PurchaseFormPage } from './pages/PurchaseFormPage';
import { PurchasesPage } from './pages/PurchasesPage';
import { SupplierProfilePage } from './pages/SupplierProfilePage';
import { SuppliersPage } from './pages/SuppliersPage';
import { BranchesPage } from './pages/BranchesPage';
import { LicenseAdminPage } from './pages/LicenseAdminPage';
import { ReportsPage } from './pages/ReportsPage';
import { UsersPage } from './pages/UsersPage';
import { ReturnsPage } from './pages/ReturnsPage';
import { ShiftsPage } from './pages/ShiftsPage';
import { AppOrdersPage } from './pages/AppOrdersPage';
import { AuditPage } from './pages/AuditPage';
import { SettingsPage } from './pages/SettingsPage';
import { WarrantyPage } from './pages/WarrantyPage';
import { UsedPage } from './pages/UsedPage';
import { RepairsPage } from './pages/RepairsPage';
import { StocktakesPage } from './pages/StocktakesPage';
import { StocktakePage } from './pages/StocktakePage';
import { useEffect, useState } from 'react';
import { BrowserRouter, Navigate, Route, Routes } from 'react-router-dom';
import { SESSION_EVENT } from './auth/refresh';
import { StorePage } from './pages/StorePage';
import { LoginPage } from './pages/LoginPage';
import { SetupPage } from './pages/SetupPage';
import { AppsPage } from './pages/AppsPage';
import { PosPage } from './pages/PosPage';
import { SalesPage } from './pages/SalesPage';
import { CustomersPage } from './pages/CustomersPage';
import { ProductsPage } from './pages/ProductsPage';
import { CustomerProfilePage } from './pages/CustomerProfilePage';
import { RequireAuth } from './auth/RequireAuth';
import { getSession } from './auth/session';
import { LicenseLockScreen } from './components/license/LicenseLockScreen';
import { UpdateBar } from './components/layout/UpdateBar';

export function App() {
  // re-render with the refreshed profile (new sections / buttons appear at once)
  const [, setRev] = useState(0);
  useEffect(() => {
    const on = () => setRev((n) => n + 1);
    window.addEventListener(SESSION_EVENT, on);
    return () => window.removeEventListener(SESSION_EVENT, on);
  }, []);

  return (
    <BrowserRouter>
      <Routes>
        <Route path="/" element={<StorePage />} />
        <Route path="/login" element={<LoginPage />} />
        <Route path="/setup" element={<SetupPage />} />
        <Route path="/apps" element={<RequireAuth><AppsPage /></RequireAuth>} />
        <Route path="/pos" element={<RequireAuth permission="sales.create"><PosPage /></RequireAuth>} />
        <Route path="/sales" element={<RequireAuth permission="sales.view"><SalesPage /></RequireAuth>} />
        <Route path="/customers" element={<RequireAuth permission="customers.view"><CustomersPage /></RequireAuth>} />
        <Route path="/customers/:id" element={<RequireAuth permission="customers.view"><CustomerProfilePage /></RequireAuth>} />
        <Route path="/products" element={<RequireAuth permission="products.view"><ProductsPage /></RequireAuth>} />
        <Route path="/used" element={<RequireAuth permission="used.view"><UsedPage /></RequireAuth>} />
        <Route path="/stocktakes" element={<RequireAuth permission="stocktake.view"><StocktakesPage /></RequireAuth>} />
        <Route path="/stocktakes/:id" element={<RequireAuth permission="stocktake.view"><StocktakePage /></RequireAuth>} />
        <Route path="/repairs" element={<RequireAuth permission="repairs.view"><RepairsPage /></RequireAuth>} />
        <Route path="/warranty" element={<RequireAuth permission="returns.view"><WarrantyPage /></RequireAuth>} />
        <Route path="/suppliers" element={<RequireAuth permission="suppliers.view"><SuppliersPage /></RequireAuth>} />
        <Route path="/suppliers/:id" element={<RequireAuth permission="suppliers.view"><SupplierProfilePage /></RequireAuth>} />
        <Route path="/purchases" element={<RequireAuth permission="purchases.view"><PurchasesPage /></RequireAuth>} />
        <Route path="/purchases/new" element={<RequireAuth permission="purchases.create"><PurchaseFormPage /></RequireAuth>} />
        <Route path="/branches" element={<RequireAuth permission="branches.view"><BranchesPage /></RequireAuth>} />
        <Route path="/users" element={<RequireAuth permission="users.view"><UsersPage /></RequireAuth>} />
        <Route path="/reports" element={<RequireAuth permission="reports.profit|reports.capital"><ReportsPage /></RequireAuth>} />
        <Route path="/license-admin" element={<RequireAuth permission="licenses.manage"><LicenseAdminPage /></RequireAuth>} />
        <Route path="/returns" element={<RequireAuth permission="returns.view"><ReturnsPage /></RequireAuth>} />
        <Route path="/shifts" element={<RequireAuth permission="cash.open_close|cash.view_all"><ShiftsPage /></RequireAuth>} />
        <Route path="/app-orders" element={<RequireAuth permission="orders.manage"><AppOrdersPage /></RequireAuth>} />
        <Route path="/audit" element={<RequireAuth permission="audit.view"><AuditPage /></RequireAuth>} />
        <Route path="/settings" element={<RequireAuth permission="settings.manage"><SettingsPage /></RequireAuth>} />
        <Route path="*" element={<Navigate to={getSession() ? '/apps' : '/login'} replace />} />
      </Routes>
      <LicenseLockScreen />
      <UpdateBar />
    </BrowserRouter>
  );
}
