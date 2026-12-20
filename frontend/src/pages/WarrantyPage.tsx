import { Link } from 'react-router-dom';
import { AppHeader } from '../components/layout/AppHeader';
import { WarrantyLookup } from '../components/warranty/WarrantyLookup';

/** استعلام الضمان: by phone or IMEI / serial — no paper invoice needed. */
export function WarrantyPage() {
  return (
    <div className="app">
      <AppHeader title="استعلام الضمان" back={<Link to="/apps" className="appbar__back" aria-label="رجوع للتطبيقات">→</Link>} />
      <main className="sales">
        <WarrantyLookup />
      </main>
    </div>
  );
}
