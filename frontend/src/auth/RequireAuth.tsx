import type { ReactNode } from 'react';
import { Navigate } from 'react-router-dom';
import { getSession } from './session';

/** Only signed-in users; optionally only with a given permission (from the login response). */
export function RequireAuth({ permission, children }: { permission?: string; children: ReactNode }) {
  const session = getSession();
  if (!session) return <Navigate to="/login" replace />;
  if (permission && !session.permissions[permission]) return <Navigate to="/apps" replace />;
  return <>{children}</>;
}

export function can(permission: string): boolean {
  return getSession()?.permissions[permission] === true;
}
