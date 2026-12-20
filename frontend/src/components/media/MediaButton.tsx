import { useState } from 'react';
import { createPortal } from 'react-dom';
import { can } from '../../auth/RequireAuth';
import type { MediaPick } from '../../types/media';
import { MediaPicker } from './MediaPicker';
import { tt } from '../../i18n';

/** «📁 من المجلدات» next to a field's own «من الجهاز» upload: opens the media picker, returns the chosen file(s). */
export function MediaButton({ accept, multiple, max, onPick, label = tt("📁 من المجلدات"), className = 'btn btn--secondary btn--sm', disabled }: {
  accept: 'image' | 'any'; multiple?: boolean; max?: number; onPick: (files: MediaPick[]) => void; label?: string; className?: string; disabled?: boolean;
}) {
  const [open, setOpen] = useState(false);
  if (!can('media.view')) return null;
  return (
    <>
      <button type="button" className={className} onClick={() => setOpen(true)} disabled={disabled}>{label}</button>
      {/* portal: the picker is never inside the field's <form> (its buttons must not submit it) */}
      {open && createPortal(<MediaPicker accept={accept} multiple={multiple} max={max} onPick={onPick} onClose={() => setOpen(false)} />, document.body)}
    </>
  );
}
