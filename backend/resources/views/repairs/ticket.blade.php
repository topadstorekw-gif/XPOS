@php
  $rtl = app()->getLocale() !== 'en';
  $start = $rtl ? 'right' : 'left';
  $end = $rtl ? 'left' : 'right';
  $marks = ['ok' => '✓', 'fault' => '✗', 'na' => '—'];
  $types = ['phone' => __('جوال'), 'tablet' => __('تابلت'), 'laptop' => __('لابتوب'), 'watch' => __('ساعة'), 'other' => __('أخرى')];
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ $rtl ? 'rtl' : 'ltr' }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ __('إيصال استلام جهاز') }} {{ $ticket->number }}</title>
<style>
  * { box-sizing: border-box; }
  html { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
  @page { size: {{ $width }}mm auto; margin: 0; }
  body { margin: 0; width: {{ $width }}mm; padding: 4mm 4mm 6mm; font-family: system-ui, -apple-system, "Segoe UI", Tahoma, sans-serif; color: #0f1111; font-size: 12.5px; line-height: 1.45; font-weight: 500; }
  @media screen { body { margin: 12px auto; outline: 1px solid #d5d9d9; } }
  p, h1 { margin: 0; }
  .ltr { direction: ltr; unicode-bidi: isolate; }
  .c { text-align: center; }
  .name { font-size: 18px; font-weight: 800; }
  .title { margin: 6px 0; padding: 3px 0; border: 1.5px solid #000; text-align: center; font-weight: 800; }
  .sep { border: 0; border-top: 1px dashed #000; margin: 6px 0; }
  .kv { display: flex; justify-content: space-between; gap: 8px; }
  .kv > :last-child { font-weight: 700; text-align: {{ $end }}; }
  .box { margin-top: 4px; padding: 5px 8px; border: 1.5px solid #000; }
  .checks { display: grid; grid-template-columns: 1fr 1fr; gap: 2px 10px; }
  .num { font-size: 20px; font-weight: 900; letter-spacing: 1px; }
  .code svg, .qr svg { display: block; width: 100%; height: auto; }
  .qr { width: 30mm; margin: 6px auto 0; }
  .terms { margin-top: 6px; font-size: 10px; text-align: center; }
  .sign { margin-top: 14px; display: flex; justify-content: space-between; gap: 10px; font-size: 11px; }
  .sign span { flex: 1; border-top: 1px solid #000; padding-top: 2px; text-align: center; }
</style>
</head>
<body>
  <div class="c">
    <p class="name">{{ $company['name'] }}</p>
    <p>{{ $ticket->branch->name }}</p>
    @if ($company['phone'])<p class="ltr">{{ $company['phone'] }}</p>@endif
  </div>
  <p class="title">{{ __('إيصال استلام جهاز للصيانة') }}</p>
  <p class="c num ltr">{{ $ticket->number }}</p>
  <div class="code">{!! $barcode !!}</div>
  <hr class="sep">
  <div class="kv"><span>{{ __('التاريخ') }}</span><span class="ltr">{{ $ticket->created_at->format('Y-m-d  H:i') }}</span></div>
  <div class="kv"><span>{{ __('العميل') }}</span><span>{{ $ticket->customer_name }}</span></div>
  @if ($ticket->customer_phone)<div class="kv"><span>{{ __('الهاتف') }}</span><span class="ltr">{{ $ticket->customer_phone }}</span></div>@endif
  <div class="kv"><span>{{ __('الجهاز') }}</span><span>{{ $types[$ticket->device_type] ?? $ticket->device_type }} — {{ $ticket->device_model }}</span></div>
  {{-- the same number typed as IMEI1 and serial prints once, as S/N --}}
  @if ($ticket->imei && strcasecmp(trim($ticket->imei), trim((string) $ticket->serial)) !== 0)<div class="kv"><span>IMEI1</span><span class="ltr">{{ $ticket->imei }}</span></div>@endif
  @if ($ticket->imei2)<div class="kv"><span>IMEI2</span><span class="ltr">{{ $ticket->imei2 }}</span></div>@endif
  @if ($ticket->serial)<div class="kv"><span>S/N</span><span class="ltr">{{ $ticket->serial }}</span></div>@endif
  @if ($ticket->accessories)<div class="kv"><span>{{ __('الملحقات') }}</span><span>{{ $ticket->accessories }}</span></div>@endif
  @if ($ticket->technician)<div class="kv"><span>{{ __('الفني') }}</span><span>{{ $ticket->technician->name }}</span></div>@endif
  @if ($ticket->promised_at)<div class="kv"><span>{{ __('موعد التسليم المتوقع') }}</span><span class="ltr">{{ $ticket->promised_at->format('Y-m-d') }}</span></div>@endif
  <div class="box"><b>{{ __('العطل:') }}</b> {{ $ticket->issue }}</div>
  @if ($ticket->checklist)
    <div class="box">
      <b>{{ __('فحص الاستلام') }}</b>
      <div class="checks">
        @foreach ($ticket->checklist as $k => $v)
          <span>{{ $marks[$v] ?? '' }} {{ $checks[$k] ?? $k }}</span>
        @endforeach
      </div>
    </div>
  @endif
  <hr class="sep">
  @if ($totals['total'] > 0)<div class="kv"><span>{{ __('التكلفة التقديرية') }}</span><span class="ltr">{{ $money($totals['total']) }} {{ $currency }}</span></div>@endif
  <div class="kv"><span>{{ __('العربون') }}</span><span class="ltr">{{ $money($totals['deposit']) }} {{ $currency }}</span></div>
  <div class="qr">{!! $qr !!}</div>
  <p class="c" style="font-size:11px">{{ __('امسح الرمز لمتابعة حالة الجهاز والموافقة على عرض السعر') }}</p>
  <p class="terms">{{ $terms }}</p>
  <div class="sign"><span>{{ __('توقيع العميل') }}</span><span>{{ __('الموظف') }}: {{ $ticket->user?->name }}</span></div>
</body>
</html>
