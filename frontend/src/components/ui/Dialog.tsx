import { useEffect, useId, useRef, type ReactNode } from 'react';

interface Props {
  title: string;
  onClose: () => void;
  children: ReactNode;
  footer?: ReactNode;
  wide?: boolean;
  xl?: boolean;
}

/** Bordered modal sheet (bottom sheet on phones). Esc / backdrop closes. */
export function Dialog({ title, onClose, children, footer, wide, xl }: Props) {
  const id = useId();
  const ref = useRef<HTMLDivElement>(null);

  useEffect(() => {
    const onKey = (e: KeyboardEvent) => e.key === 'Escape' && onClose();
    window.addEventListener('keydown', onKey);
    const box = ref.current;
    (box?.querySelector<HTMLElement>('[data-autofocus]') ?? box?.querySelector<HTMLElement>('input, select, button:not(.dialog__close)'))?.focus({ preventScroll: true });
    return () => window.removeEventListener('keydown', onKey);
  }, [onClose]);

  return (
    <div className="dialog" onMouseDown={(e) => e.target === e.currentTarget && onClose()}>
      <div ref={ref} className={`dialog__box${wide ? ' dialog__box--wide' : ''}${xl ? ' dialog__box--xl' : ''}`} role="dialog" aria-modal="true" aria-labelledby={id}>
        <div className="dialog__head">
          <h2 id={id} className="dialog__title">{title}</h2>
          <button type="button" className="dialog__close" onClick={onClose} aria-label="إغلاق">✕</button>
        </div>
        <div className="dialog__body">{children}</div>
        {footer && <div className="dialog__foot">{footer}</div>}
      </div>
    </div>
  );
}
