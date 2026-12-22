import { useEffect, useId, useRef, type ReactNode } from 'react';
import { tt } from '../../i18n';
import { Icon } from './Icon';

interface Props {
  title: string;
  onClose: () => void;
  children: ReactNode;
  footer?: ReactNode;
  wide?: boolean;
  xl?: boolean;
}

/** Open dialogs, oldest first: Esc closes only the top one (a picker over a form keeps the form). */
const stack: string[] = [];

/** Bordered modal sheet (bottom sheet on phones). Esc / backdrop closes. */
export function Dialog({ title, onClose, children, footer, wide, xl }: Props) {
  const id = useId();
  const ref = useRef<HTMLDivElement>(null);
  const close = useRef(onClose);
  close.current = onClose;

  useEffect(() => {
    stack.push(id);
    const box = ref.current;
    (box?.querySelector<HTMLElement>('[data-autofocus]') ?? box?.querySelector<HTMLElement>('input, select, button:not(.dialog__close)'))?.focus({ preventScroll: true });
    return () => { const i = stack.lastIndexOf(id); if (i >= 0) stack.splice(i, 1); };
  }, [id]);

  useEffect(() => {
    const onKey = (e: KeyboardEvent) => { if (e.key === 'Escape' && stack[stack.length - 1] === id) { e.stopPropagation(); close.current(); } };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [id]);

  return (
    <div className="dialog" onMouseDown={(e) => e.target === e.currentTarget && onClose()}>
      <div ref={ref} className={`dialog__box${wide ? ' dialog__box--wide' : ''}${xl ? ' dialog__box--xl' : ''}`} role="dialog" aria-modal="true" aria-labelledby={id}>
        <div className="dialog__head">
          <h2 id={id} className="dialog__title">{title}</h2>
          <button type="button" className="dialog__close" onClick={onClose} aria-label={tt("إغلاق")}><Icon name="x" size={18} /></button>
        </div>
        <div className="dialog__body">{children}</div>
        {footer && <div className="dialog__foot">{footer}</div>}
      </div>
    </div>
  );
}
