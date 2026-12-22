/** Small line icons (24 grid, drawn in the text colour). */
const PATHS = {
  search: '<circle cx="11" cy="11" r="7"/><path d="M16.500 16.500L21 21"/>',
  scan: '<path d="M4 8V5a1 1 0 0 1 1-1h3M16 4h3a1 1 0 0 1 1 1v3M20 16v3a1 1 0 0 1-1 1h-3M8 20H5a1 1 0 0 1-1-1v-3M8 8.500v7M12 8.500v7M16 8.500v7"/>',
  bell: '<path d="M6 16V11a6 6 0 0 1 12 0v5l1.500 2h-15zM10 21h4"/>',
  chev: '<path d="M7 10l5 5 5-5"/>',
  left: '<path d="M14 6l-6 6 6 6"/>',
  right: '<path d="M10 6l6 6-6 6"/>',
  plus: '<path d="M12 5v14M5 12h14"/>',
  minus: '<path d="M5 12h14"/>',
  x: '<path d="M6 6l12 12M18 6L6 18"/>',
  grid: '<rect x="4" y="4" width="6.500" height="6.500" rx="1.800"/><rect x="13.500" y="4" width="6.500" height="6.500" rx="1.800"/><rect x="4" y="13.500" width="6.500" height="6.500" rx="1.800"/><rect x="13.500" y="13.500" width="6.500" height="6.500" rx="1.800"/>',
  receipt: '<path d="M6 3h12v18l-3-2-3 2-3-2-3 2zM9.500 8h5M9.500 12h5"/>',
  drawer: '<path d="M4 10h16v9H4zM4 10l2.500-5h11L20 10M10 14.500h4"/>',
  pause: '<path d="M9 6v12M15 6v12"/>',
  tag: '<path d="M4 12V4h8l8 8-8 8z"/><circle cx="8.500" cy="8.500" r="1"/>',
  user: '<circle cx="12" cy="8" r="4"/><path d="M4.500 20c0-4 3.300-6.500 7.500-6.500s7.500 2.500 7.500 6.500"/>',
  cash: '<rect x="3" y="6" width="18" height="12" rx="2"/><circle cx="12" cy="12" r="2.700"/>',
  card: '<rect x="3" y="5.500" width="18" height="13" rx="2"/><path d="M3 10h18M7 15h3"/>',
  bank: '<path d="M4 9l8-5 8 5zM6 9v8M10 9v8M14 9v8M18 9v8M4 20h16"/>',
  phone: '<rect x="7" y="3" width="10" height="18" rx="2.500"/><path d="M11 18h2"/>',
  link: '<path d="M10 14a4 4 0 0 0 6 .4l3-3a4 4 0 0 0-5.700-5.700l-1 1M14 10a4 4 0 0 0-6-.4l-3 3a4 4 0 0 0 5.700 5.700l1-1"/>',
  split: '<path d="M12 20v-7L6 6M12 13l6-7M6 10V6h4M14 6h4v4"/>',
  edit: '<path d="M5 19l1-4L16 5l3 3L9 18z"/>',
  print: '<path d="M7 9V4h10v5M7 17H4v-8h16v8h-3M7 14h10v6H7z"/>',
  move: '<path d="M4 8h14M14 4l4 4-4 4M20 16H6M10 12l-4 4 4 4"/>',
  home: '<path d="M4 11l8-7 8 7v9h-5v-6H9v6H4z"/>',
  more: '<circle cx="5.500" cy="12" r="1.400"/><circle cx="12" cy="12" r="1.400"/><circle cx="18.500" cy="12" r="1.400"/>',
  filter: '<path d="M4 7h16M7 12h10M10 17h4"/>',
  up: '<path d="M12 19V6M6 11l6-6 6 6"/>',
  box: '<path d="M12 3l8 4.500v9L12 21l-8-4.500v-9zM4 7.500l8 4.500 8-4.500M12 12v9"/>',
  store: '<path d="M5 10v10h14V10M3.500 10L6 4h12l2.500 6zM10 20v-6h4v6"/>',
  clip: '<rect x="5" y="5" width="14" height="16" rx="2"/><path d="M9 5V3h6v2M9 12l2 2 4-4"/>',
  check: '<path d="M5 12.500l5 5L19 7"/>',
  clock: '<circle cx="12" cy="12" r="8"/><path d="M12 7.500V12l3 2"/>',
  hist: '<path d="M4 12a8 8 0 1 0 2.500-5.800M4 4v4h4M12 8v4l3 2"/>',
  trash: '<path d="M5 7h14M10 7V4h4v3M7 7l1 13h8l1-13M10.500 11v5M13.500 11v5"/>',
  sun: '<circle cx="12" cy="12" r="4"/><path d="M12 3v2M12 19v2M3 12h2M19 12h2M5.600 5.600l1.400 1.400M17 17l1.400 1.400M5.600 18.400L7 17M17 7l1.400-1.400"/>',
  moon: '<path d="M20 14.500A8 8 0 0 1 9.500 4a8 8 0 1 0 10.500 10.500z"/>',
  auto: '<circle cx="12" cy="12" r="8"/><path d="M12 4v16"/><path d="M12 4a8 8 0 0 1 0 16z" fill="currentColor"/>',
  out: '<path d="M14 4h5v16h-5M4 12h11M8 8l-4 4 4 4"/>',
  globe: '<circle cx="12" cy="12" r="8.500"/><path d="M3.500 12h17M12 3.500c5 5 5 12 0 17M12 3.500c-5 5-5 12 0 17"/>',
  refresh: '<path d="M20 12a8 8 0 1 1-2.500-5.800M20 4v4h-4"/>',
  folder: '<path d="M3 18V6a1.500 1.500 0 0 1 1.500-1.500H9L11.500 7H19.500A1.500 1.500 0 0 1 21 8.500V18a1.500 1.500 0 0 1-1.500 1.500h-15A1.500 1.500 0 0 1 3 18z"/>',
  upload: '<path d="M12 16V5M7 9.500L12 4.500l5 5M4 16v3.500h16V16"/>',
  attach: '<path d="M19 11.500l-7.500 7.500a4.500 4.500 0 0 1-6.400-6.400L13 4.800a3 3 0 0 1 4.300 4.300l-7.700 7.700a1.500 1.500 0 0 1-2.200-2.200L14.500 7.500"/>',
  file: '<path d="M6 3h8l4 4v14H6zM14 3v4h4M9 12h6M9 16h6"/>',
  lock: '<rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3M12 15v2"/>',
  alert: '<path d="M12 4l9 16H3zM12 10v4M12 17v.01"/>',
};
export type IconName = keyof typeof PATHS;

export function Icon({ name, size = 20, stroke = 2, flip }: { name: IconName; size?: number; stroke?: number; /** arrows: mirrored in left-to-right pages */ flip?: boolean }) {
  return (
    <svg className={flip ? 'icon icon--flip' : 'icon'} width={size} height={size} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={stroke} strokeLinecap="round" strokeLinejoin="round"
      aria-hidden="true" dangerouslySetInnerHTML={{ __html: PATHS[name] }} />
  );
}
