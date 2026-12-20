import { tt } from '../i18n';
export interface TimezoneOption {
  value: string;
  label: string;
}

/** Most used zones for the region, shown first. */
const COMMON: [string, string][] = [
  ['Asia/Kuwait', tt("الكويت")],
  ['Asia/Riyadh', tt("السعودية - الرياض")],
  ['Asia/Dubai', tt("الإمارات - دبي")],
  ['Asia/Qatar', tt("قطر - الدوحة")],
  ['Asia/Bahrain', tt("البحرين - المنامة")],
  ['Asia/Muscat', tt("عُمان - مسقط")],
  ['Asia/Baghdad', tt("العراق - بغداد")],
  ['Asia/Amman', tt("الأردن - عمّان")],
  ['Africa/Cairo', tt("مصر - القاهرة")],
  ['Europe/Istanbul', tt("تركيا - إسطنبول")],
  ['Europe/London', tt("لندن")],
  ['UTC', tt("التوقيت العالمي UTC")],
];

function offsetOf(zone: string): string {
  try {
    const part = new Intl.DateTimeFormat('en-US', { timeZone: zone, timeZoneName: 'shortOffset' })
      .formatToParts(new Date())
      .find((p) => p.type === 'timeZoneName');
    return (part?.value ?? 'GMT').replace('GMT', 'UTC');
  } catch {
    return '';
  }
}

function allZones(): string[] {
  const intl = Intl as unknown as { supportedValuesOf?: (k: string) => string[] };
  return intl.supportedValuesOf?.('timeZone') ?? COMMON.map(([z]) => z);
}

export function timezoneGroups(): { common: TimezoneOption[]; others: TimezoneOption[] } {
  const commonSet = new Set(COMMON.map(([z]) => z));

  return {
    common: COMMON.map(([value, name]) => ({ value, label: `${name} (${offsetOf(value)})` })),
    others: allZones()
      .filter((z) => !commonSet.has(z))
      .map((value) => ({ value, label: `${value} (${offsetOf(value)})` })),
  };
}

/** Device timezone when valid, otherwise the server default. */
export function detectTimezone(fallback: string): string {
  try {
    const tz = Intl.DateTimeFormat().resolvedOptions().timeZone;
    return tz || fallback;
  } catch {
    return fallback;
  }
}
