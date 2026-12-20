@php
  $s = $statement;
  $tz = config('app.timezone');
@endphp
<!DOCTYPE html>
@php
  $rtl = app()->getLocale() !== 'en';
  $start = $rtl ? 'right' : 'left';
  $end = $rtl ? 'left' : 'right';
@endphp
<html lang="{{ app()->getLocale() }}" dir="{{ $rtl ? 'rtl' : 'ltr' }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ __('كشف حساب') }} {{ $customer->name }} — {{ $company['name'] }}</title>
<style>
  * { box-sizing: border-box; }
  html { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
  @page { size: A4; margin: 12mm; }
  body { margin: 0; font-family: system-ui, -apple-system, "Segoe UI", Tahoma, sans-serif; color: #0f1111; font-size: 12.5px; line-height: 1.5; }
  @media screen { body { max-width: 210mm; margin: 16px auto; padding: 12mm; outline: 1px solid #d5d9d9; } }
  h1, h2, p { margin: 0; }
  .ltr { direction: ltr; unicode-bidi: isolate; }
  .head { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; padding-bottom: 10px; border-bottom: 3px solid #0f1111; }
  .co { font-size: 20px; font-weight: 800; }
  .muted { color: #565959; }
  .chip { display: inline-block; padding: 4px 12px; background: #0f1111; color: #fff; font-weight: 800; border-radius: 4px; }
  .boxes { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin: 12px 0; }
  .box { border: 1px solid #0f1111; border-radius: 6px; padding: 8px 10px; }
  .box h2 { font-size: 12px; margin-bottom: 4px; padding-bottom: 4px; border-bottom: 1px solid #d5d9d9; }
  .kv { display: flex; justify-content: space-between; gap: 8px; }
  .kv b { font-weight: 700; }
  .sum { display: grid; grid-template-columns: repeat(4, 1fr); border: 1px solid #0f1111; border-radius: 6px; overflow: hidden; margin-bottom: 12px; }
  .sum div { padding: 8px 10px; }
  .sum div + div { border-inline-start: 1px solid #0f1111; }
  .sum span { display: block; font-size: 11px; color: #565959; }
  .sum b { font-size: 15px; }
  .sum .due { background: #0f1111; color: #fff; }
  .sum .due span { color: #ddd; }
  table { width: 100%; border-collapse: collapse; border: 1px solid #0f1111; }
  th { background: #0f1111; color: #fff; padding: 6px 8px; text-align: start; font-size: 11.5px; }
  td { padding: 6px 8px; border-top: 1px solid #d5d9d9; vertical-align: top; }
  tbody tr:nth-child(even) td { background: #f7fafa; }
  .num { text-align: {{ $end }}; white-space: nowrap; }
  .open td { font-weight: 700; background: #f0f2f2 !important; }
  .foot { margin-top: 14px; display: flex; justify-content: space-between; color: #565959; font-size: 11px; }
</style>
</head>
<body>
  <header class="head">
    <div>
      <p class="co">{{ $company['name'] }}</p>
      @if ($company['address'])<p class="muted">{{ $company['address'] }}</p>@endif
      @if ($company['phone'])<p class="muted ltr">{{ $company['phone'] }}</p>@endif
    </div>
    <div style="text-align:{{ $end }}">
      <span class="chip">{{ __('كشف حساب عميل') }}</span>
      <p class="muted" style="margin-top:6px">{{ __('الفترة:') }} {{ $from ?: __('من البداية') }} — {{ $to ?: now($tz)->toDateString() }}</p>
    </div>
  </header>

  <section class="boxes">
    <div class="box">
      <h2>{{ __('بيانات العميل') }}</h2>
      <div class="kv"><span class="muted">{{ __('الاسم') }}</span><b>{{ $customer->name }}</b></div>
      <div class="kv"><span class="muted">{{ __('الجوال') }}</span><b class="ltr">{{ $customer->phone ?: '—' }}</b></div>
      @if ($customer->phone_alt)<div class="kv"><span class="muted">{{ __('الهاتف') }}</span><b class="ltr">{{ $customer->phone_alt }}</b></div>@endif
      @if ($customer->address)<div class="kv"><span class="muted">{{ __('العنوان') }}</span><b>{{ $customer->address }}</b></div>@endif
    </div>
    <div class="box">
      <h2>{{ __('الحساب') }}</h2>
      <div class="kv"><span class="muted">{{ __('الفرع المسجل') }}</span><b>{{ $customer->branch?->name ?? '—' }}</b></div>
      <div class="kv"><span class="muted">{{ __('الحد الائتماني') }}</span><b class="ltr">{{ $customer->credit_limit !== null ? $money($customer->credit_limit).' '.$currency : __('غير محدد') }}</b></div>
      <div class="kv"><span class="muted">{{ __('تاريخ الكشف') }}</span><b class="ltr">{{ now($tz)->format('Y-m-d H:i') }}</b></div>
    </div>
  </section>

  <section class="sum">
    <div><span>{{ __('الرصيد الافتتاحي') }}</span><b class="ltr">{{ $money($s['opening_balance']) }}</b></div>
    <div><span>{{ __('مدين (فواتير)') }}</span><b class="ltr">{{ $money($s['total_debit']) }}</b></div>
    <div><span>{{ __('دائن (دفعات ومرتجعات)') }}</span><b class="ltr">{{ $money($s['total_credit']) }}</b></div>
    <div class="due"><span>{{ __('الرصيد المستحق (:currency)', ['currency' => $currency]) }}</span><b class="ltr">{{ $money($s['closing_balance']) }}</b></div>
  </section>

  <table>
    <thead>
      <tr><th>{{ __('التاريخ') }}</th><th>{{ __('البيان') }}</th><th>{{ __('المرجع') }}</th><th class="num">{{ __('مدين') }}</th><th class="num">{{ __('دائن') }}</th><th class="num">{{ __('الرصيد') }}</th></tr>
    </thead>
    <tbody>
      <tr class="open"><td colspan="5">{{ __('رصيد افتتاحي') }}</td><td class="num">{{ $money($s['opening_balance']) }}</td></tr>
      @forelse ($s['entries'] as $e)
        <tr>
          <td class="ltr nowrap">{{ $e->created_at->setTimezone($tz)->format('Y-m-d H:i') }}</td>
          <td>{{ $types[$e->type] ?? $e->type }}@if ($e->notes && $e->notes !== $e->reference?->number)<br><span class="muted">{{ $e->notes }}</span>@endif</td>
          <td class="ltr">{{ $e->reference?->number ?? '—' }}</td>
          <td class="num">{{ $e->debit > 0 ? $money($e->debit) : '' }}</td>
          <td class="num">{{ $e->credit > 0 ? $money($e->credit) : '' }}</td>
          <td class="num"><b>{{ $money($e->balance_after) }}</b></td>
        </tr>
      @empty
        <tr><td colspan="6" class="muted" style="text-align:center">{{ __('لا توجد حركات في هذه الفترة') }}</td></tr>
      @endforelse
    </tbody>
  </table>

  <footer class="foot">
    <span>{{ __('طُبع بواسطة:') }} {{ $by }}</span>
    <span>{{ __('الرصيد الموجب = مستحق على العميل') }}</span>
  </footer>
</body>
</html>
