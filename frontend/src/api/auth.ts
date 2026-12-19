import { request } from './client';
import type { AuthSession, LoginPayload } from '../types/auth';

export const authApi = {
  /** POST /auth/login */
  login: (payload: LoginPayload) => request<AuthSession>('/auth/login', { method: 'POST', body: payload, auth: false }),

  /** POST /auth/logout */
  logout: () => request<null>('/auth/logout', { method: 'POST' }),
};
