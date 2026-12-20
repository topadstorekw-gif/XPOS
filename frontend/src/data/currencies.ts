import { tt } from '../i18n';
export interface Currency {
  code: string;
  name: string;
  decimals: number;
}

/** Must match backend config('xpos.currencies'). */
export const CURRENCIES: Currency[] = [
  { code: 'KWD', name: tt("دينار كويتي"), decimals: 3 },
  { code: 'SAR', name: tt("ريال سعودي"), decimals: 2 },
  { code: 'AED', name: tt("درهم إماراتي"), decimals: 2 },
  { code: 'QAR', name: tt("ريال قطري"), decimals: 2 },
  { code: 'BHD', name: tt("دينار بحريني"), decimals: 3 },
  { code: 'OMR', name: tt("ريال عماني"), decimals: 3 },
  { code: 'USD', name: tt("دولار أمريكي"), decimals: 2 },
  { code: 'EUR', name: tt("يورو"), decimals: 2 },
  { code: 'GBP', name: tt("جنيه إسترليني"), decimals: 2 },
  { code: 'EGP', name: tt("جنيه مصري"), decimals: 2 },
  { code: 'JOD', name: tt("دينار أردني"), decimals: 3 },
  { code: 'IQD', name: tt("دينار عراقي"), decimals: 3 },
  { code: 'TRY', name: tt("ليرة تركية"), decimals: 2 },
];

/** Shown as quick-pick buttons */
export const QUICK_CURRENCIES = ['KWD', 'SAR', 'AED', 'QAR', 'BHD', 'OMR', 'USD'];
