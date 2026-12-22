import { useState } from 'react';
import { setTheme, themeMode, type ThemeMode } from '../../lib/theme';
import { Icon, type IconName } from '../ui/Icon';
import { tt } from '../../i18n';

const MODES: [ThemeMode, string, IconName][] = [['auto', tt("تلقائي"), 'auto'], ['light', tt("نهاري"), 'sun'], ['dark', tt("ليلي"), 'moon']];

/** Light / dark / like the device. Saved on this device. */
export function ThemeSwitch() {
  const [mode, setMode] = useState(themeMode);
  return (
    <div className="seg themesw" role="radiogroup" aria-label={tt("المظهر")}>
      {MODES.map(([m, label, icon]) => (
        <button key={m} type="button" role="radio" aria-checked={mode === m} className="seg__btn themesw__btn" onClick={() => { setTheme(m); setMode(m); }}>
          <Icon name={icon} size={17} />{label}
        </button>
      ))}
    </div>
  );
}
