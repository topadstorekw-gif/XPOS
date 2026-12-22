import { AppHeader, BackLink } from '../components/layout/AppHeader';
import { WarrantyLookup } from '../components/warranty/WarrantyLookup';
import { tt } from '../i18n';

/** استعلام الضمان: by phone or IMEI / serial — no paper invoice needed. */
export function WarrantyPage() {
  return (
    <div className="app">
      <AppHeader title={tt("استعلام الضمان")} back={<BackLink to="/apps" label={tt("رجوع للتطبيقات")} />} />
      <main className="sales">
        <WarrantyLookup hint />
      </main>
    </div>
  );
}
