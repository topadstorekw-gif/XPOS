import { useEffect, useRef, useState } from 'react';
import type { ApiError } from '../../api/client';
import { Alert } from '../ui/Alert';
import { Dialog } from '../ui/Dialog';

/** Shows a private attachment (image / PDF) fetched with the login token: expense receipts, library PDFs. */
export function AttachmentViewer({ title, load, onClose }: { title: string; load: () => Promise<Blob>; onClose: () => void }) {
  const [file, setFile] = useState<{ url: string; type: string } | null>(null);
  const [error, setError] = useState<string | null>(null);
  const loader = useRef(load); // fetched once per opening, whatever the parent re-renders

  useEffect(() => {
    let url = '';
    loader.current().then((b) => { url = URL.createObjectURL(b); setFile({ url, type: b.type }); }).catch((e) => setError((e as ApiError).message));
    return () => { if (url) URL.revokeObjectURL(url); };
  }, []);

  return (
    <Dialog title={title} onClose={onClose} wide
      footer={file && <a className="btn btn--secondary btn--block" href={file.url} download={title}>تنزيل</a>}>
      {error && <Alert tone="error">{error}</Alert>}
      {!file && !error && <p className="muted">جارٍ التحميل…</p>}
      {file && (file.type.startsWith('image/') ? <img className="attach__img" src={file.url} alt={title} /> : <iframe className="attach__pdf" src={file.url} title={title} />)}
    </Dialog>
  );
}
