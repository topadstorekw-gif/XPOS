import { can } from '../auth/RequireAuth';
import { APPS } from './appModules';

/** The sections the signed-in user may open. */
export const myApps = () => APPS.filter((a) => a.permission.split('|').some((p) => can(p)));
