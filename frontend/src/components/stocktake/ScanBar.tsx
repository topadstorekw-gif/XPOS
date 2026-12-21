import { forwardRef, useEffect, useImperativeHandle, useRef } from 'react';
import { tt } from '../../i18n';
import { toLatinDigits } from '../../lib/latinDigits';
import { nativeBridge } from '../../utils/print';
import { fmtQty } from './labels';
import { QtyField } from './QtyField';
import type { QueueState, ScanQueue } from './scanQueue';

const MARK = { ok: '✓', again: '!', bad: '✕', info: '↺' } as const;
const touch = () => window.matchMedia?.('(pointer: coarse)').matches;

export interface ScanBarHandle { focus: () => void; submit: (code: string) => void }

/**
 * The scan field and the answer to the last scan. The field is the first input of the page and keeps the cursor: a Bluetooth / USB
 * scanner types into it, and so does the camera button of the iPhone app (it fills the focused field and presses Enter).
 * On touch screens it is focused without opening the keyboard; tapping it opens the keyboard to type a code by hand.
 */
export const ScanBar = forwardRef<ScanBarHandle, { queue: ScanQueue; state: QueueState }>(function ScanBar({ queue, state }, ref) {
  const input = useRef<HTMLInputElement>(null);
  const { last, ops, stuck } = state;
  const item = last?.itemId ? state.items[last.itemId] : undefined;

  function focus() {
    const el = input.current;
    if (!el || document.activeElement === el || document.querySelector('.dialog, .lock')) return;
    if (touch()) el.inputMode = 'none';
    el.focus({ preventScroll: true });
  }
  function submit(raw: string) {
    // digits only: an SKU may hold a comma
    const code = raw.replace(/[\u0660-\u0669\u06f0-\u06f9]/g, toLatinDigits).trim();
    if (code) queue.scan(code);
  }
  useImperativeHandle(ref, () => ({ focus, submit }));

  useEffect(() => {
    focus();
    const typing = () => /^(INPUT|SELECT|TEXTAREA)$/.test(document.activeElement?.tagName ?? '');
    const back = () => { if (!typing()) focus(); };
    // a scanner that types while a button or nothing has the focus: the first character already lands in the field
    const onKey = (e: KeyboardEvent) => { if (e.key.length === 1 && !e.ctrlKey && !e.metaKey && !e.altKey && !typing()) focus(); };
    document.addEventListener('click', back);
    document.addEventListener('keydown', onKey, true);
    window.addEventListener('focus', back);
    return () => { document.removeEventListener('click', back); document.removeEventListener('keydown', onKey, true); window.removeEventListener('focus', back); };
  }, []);

  /** the clerk taps the field to type: iOS opens the keyboard only for a new focus made in the tap */
  function openKeyboard() {
    const el = input.current;
    if (!el || el.inputMode !== 'none') return;
    el.inputMode = 'text';
    el.blur();
    el.focus();
  }

  const waiting = ops.length;
  return (
    <section className={`stk__scan${nativeBridge() ? ' is-app' : ''}`} aria-label={tt("المسح")}>
      <div className="stk__field">
        <input ref={input} className="input stk__input" type="text" dir="ltr" autoComplete="off" autoCorrect="off" autoCapitalize="off" spellCheck={false} enterKeyHint="send"
          placeholder={tt("امسح الباركود أو IMEI / السيريال")} aria-label={tt("امسح الباركود أو IMEI / السيريال")}
          onClick={openKeyboard} onBlur={(e) => { e.currentTarget.inputMode = 'text'; }}
          onKeyDown={(e) => {
            const el = e.currentTarget;
            if (e.key !== 'Enter' && !(e.key === 'Tab' && el.value.trim())) return; // some scanners end with Tab
            e.preventDefault();
            submit(el.value);
            el.value = '';
          }} />
        {waiting > 0 && <span className={`stk__pend${stuck ? ' is-stuck' : ''}`} aria-label={tt("بانتظار الإرسال: {0}", waiting)}>{waiting}</span>}
      </div>

      {/* while the queue is stuck the red panel answers instead: an old green result would read as "counted" for the new scan */}
      <div className={`stk__strip${last ? ` is-${last.tone}` : ''}`} role="status" aria-live="assertive" hidden={!!stuck && waiting > 0}>
        {last ? (
          <>
            <span key={last.id} className="stk__mark" aria-hidden="true">{MARK[last.tone]}</span>
            <div className="stk__said">
              <small>{last.label}{last.added ? <> <bdi dir="ltr">+{fmtQty(last.added)}</bdi></> : null}</small>
              <b><bdi>{last.title}</bdi></b>
              {last.text && <span><bdi>{last.text}</bdi></span>}
              {item?.tracks_imei && last.tone !== 'info' && <span>{tt("الأجهزة المعدودة: {0}", item.scanned_devices)}</span>}
            </div>
            {last.undo && <button type="button" className="btn btn--secondary btn--sm" onClick={() => queue.undo()}>{tt("تراجع")}</button>}
            {item && !item.tracks_imei && last.tone !== 'bad' && (
              <QtyField key={item.id} value={queue.shown(item)} name={last.title} waiting={queue.waitingFor(item.id)}
                onMore={() => queue.more(item)} onLess={() => queue.less(item)} onTotal={(v) => queue.total(item, v)} onCode={submit} onDone={focus} />
            )}
          </>
        ) : <span className="stk__idle">{tt("جاهز للمسح")}</span>}
      </div>

      {stuck && waiting > 0 && (
        <div className="stk__stuck" role="alert">
          <div className="stk__stuckhead">
            <div><b>{tt("لم يُرسل بعد: {0}", waiting)}</b><span>{stuck}</span></div>
            <button type="button" className="btn btn--primary btn--sm" onClick={queue.retry} disabled={state.sending}>{tt("إعادة المحاولة")}</button>
          </div>
          <ul>
            {ops.map(({ key, op }) => (
              <li key={key}>
                <span>{op.kind === 'scan' ? <bdi className="mono">{op.name ?? op.code}</bdi> : <bdi>{op.name}</bdi>}
                  {op.kind === 'scan' && op.quantity > 1 && <bdi dir="ltr"> ×{fmtQty(op.quantity)}</bdi>}
                  {op.kind === 'total' && <> = <bdi>{op.value === null ? '—' : fmtQty(op.value)}</bdi></>}
                  {op.kind === 'less' && <bdi dir="ltr"> −{fmtQty(op.quantity)}</bdi>}
                  {op.kind === 'remove' && <> · {tt("تراجع")}</>}</span>
                <button type="button" className="link-btn" onClick={() => queue.discard(key)}>{tt("تجاهل")}</button>
              </li>
            ))}
          </ul>
          <small>{tt("باقي المسح ينتظر بالترتيب ويُرسل وحده عند عودة الاتصال.")}</small>
        </div>
      )}
    </section>
  );
});
