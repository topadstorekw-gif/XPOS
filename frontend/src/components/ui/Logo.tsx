/** XPOS mark: an X on a torn receipt. */
export function LogoMark({ size = 34 }: { size?: number }) {
  return (
    <svg className="logo__mark" width={size} height={size} viewBox="0 0 40 40" aria-hidden="true">
      <path d="M0 9a9 9 0 0 1 9-9h22a9 9 0 0 1 9 9v31l-5-4-5 4-5-4-5 4-5-4-5 4-5-4-5 4z" fill="#ff8a24" />
      <path d="M12.5 10.5l15 16M27.5 10.5l-15 16" stroke="#0b3f37" strokeWidth="5.5" strokeLinecap="round" />
    </svg>
  );
}
export function Logo({ size = 34 }: { size?: number }) {
  return <span className="logo"><LogoMark size={size} /><span className="logo__name">XPOS</span></span>;
}
