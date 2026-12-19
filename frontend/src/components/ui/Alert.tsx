import type { ReactNode } from 'react';

interface Props {
  tone: 'error' | 'success' | 'warning';
  title?: string;
  children: ReactNode;
}

export function Alert({ tone, title, children }: Props) {
  return (
    <div className={`alert alert--${tone}`} role={tone === 'error' ? 'alert' : 'status'}>
      {title && <span className="alert__title">{title}</span>}
      <div>{children}</div>
    </div>
  );
}
