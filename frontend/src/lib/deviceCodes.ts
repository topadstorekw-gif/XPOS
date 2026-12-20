/**
 * The numbers of one device, labelled for display: IMEI1, IMEI2, S/N.
 * A serial-only device is stored with imei = serial (the number used for scan / search),
 * so IMEI1 is dropped when it equals the serial — the device then reads "S/N …" once.
 */
export interface DeviceNumbers { imei?: string | null; imei2?: string | null; serial?: string | null }

export function serialOnly(d: DeviceNumbers): boolean {
  return !!d.serial && !!d.imei && d.imei.trim().toUpperCase() === d.serial.trim().toUpperCase();
}

export function deviceCodes(d: DeviceNumbers | null | undefined): { label: 'IMEI1' | 'IMEI2' | 'S/N'; value: string }[] {
  if (!d) return [];
  const out: { label: 'IMEI1' | 'IMEI2' | 'S/N'; value: string }[] = [];
  if (d.imei && !serialOnly(d)) out.push({ label: 'IMEI1', value: d.imei });
  if (d.imei2) out.push({ label: 'IMEI2', value: d.imei2 });
  if (d.serial) out.push({ label: 'S/N', value: d.serial });
  return out;
}

/** "IMEI1 … · IMEI2 … · S/N …" */
export function deviceCodesText(d: DeviceNumbers | null | undefined): string {
  return deviceCodes(d).map((c) => `${c.label} ${c.value}`).join(' · ');
}
