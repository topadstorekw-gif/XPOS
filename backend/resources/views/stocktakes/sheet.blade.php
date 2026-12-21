{{-- الجرد A4. $approver = the differences report; else the blind count sheet (nothing of the system's quantities reaches this view) --}}
@php
  $rtl = app()->getLocale() !== 'en';
  $start = $rtl ? 'right' : 'left';
  $end = $rtl ? 'left' : 'right';
  $tz = config('app.timezone');
  $at = fn ($d) => $d ? $d->copy()->setTimezone($tz)->format('Y-m-d H:i') : '—';
  $totals = $doc['totals'] ?? null;
  $code = fn ($i) => $i['product']['barcode'] ?: ($i['product']['sku'] ?: '—');
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ $rtl ? 'rtl' : 'ltr' }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ __('الجرد') }} {{ $s->number }} — {{ $company['name'] }}</title>
<style>
  * { box-sizing: border-box; }
  html { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
  @page { size: A4; margin: 12mm; }
  body { margin: 0; font-family: system-ui, -apple-system, "Segoe UI", Tahoma, sans-serif; color: #0f1111; font-size: 12.5px; line-height: 1.5; }
  @media screen { body { max-width: 210mm; margin: 16px auto; padding: 12mm; outline: 1px solid #d5d9d9; } }
  h1, h2, p { margin: 0; }
  .ltr { direction: ltr; unicode-bidi: isolate; }
  .muted { color: #565959; }
  .head { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; padding-bottom: 10px; border-bottom: 3px solid #0f1111; }
  .co { font-size: 20px; font-weight: 800; }
  .chip { display: inline-block; padding: 4px 12px; background: #0f1111; color: #fff; font-weight: 800; border-radius: 4px; }
  .box { display: grid; grid-template-columns: 1fr 1fr; gap: 2px 24px; margin: 12px 0; border: 1.5px solid #0f1111; border-radius: 6px; padding: 8px 10px; }
  .kv { display: flex; justify-content: space-between; gap: 8px; }
  .kv b { font-weight: 700; }
  .sum { display: grid; grid-template-columns: repeat(4, 1fr); border: 1.5px solid #0f1111; border-radius: 6px; overflow: hidden; margin-bottom: 12px; }
  .sum div { padding: 8px 10px; }
  .sum div + div { border-inline-start: 1px solid #0f1111; }
  .sum span { display: block; font-size: 11px; color: #565959; }
  .sum b { font-size: 15px; }
  .sum small { display: block; font-size: 11px; }
  h2 { font-size: 14px; margin: 14px 0 6px; }
  table { width: 100%; border-collapse: collapse; border: 1.5px solid #0f1111; }
  thead { display: table-header-group; }
  tr { break-inside: avoid; }
  th { background: #0f1111; color: #fff; padding: 6px 8px; text-align: start; font-size: 11.5px; }
  td { padding: 6px 8px; border-top: 1px solid #d5d9d9; vertical-align: top; }
  tbody tr:nth-child(even) td { background: #f7fafa; }
  td.ltr, .sum .ltr { text-align: {{ $start }}; }
  th.num, td.num { text-align: {{ $end }}; white-space: nowrap; }
  .blank { display: inline-block; width: 22mm; height: 6mm; border: 1.5px solid #0f1111; background: #fff; }
  .sign { margin-top: 28px; display: flex; justify-content: space-between; gap: 24px; }
  .sign span { flex: 1; border-top: 1.5px solid #0f1111; padding-top: 4px; text-align: center; }
  .foot { margin-top: 14px; color: #565959; font-size: 11px; }
</style>
</head>
<body>
  <header class="head">
    <div>
      <p class="co">{{ $company['name'] }}</p>
      @if ($company['address'])<p class="muted">{{ $company['address'] }}</p>@endif
      @if ($company['phone'])<p class="muted"><span class="ltr">{{ $company['phone'] }}</span></p>@endif
    </div>
    <div style="text-align:{{ $end }}">
      <span class="chip">{{ $approver ? __('تقرير الجرد') : __('ورقة عدّ المخزون') }}</span>
      <p class="ltr" style="margin-top:6px;font-weight:800">{{ $s->number }}</p>
      <p class="muted">{{ $doc['status_label'] }}</p>
    </div>
  </header>

  <section class="box">
    <div class="kv"><span class="muted">{{ __('الفرع') }}</span><b>{{ $s->branch?->name }}</b></div>
    <div class="kv"><span class="muted">{{ __('نطاق الجرد') }}</span><b>{{ $doc['scope_label'] }}</b></div>
    <div class="kv"><span class="muted">{{ __('بدأه') }}</span><b>{{ $s->user?->name }} · <span class="ltr">{{ $at($s->created_at) }}</span></b></div>
    <div class="kv"><span class="muted">{{ __('المنتجات المعدودة') }}</span><b class="ltr">{{ $doc['progress']['counted_items'] }} / {{ $doc['progress']['items'] }}</b></div>
    <div class="kv"><span class="muted">{{ __('أُرسل للاعتماد') }}</span><b>@if ($s->submitted_at){{ $s->submittedBy?->name }} · <span class="ltr">{{ $at($s->submitted_at) }}</span>@else — @endif</b></div>
    <div class="kv"><span class="muted">{{ __('الأجهزة الممسوحة') }}</span><b class="ltr">{{ $doc['progress']['devices_scanned'] }}</b></div>
    @if ($s->approved_at)<div class="kv"><span class="muted">{{ __('اعتمده') }}</span><b>{{ $s->approvedBy?->name }} · <span class="ltr">{{ $at($s->approved_at) }}</span></b></div>@endif
    @if ($s->cancelled_at)<div class="kv"><span class="muted">{{ __('سبب الإلغاء') }}</span><b>{{ $s->cancel_reason }}</b></div>@endif
    @if ($s->notes)<div class="kv"><span class="muted">{{ __('ملاحظات') }}</span><b>{{ $s->notes }}</b></div>@endif
  </section>

  @if ($approver)
    <section class="sum">
      <div><span>{{ __('النقص') }}</span><b class="ltr">{{ $qty($totals['missing_qty']) }}</b>@isset($totals['missing_cost'])<small class="ltr">{{ $money($totals['missing_cost']) }} {{ $currency }}</small>@endisset</div>
      <div><span>{{ __('الزيادة') }}</span><b class="ltr">{{ $qty($totals['extra_qty']) }}</b>@isset($totals['extra_cost'])<small class="ltr">{{ $money($totals['extra_cost']) }} {{ $currency }}</small>@endisset</div>
      @isset($totals['net_cost'])<div><span>{{ __('صافي الفرق بالتكلفة') }}</span><b class="ltr">{{ $money($totals['net_cost']) }} {{ $currency }}</b></div>@endisset
      <div><span>{{ __('لم يُعد') }}</span><b class="ltr">{{ $totals['uncounted'] }}</b>@if ($s->uncounted_as_zero)<small>{{ __('ما لم يُعد اعتُبر صفراً') }}</small>@endif</div>
    </section>

    <h2>{{ __('الفروقات') }} ({{ $diff->count() }})</h2>
    <table>
      <thead><tr><th>{{ __('المنتج') }}</th><th>{{ __('الباركود') }}</th><th class="num">{{ __('في النظام وقت العدّ') }}</th><th class="num">{{ __('المعدود') }}</th><th class="num">{{ __('الفرق') }}</th>@if ($cost)<th class="num">{{ __('القيمة') }}</th>@endif</tr></thead>
      <tbody>
        @forelse ($diff as $i)
          <tr>
            <td>{{ $i['product']['name'] }}@if ($i['moved'])<br><b>{{ __('تحرّك مخزونه أثناء العدّ — أعد عدّه') }}</b>@endif</td>
            <td class="ltr">{{ $code($i) }}</td>
            <td class="num ltr">{{ $qty($i['system_qty']) }}</td>
            <td class="num ltr">{{ $qty($i['counted_qty']) }}</td>
            <td class="num ltr"><b>{{ $i['difference'] > 0 ? '+' : '' }}{{ $qty($i['difference']) }}</b></td>
            @if ($cost)<td class="num ltr">{{ $money($i['value']) }}</td>@endif
          </tr>
        @empty
          <tr><td colspan="6" class="muted" style="text-align:center">{{ __('لا توجد فروقات') }}</td></tr>
        @endforelse
      </tbody>
    </table>

    @if ($missing->isNotEmpty())
      <h2>{{ __('أجهزة ناقصة') }} ({{ $missing->count() }})</h2>
      <table>
        <thead><tr><th>{{ __('المنتج') }}</th><th>IMEI</th><th>{{ __('ملاحظات') }}</th>@if ($cost)<th class="num">{{ __('التكلفة') }}</th>@endif</tr></thead>
        <tbody>
          @foreach ($missing as $d)
            <tr><td>{{ $d['product']['name'] ?? '—' }}</td><td class="ltr">{{ $d['code'] }}@if ($d['serial'] && $d['serial'] !== $d['code']) · S/N {{ $d['serial'] }}@endif</td><td>{{ $d['reason_label'] }}</td>@if ($cost)<td class="num ltr">{{ $money($d['cost'] ?? 0) }}</td>@endif</tr>
          @endforeach
        </tbody>
      </table>
    @endif
  @else
    <h2>{{ __('المنتجات') }} ({{ $items->count() }})</h2>
    <table>
      <thead><tr><th>#</th><th>{{ __('المنتج') }}</th><th>{{ __('الباركود') }}</th><th class="num">{{ __('المعدود') }}</th></tr></thead>
      <tbody>
        @foreach ($items as $i)
          <tr>
            <td class="ltr">{{ $loop->iteration }}</td>
            <td>{{ $i['product']['name'] }}@if ($i['tracks_imei']) <span class="muted">({{ __('بالأجهزة') }})</span>@endif</td>
            <td class="ltr">{{ $code($i) }}</td>
            <td class="num ltr">@if ($i['counted_qty'] === null)<span class="blank"></span>@else<b>{{ $qty($i['counted_qty']) }}</b>@endif</td>
          </tr>
        @endforeach
      </tbody>
    </table>
  @endif

  @if ($unexpected->isNotEmpty())
    <h2>{{ __('أجهزة غير متوقعة') }} ({{ $unexpected->count() }})</h2>
    <table>
      <thead><tr><th>IMEI</th><th>{{ __('المنتج') }}</th><th>{{ __('السبب') }}</th></tr></thead>
      <tbody>
        @foreach ($unexpected as $d)
          <tr><td class="ltr">{{ $d['code'] }}</td><td>{{ $d['product']['name'] ?? '—' }}</td><td>{{ $d['reason_label'] }}</td></tr>
        @endforeach
      </tbody>
    </table>
  @endif

  @if ($uncounted->isNotEmpty())
    <h2>{{ __('منتجات لم تُعد') }} ({{ $uncounted->count() }})</h2>
    <table>
      <thead><tr><th>{{ __('المنتج') }}</th><th>{{ __('الباركود') }}</th><th class="num">{{ __('في النظام عند بدء الجرد') }}</th></tr></thead>
      <tbody>
        @foreach ($uncounted as $i)
          <tr><td>{{ $i['product']['name'] }}</td><td class="ltr">{{ $code($i) }}</td><td class="num ltr">{{ $qty($i['expected_qty']) }}</td></tr>
        @endforeach
      </tbody>
    </table>
  @endif

  <div class="sign"><span>{{ __('توقيع من قام بالعدّ') }}</span><span>{{ __('توقيع المدير') }}</span></div>
  <p class="foot">{{ __('طُبع بواسطة:') }} {{ $by }} · <span class="ltr">{{ $at(now()) }}</span></p>
</body>
</html>
