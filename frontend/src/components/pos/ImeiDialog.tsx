import { useState, type FormEvent } from 'react';
import { Button } from '../ui/Button';
import { Dialog } from '../ui/Dialog';
import { TextField } from '../ui/TextField';

interface Props {
  productName: string;
  taken: string[];
  onAdd: (imei: string) => void;
  onClose: () => void;
}

/** Serialized products: scan / type the IMEI of the unit being sold. The server checks it is in stock in this branch. */
export function ImeiDialog({ productName, taken, onAdd, onClose }: Props) {
  const [value, setValue] = useState('');
  const [error, setError] = useState<string>();

  function submit(e: FormEvent) {
    e.preventDefault();
    const v = value.trim();
    if (!v) return setError('يرجى إدخال IMEI');
    if (taken.includes(v)) return setError('هذا الـ IMEI مضاف بالفعل');
    onAdd(v);
  }

  return (
    <Dialog title={`IMEI — ${productName}`} onClose={onClose}>
      <form className="form" onSubmit={submit} noValidate>
        <TextField id="imei" label="رقم IMEI أو السيريال" value={value} onChange={(v) => { setValue(v); setError(undefined); }}
          error={error} required ltr inputMode="numeric" autoComplete="off" hint="امسح الباركود أو اكتب الرقم" />
        <Button type="submit" block>إضافة</Button>
      </form>
    </Dialog>
  );
}
