import { useEffect, useRef, useState } from 'react';

interface Props { html: string; title: string; width: number }

/**
 * A printable document (invoice A4 / 80mm) drawn at its real width and scaled down to fit the screen.
 * Phones (and the iPhone app, where iframes do not scroll) see the whole page instead of a cut-off corner.
 */
export function ScaledDoc({ html, title, width }: Props) {
  const box = useRef<HTMLDivElement>(null);
  const frame = useRef<HTMLIFrameElement>(null);
  const [boxW, setBoxW] = useState(0);
  const [doc, setDoc] = useState<{ w: number; h: number } | null>(null);

  useEffect(() => {
    const el = box.current;
    if (!el) return;
    const ro = new ResizeObserver(() => setBoxW(el.clientWidth));
    ro.observe(el);
    setBoxW(el.clientWidth);
    return () => ro.disconnect();
  }, []);
  useEffect(() => setDoc(null), [html]);

  function measure() {
    const d = frame.current?.contentDocument;
    if (!d) return;
    const w = Math.max(width, d.documentElement.scrollWidth, d.body?.scrollWidth ?? 0);
    const h = Math.max(d.documentElement.scrollHeight, d.body?.scrollHeight ?? 0);
    setDoc({ w, h });
  }
  function onLoad() {
    measure();
    setTimeout(measure, 300); // fonts / images
  }

  const w = doc?.w ?? width;
  const scale = boxW ? Math.min(1, boxW / w) : 1;
  return (
    <div ref={box} className="sdoc" style={{ height: doc ? Math.ceil(doc.h * scale) : '70vh' }}>
      <iframe ref={frame} title={title} srcDoc={html} onLoad={onLoad} scrolling="no"
        style={{ width: w, height: doc?.h ?? '70vh', transform: `translateX(50%) scale(${scale})` }} />
    </div>
  );
}
