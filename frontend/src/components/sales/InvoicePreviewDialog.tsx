import { useEffect, useState } from 'react';
import type { ApiError } from '../../api/client';
import { salesApi } from '../../api/sales';
import type { InvoiceFormat } from '../../types/pos';
import type { SaleRow } from '../../types/sales';
import { printHtml } from '../../utils/print';
import { Alert } from '../ui/Alert';
import { Button } from '../ui/Button';
import { Dialog } from '../ui/Dialog';
import { ScaledDoc } from '../ui/ScaledDoc';
import { tt } from '../../i18n';

interface Props {
  sale: SaleRow;
  initial?: InvoiceFormat;
  canWhatsapp: boolean;
  onWhatsapp: () => void;
  onClose: () => void;
}

/** View the server-rendered invoice (80mm / A4) and print it. */
export function InvoicePreviewDialog({ sale, initial = 'a4', canWhatsapp, onWhatsapp, onClose }: Props) {
  const [format, setFormat] = useState<InvoiceFormat>(initial);
  const [html, setHtml] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    let alive = true;
    setHtml(null);
    setError(null);
    salesApi.document(sale.id, format).then((h) => alive && setHtml(h)).catch((e) => alive && setError((e as ApiError).message));
    return () => { alive = false; };
  }, [sale.id, format]);

  return (
    <Dialog title={tt("فاتورة {0}", sale.number)} onClose={onClose} xl
      footer={
        <div className="preview__foot">
          <Button data-autofocus disabled={!html} onClick={() => html && printHtml(html)}>{tt("طباعة")} {format === 'a4' ? 'A4' : '80mm'}</Button>
          {canWhatsapp && <Button variant="secondary" onClick={onWhatsapp}>{tt("إرسال واتساب")}</Button>}
        </div>
      }>
      <div className="seg preview__seg" role="radiogroup" aria-label={tt("صيغة الفاتورة")}>
        <button type="button" role="radio" aria-checked={format === 'a4'} className="seg__btn" onClick={() => setFormat('a4')}>A4</button>
        <button type="button" role="radio" aria-checked={format === '80mm'} className="seg__btn" onClick={() => setFormat('80mm')}>{tt("حراري 80mm")}</button>
      </div>
      {error && <Alert tone="error">{error}</Alert>}
      <div className={`preview preview--${format}`} aria-busy={!html}>
        {html ? <ScaledDoc title={tt("معاينة الفاتورة {0}", sale.number)} html={html} width={format === 'a4' ? 820 : 340} /> : !error && <p className="preview__loading">{tt("جارٍ تجهيز الفاتورة…")}</p>}
      </div>
    </Dialog>
  );
}
