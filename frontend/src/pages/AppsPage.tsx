import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { branchesApi } from '../api/admin';
import type { ApiError } from '../api/client';
import { homeApi } from '../api/ops';
import { useMoney } from '../auth/company';
import { can } from '../auth/RequireAuth';
import { getSession } from '../auth/session';
import { AppGrid } from '../components/layout/AppGrid';
import { AppHeader } from '../components/layout/AppHeader';
import { AppIcon } from '../components/ui/AppIcon';
import { Icon } from '../components/ui/Icon';
import { myApps } from '../lib/myApps';
import type { HomeSummary } from '../types/ops';
import { isEn, locale, tt } from '../i18n';

type Today = NonNullable<HomeSummary['today']>;
const hourLabel = (h: number) => `${h % 12 || 12} ${h < 12 ? (isEn ? 'am' : 'ص') : (isEn ? 'pm' : 'م')}`;

/** Home: today's sales, what needs attention, and every section. */
export function AppsPage() {
  const session = getSession();
  const money = useMoney();
  const [data, setData] = useState<HomeSummary | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [branch, setBranch] = useState('');
  const [branches, setBranches] = useState<{ id: number; name: string }[]>([]);

  useEffect(() => {
    if (session?.all_branches && can('branches.view')) branchesApi.list().then(setBranches).catch(() => {});
  }, []); // eslint-disable-line react-hooks/exhaustive-deps

  useEffect(() => {
    const ac = new AbortController();
    const load = () => homeApi.get(branch || undefined, ac.signal).then((d) => { setData(d); setError(null); })
      .catch((e) => { if ((e as Error).name !== 'AbortError') setError((e as ApiError).message); });
    void load();
    const t = setInterval(load, 60000);
    window.addEventListener('focus', load);
    return () => { ac.abort(); clearInterval(t); window.removeEventListener('focus', load); };
  }, [branch]);

  const today = data?.today;
  const day = new Intl.DateTimeFormat(locale, { weekday: 'long', day: 'numeric', month: 'long' }).format(data ? new Date(`${data.date}T12:00:00`) : new Date());
  const hasApps = myApps().length > 0;

  return (
    <div className="app app--home">
      <AppHeader home />
      <section className={`hero${today ? '' : ' hero--plain'}${data && !data.attention.length ? ' hero--calm' : ''}`} aria-label={tt("ملخص اليوم")}>
        <div className="hero__in">
          <div className="hero__say">
            <div className="hero__top">
              <h1 className="hero__title">{today ? tt("مبيعات اليوم، {0}", day) : day}</h1>
              {branches.length > 1 && (
                <label className="hero__branch">
                  <Icon name="store" size={18} />
                  <select value={branch} onChange={(e) => setBranch(e.target.value)} aria-label={tt("الفرع")}>
                    <option value="">{tt("كل الأفرع")}</option>
                    {branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
                  </select>
                </label>
              )}
            </div>
            {today ? <TodayFigures today={today} money={money} /> : <p className="hero__hello">{tt("مرحباً،")} {session?.user.name}</p>}
            {error && !data && <p className="hero__error" role="alert">{error}</p>}
            <div className="hero__act">
              {can('sales.create') && <Link to="/pos" className="btn btn--primary hero__cta"><Icon name="scan" size={22} stroke={2.2} />{tt("ابدأ البيع")}</Link>}
              {data?.shift && (
                <Link to="/shifts" className="btn hero__shift"><Icon name="clock" />{data.shift.open ? tt("الوردية مفتوحة") : tt("افتح الوردية")}</Link>
              )}
            </div>
          </div>
          {today && <HourBars today={today} money={money} />}
          {data && data.attention.length > 0 && <Attention rows={data.attention} />}
        </div>
      </section>
      <main className="home">
        {hasApps ? <AppGrid /> : <p className="home__empty">{tt("لا توجد تطبيقات متاحة لصلاحياتك. تواصل مع مدير النظام.")}</p>}
      </main>
    </div>
  );
}

type M = ReturnType<typeof useMoney>;

function TodayFigures({ today, money }: { today: Today; money: M }) {
  const diff = today.net_sales - today.yesterday_same_time;
  const paid = today.methods.reduce((s, m) => s + m.total, 0);
  return (
    <>
      <p className="hero__big" dir="ltr"><span>{money.amount(today.net_sales)}</span> <small>{money.currency}</small></p>
      <p className="hero__vs">
        {Math.abs(diff) < 0.0005 ? tt("مثل أمس في نفس الوقت") : (
          <><span className={`hero__arrow${diff < 0 ? ' hero__arrow--down' : ''}`}><Icon name="up" size={19} stroke={2.6} /></span>
            {diff > 0 ? tt("أعلى من أمس بـ {0}", money.format(diff)) : tt("أقل من أمس بـ {0}", money.format(-diff))}</>
        )}
        {' · '}{tt("{0} فاتورة", today.invoices)}
        {today.returns > 0 && <>{' · '}{tt("بعد مرتجعات {0}", money.format(today.returns))}</>}
      </p>
      {paid > 0 && (
        <div className="paysplit">
          <div className="paysplit__bar" aria-hidden="true">{today.methods.map((m) => <i key={m.method} className={`pay--${m.method}`} style={{ flexGrow: m.total }} />)}</div>
          <ul className="paysplit__list">{today.methods.map((m) => <li key={m.method}><i className={`pay--${m.method}`} aria-hidden="true" />{m.label}<b>{money.amount(m.total)}</b></li>)}</ul>
        </div>
      )}
    </>
  );
}

/** Sales by hour: solid = today, dashed = yesterday's level for the hours still to come. */
function HourBars({ today, money }: { today: Today; money: M }) {
  const max = Math.max(1, ...today.hours.map((h) => Math.max(h.today, h.hour >= today.hour ? h.yesterday : 0)));
  return (
    <figure className="hours">
      <figcaption className="hours__head"><span>{tt("المبيعات بالساعة")}</span><span className="hours__key"><i aria-hidden="true" />{tt("المتوقع حسب أمس")}</span></figcaption>
      <ol className="hours__bars">
        {today.hours.map((h) => {
          const future = h.hour > today.hour;
          const now = h.hour === today.hour;
          const v = future ? h.yesterday : h.today;
          return (
            <li key={h.hour} className={`hbar${now ? ' hbar--now' : ''}${future ? ' hbar--next' : ''}${v > 0 ? '' : ' hbar--zero'}`} title={`${hourLabel(h.hour)} · ${money.format(v)}`}>
              <span className="hbar__v">{v > 0 ? money.amount(v) : ''}</span>
              <span className="hbar__fill" style={{ height: `${Math.max(2, (v / max) * 100)}%` }} />
              <span className="hbar__h">{hourLabel(h.hour)}</span>
            </li>
          );
        })}
      </ol>
    </figure>
  );
}

function Attention({ rows }: { rows: HomeSummary['attention'] }) {
  const [all, setAll] = useState(false);
  const shown = all ? rows : rows.slice(0, 4);
  return (
    <section className="todo" aria-labelledby="todo-title">
      <h2 id="todo-title" className="todo__title">{tt("يحتاج انتباهك")}</h2>
      <ul className="todo__list">
        {shown.map((r) => (
          <li key={r.key}>
            <Link to={r.link} className={`todo__row todo__row--${r.severity}`}>
              <AppIcon id={r.icon} size={46} />
              <span className="todo__text"><b>{r.title}</b>{r.body && <small dir="auto">{r.body}</small>}</span>
              <Icon name="left" size={18} flip />
            </Link>
          </li>
        ))}
      </ul>
      {rows.length > shown.length && <button type="button" className="linkbtn todo__more" onClick={() => setAll(true)}>{tt("عرض {0} تنبيهات أخرى", rows.length - shown.length)}</button>}
    </section>
  );
}
