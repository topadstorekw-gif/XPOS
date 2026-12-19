export interface Currency {
  code: string;
  name: string;
  decimals: number;
}

/** Must match backend config('xpos.currencies'). */
export const CURRENCIES: Currency[] = [
  { code: 'KWD', name: 'دينار كويتي', decimals: 3 },
  { code: 'SAR', name: 'ريال سعودي', decimals: 2 },
  { code: 'AED', name: 'درهم إماراتي', decimals: 2 },
  { code: 'QAR', name: 'ريال قطري', decimals: 2 },
  { code: 'BHD', name: 'دينار بحريني', decimals: 3 },
  { code: 'OMR', name: 'ريال عماني', decimals: 3 },
  { code: 'USD', name: 'دولار أمريكي', decimals: 2 },
  { code: 'EUR', name: 'يورو', decimals: 2 },
  { code: 'GBP', name: 'جنيه إسترليني', decimals: 2 },
  { code: 'EGP', name: 'جنيه مصري', decimals: 2 },
  { code: 'JOD', name: 'دينار أردني', decimals: 3 },
  { code: 'IQD', name: 'دينار عراقي', decimals: 3 },
  { code: 'TRY', name: 'ليرة تركية', decimals: 2 },
];

/** Shown as quick-pick buttons */
export const QUICK_CURRENCIES = ['KWD', 'SAR', 'AED', 'QAR', 'BHD', 'OMR', 'USD'];
