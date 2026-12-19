/** Envelope returned by every XPOS endpoint. */
export interface ApiSuccess<T> {
  success: true;
  message: string | null;
  data: T;
}

export interface ApiFailure {
  success: false;
  error_code: string;
  message: string;
  errors?: Record<string, string[]>;
  context?: Record<string, unknown> | null;
  license?: unknown;
}

export type FieldErrors<K extends string = string> = Partial<Record<K, string>>;
