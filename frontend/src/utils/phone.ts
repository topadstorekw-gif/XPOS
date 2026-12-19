/** Digits for wa.me / tel: links. Local 8-digit numbers get the default country code (Kuwait 965). */
export function intlPhone(phone: string, country = '965'): string {
  const d = phone.replace(/\D/g, '').replace(/^00/, '');
  return d.length <= 8 ? country + d : d;
}

export const waLink = (phone: string, text?: string) =>
  `https://wa.me/${intlPhone(phone)}${text ? '?text=' + encodeURIComponent(text) : ''}`;
