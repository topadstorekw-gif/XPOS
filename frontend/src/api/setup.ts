import { request } from './client';
import type { SetupPayload, SetupResponse, SetupStatus } from '../types/setup';

export const setupApi = {
  /** GET /setup/status */
  status: (signal?: AbortSignal) => request<SetupStatus>('/setup/status', { auth: false, signal }),

  /** POST /setup */
  create: (payload: SetupPayload) => request<SetupResponse>('/setup', { method: 'POST', body: payload, auth: false }),
};
