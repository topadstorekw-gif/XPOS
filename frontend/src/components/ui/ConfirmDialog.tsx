import { useEffect, useRef, useState, type ReactNode } from 'react';
import { Alert } from './Alert';
import { Button } from './Button';
import { Dialog } from './Dialog';
import { tt } from '../../i18n';

interface Props {
  title: string;
  /** The question itself (text or markup). */
  message: ReactNode;
  /** The action itself («حذف», «تحديث الآن»…): no generic default, the button says what it does. */
  confirmLabel: string;
  cancelLabel?: string;
  /** Shown on the confirm button while onConfirm runs (default: the confirm label + spinner). */
  busyLabel?: string;
  /** Red confirm button and focus on «إلغاء» (deletes, key resets…). */
  danger?: boolean;
  /** Extra busy flag from the caller (the box also goes busy by itself while onConfirm's promise runs). */
  busy?: boolean;
  /** Error from the caller; otherwise the message of a rejected onConfirm is shown here. */
  error?: string | null;
  /**
   * Runs on the confirm button. May return a promise: the box stays open and busy until it settles; a rejection
   * shows its message inside the box (retry or cancel). The caller closes the box (unmounts it) on success.
   */
  onConfirm: () => unknown;
  onCancel: () => void;
}

/**
 * In-page «are you sure?» box on top of Dialog. Replaces the native window.confirm dialog: the iOS app's
 * WKWebView never shows it (it answers «no» silently, so the action never ran). Esc / backdrop / ✕ = cancel
 * (ignored while busy). Bottom sheet on phones, RTL / LTR from the page direction.
 */
export function ConfirmDialog({ title, message, confirmLabel, cancelLabel = tt("إلغاء"), busyLabel, danger = false, busy: busyProp = false, error: errorProp, onConfirm, onCancel }: Props) {
  const [running, setRunning] = useState(false);
  const [failed, setFailed] = useState<string | null>(null);
  const alive = useRef(true);
  const inFlight = useRef(false); // a double tap never runs the action twice
  useEffect(() => { alive.current = true; return () => { alive.current = false; }; }, []);

  const busy = busyProp || running;
  const error = errorProp || failed;
  const cancel = () => { if (!busy && !inFlight.current) onCancel(); };

  async function go() {
    if (busy || inFlight.current) return;
    inFlight.current = true;
    setFailed(null);
    setRunning(true);
    try {
      await onConfirm();
    } catch (e) {
      const m = (e as { message?: unknown } | null)?.message;
      if (alive.current) setFailed(typeof m === 'string' && m ? m : tt("حدث خطأ غير متوقع"));
    } finally {
      inFlight.current = false;
      if (alive.current) setRunning(false);
    }
  }

  return (
    <Dialog title={title} onClose={cancel}
      footer={
        <div className="cdlg__foot">
          <Button type="button" variant="secondary" onClick={cancel} disabled={busy} data-autofocus={danger ? true : undefined}>{cancelLabel}</Button>
          <Button type="button" variant="primary" className={danger ? 'btn--danger' : ''} onClick={() => void go()} loading={busy} loadingText={busyLabel}
            data-autofocus={danger ? undefined : true}>{confirmLabel}</Button>
        </div>
      }>
      <div className="cdlg__msg">{message}</div>
      {error && <Alert tone="error">{error}</Alert>}
    </Dialog>
  );
}
