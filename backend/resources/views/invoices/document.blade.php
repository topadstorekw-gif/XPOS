@php
  $thermal = $format === '80mm';
  $voided = $invoice->status === 'voided';
  $hasDiscount = (float) $invoice->discount > 0;
  $hasLineDiscount = $invoice->items->contains(fn ($i) => (float) $i->discount > 0);
  $repair = $invoice->repairTicket;
  $labor = (float) ($invoice->service_total ?? 0);
  // a device's numbers labelled IMEI1 / IMEI2 / S/N. A serial-only device is stored with imei = serial
  // (the scan / search code), so IMEI1 is dropped when it equals the serial: it reads "S/N …" once.
  $deviceCodes = function ($d): array {
      if (! $d) {
          return [];
      }
      $imei = trim((string) $d->imei);
      $imei2 = trim((string) $d->imei2);
      $serial = trim((string) $d->serial);
      $serialOnly = $imei !== '' && $serial !== '' && strcasecmp($imei, $serial) === 0;

      return array_values(array_filter([
          $imei !== '' && ! $serialOnly ? ['IMEI1', $imei] : null,
          $imei2 !== '' ? ['IMEI2', $imei2] : null,
          $serial !== '' ? ['S/N', $serial] : null,
      ]));
  };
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
<title>{{ __('فاتورة') }} {{ $invoice->number }} — {{ $company['name'] }}</title>
<style>
  * { box-sizing: border-box; }
  html { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
  body { margin: 0; font-family: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Tahoma, sans-serif; color: #0f1111; background: #fff; }
  h1, h2, h3, p { margin: 0; }
  table { width: 100%; border-collapse: collapse; }
  .ltr { direction: ltr; unicode-bidi: isolate; }
  .nowrap { white-space: nowrap; }
  .barcode svg, .qr svg { display: block; width: 100%; height: auto; }
  .qr svg rect, .qr svg path { fill: #000; }
@if ($thermal)
  /* ---------------- 80mm thermal receipt (72mm printable) ---------------- */
  @page { size: {{ $width }}mm auto; margin: 0; }
  body { width: {{ $width }}mm; padding: {{ $width == 58 ? '3mm 2mm 5mm' : '4mm 4mm 6mm' }}; font-size: 12.5px; line-height: 1.45; font-weight: 500; }
  @media screen { body { margin: 12px auto; outline: 1px solid #d5d9d9; } }
  .r-head { text-align: center; }
  .r-name { font-size: 18px; font-weight: 800; line-height: 1.25; }
  .r-sub { font-size: 12px; }
  .sep { border: 0; border-top: 1px dashed #000; margin: 6px 0; }
  .sep--solid { border-top: 2px solid #000; }
  .r-title { margin: 4px 0; padding: 3px 0; border: 1.5px solid #000; text-align: center; font-weight: 800; font-size: 13px; letter-spacing: .3px; }
  .kv { display: flex; justify-content: space-between; gap: 8px; }
  .kv > :first-child { color: #333; }
  .kv > :last-child { font-weight: 700; text-align: {{ $end }}; }
  .item { padding: 5px 0; border-bottom: 1px dotted #555; }
  .item:last-child { border-bottom: 0; }
  .item-name { font-weight: 800; font-size: 13px; }
  .item-row { display: flex; justify-content: space-between; gap: 8px; font-size: 12px; }
  .item-row b { font-size: 13px; }
  .imei { display: inline-block; margin-top: 3px; padding: 1px 6px; border: 1.5px solid #000; border-radius: 3px; font-size: 11.5px; font-weight: 800; letter-spacing: .4px; }
  .grand { display: flex; justify-content: space-between; align-items: center; margin: 6px 0; padding: 6px 8px; background: #000; color: #fff; font-size: 17px; font-weight: 900; }
  .pay { margin-top: 4px; padding: 5px 8px; border: 1.5px solid #000; }
  .pay .kv > :first-child { color: #000; font-weight: 700; }
  .due { margin-top: 6px; padding: 5px 8px; border: 2px dashed #000; font-weight: 900; }
  .r-foot { margin-top: 8px; text-align: center; font-size: 11px; }
  .r-terms { margin-top: 6px; font-size: 10px; line-height: 1.45; text-align: center; color: #222; }
  .r-code { margin: 8px auto 0; width: {{ $width == 58 ? 48 : 62 }}mm; }
  .r-extra { margin: 4px 0; text-align: center; font-size: 11px; white-space: pre-line; }
  .r-code .num { text-align: center; font-weight: 800; font-size: 12px; letter-spacing: 1px; margin-top: 2px; }
  .voided { margin: 6px 0; padding: 4px; border: 2px solid #000; text-align: center; font-weight: 900; font-size: 15px; }
@else
  /* ---------------- A4 ---------------- */
  @page { size: A4; margin: 12mm; }
  body { font-size: 12.5px; line-height: 1.5; }
  .page { width: 186mm; margin: 0 auto; }
  @media screen { body { background: #eaeded; padding: 16px 0; } .page { background: #fff; padding: 12mm; width: 210mm; border: 1px solid #d5d9d9; } }
  .hdr { display: grid; grid-template-columns: 1fr auto; gap: 16px; align-items: start; padding-bottom: 12px; border-bottom: 3px solid #131921; }
  .brand { display: flex; gap: 12px; align-items: center; }
  .logo { flex: none; width: 54px; height: 54px; display: grid; place-items: center; border-radius: 8px; background: #131921; color: #ff9900; font-size: 26px; font-weight: 900; }
  .brand h1 { font-size: 21px; font-weight: 800; line-height: 1.2; }
  .brand p { color: #444; font-size: 12px; }
  .doc { display: flex; gap: 12px; align-items: flex-start; }
  .doc-info { text-align: {{ $end }}; }
  .doc-title { display: inline-block; padding: 3px 12px; background: #131921; color: #fff; font-size: 15px; font-weight: 800; border-radius: 4px; }
  .doc-no { margin-top: 6px; font-size: 15px; font-weight: 800; }
  .doc .barcode { width: 210px; margin-top: 6px; }
  .qr { width: 86px; padding: 4px; border: 1px solid #d5d9d9; border-radius: 6px; }
  .status { display: inline-block; margin-top: 6px; padding: 1px 10px; border: 1.5px solid; border-radius: 12px; font-size: 11.5px; font-weight: 800; }
  .status--paid { color: #067d62; border-color: #067d62; background: #f2fbf8; }
  .status--partial { color: #8c4a00; border-color: #c45500; background: #fffaf0; }
  .status--unpaid { color: #b12704; border-color: #b12704; background: #fff4f2; }
  .boxes { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin: 14px 0; }
  .box { border: 1px solid #888c8c; border-radius: 6px; overflow: hidden; }
  .box h3 { padding: 5px 12px; background: #f0f2f2; border-bottom: 1px solid #d5d9d9; font-size: 12px; font-weight: 800; color: #0f1111; }
  .box dl { margin: 0; padding: 8px 12px; display: grid; grid-template-columns: auto 1fr; gap: 3px 12px; }
  .box dt { color: #565959; }
  .box dd { margin: 0; font-weight: 700; }
  .lines thead th { background: #131921; color: #fff; font-weight: 700; padding: 7px 8px; border: 1px solid #131921; text-align: start; }
  .lines td { padding: 7px 8px; border: 1px solid #c4c9c9; vertical-align: top; }
  .lines tbody tr:nth-child(even) td { background: #f7fafa; }
  .lines .n { text-align: {{ $end }}; white-space: nowrap; }
  .lines .c { text-align: center; width: 34px; }
  .prod { font-weight: 700; }
  .meta { color: #565959; font-size: 11px; }
  .imei { display: inline-block; margin-top: 3px; padding: 0 6px; border: 1px solid #565959; border-radius: 3px; font-size: 11px; font-weight: 700; color: #0f1111; background: #fff; }
  .imeis { display: flex; flex-wrap: wrap; gap: 4px; }
  .bottom { display: grid; grid-template-columns: 1fr 300px; gap: 16px; margin-top: 14px; align-items: start; }
  .paybox { min-width: 0; border: 1px solid #888c8c; border-radius: 6px; padding: 10px 12px; }
  .paybox h3 { font-size: 12px; font-weight: 800; margin-bottom: 4px; }
  .paybox .row { display: flex; justify-content: space-between; gap: 12px; padding: 3px 0; border-bottom: 1px dotted #c4c9c9; }
  .paybox .row:last-child { border-bottom: 0; }
  .paybox .row > span:first-child { min-width: 0; overflow-wrap: anywhere; } /* a long reference (a pasted payment link) wraps */
  .paybox .row > span:last-child { white-space: nowrap; }
  .sum { border: 1px solid #888c8c; border-radius: 6px; overflow: hidden; }
  .sum .row { display: flex; justify-content: space-between; padding: 6px 12px; border-bottom: 1px solid #e3e6e6; }
  .sum .grand { background: #131921; color: #fff; font-size: 16px; font-weight: 900; border-bottom: 0; }
  .sum .due { color: #b12704; font-weight: 800; }
  .ftr { margin-top: 22px; padding-top: 10px; border-top: 2px solid #131921; display: grid; grid-template-columns: 1fr auto; gap: 16px; align-items: end; }
  .ftr h4 { margin: 0 0 3px; font-size: 12px; }
  .ftr p { color: #333; font-size: 11px; }
  .thanks { font-weight: 800; font-size: 13px; color: #0f1111 !important; margin-bottom: 4px; }
  .sign { width: 170px; text-align: center; color: #565959; font-size: 11px; }
  .sign span { display: block; border-top: 1px solid #888c8c; padding-top: 4px; margin-top: 34px; }
  .voided { margin: 10px 0 0; padding: 6px; border: 2px solid #b12704; color: #b12704; font-weight: 900; text-align: center; font-size: 15px; }
@endif
</style>
</head>
<body>
@if ($thermal)
  <div class="r-head">
    <p class="r-name">{{ $company['name'] }}</p>
    <p class="r-sub">{{ $invoice->branch->name }}</p>
    @if ($company['address'])<p class="r-sub">{{ $company['address'] }}</p>@endif
    @if ($company['phone'])<p class="r-sub ltr">{{ $company['phone'] }}</p>@endif
  </div>
  @if ($header)<p class="r-extra">{{ $header }}</p>@endif
  <p class="r-title">{{ $repair ? __('فاتورة صيانة') : __('فاتورة مبيعات') }}</p>
  @if ($voided)<p class="voided">{{ __('*** فاتورة ملغاة ***') }}</p>@endif

  <div class="kv"><span>{{ __('رقم الفاتورة') }}</span><span class="ltr">{{ $invoice->number }}</span></div>
  <div class="kv"><span>{{ __('التاريخ') }}</span><span class="ltr">{{ $invoice->created_at->format('Y-m-d  H:i') }}</span></div>
  <div class="kv"><span>{{ __('الكاشير') }}</span><span>{{ $invoice->user?->name }}</span></div>
  <div class="kv"><span>{{ __('نوع الطلب') }}</span><span>{{ $orderTypes[$invoice->order_type] ?? $invoice->order_type }}</span></div>
  @if ($invoice->customer)
    <div class="kv"><span>{{ __('العميل') }}</span><span>{{ $invoice->customer->name }}</span></div>
    @if ($invoice->customer->phone)<div class="kv"><span>{{ __('الهاتف') }}</span><span class="ltr">{{ $invoice->customer->phone }}</span></div>@endif
  @endif
  @if ($invoice->delivery_address)<div class="kv"><span>{{ __('العنوان') }}</span><span>{{ $invoice->delivery_address }}</span></div>@endif
  @if ($repair)
    <div class="kv"><span>{{ __('تذكرة الصيانة') }}</span><span class="ltr">{{ $repair->number }}</span></div>
    <div class="kv"><span>{{ __('الجهاز') }}</span><span>{{ $repair->device_model }}</span></div>
    @foreach ($deviceCodes($repair) as [$devLabel, $devCode])
      <span class="imei ltr">{{ $devLabel }} {{ $devCode }}</span>
    @endforeach
  @endif

  <hr class="sep sep--solid">
  @foreach ($invoice->items as $item)
    <div class="item">
      <div class="item-name">{{ $item->product->name }}</div>
      <div class="item-row">
        <span class="ltr">{{ (float) $item->quantity }} × {{ $money($item->unit_price) }}</span>
        <b class="ltr">{{ $money($item->line_total) }}</b>
      </div>
      @if ((float) $item->discount > 0)<div class="item-row"><span>{{ __('خصم') }}</span><span class="ltr">-{{ $money($item->discount) }}</span></div>@endif
      @foreach ($deviceCodes($item->imei) as [$devLabel, $devCode])
        @unless ($loop->first)<br>@endunless<span class="imei ltr">{{ $devLabel }} {{ $devCode }}</span>
      @endforeach
      @if (($item->product->condition ?? 'new') === 'used')<div class="item-row"><span>{{ __('جهاز مستعمل') }}</span></div>@endif
      @if ($item->warranty_days)<div class="item-row"><span>{{ __('الضمان') }} {{ $item->warranty_days }} {{ __('يوم') }}</span><span>{{ __('حتى') }} <span class="ltr">{{ $item->warranty_until?->format('Y-m-d') }}</span></span></div>@endif
      @if ($item->warranty_days && $item->warranty_terms && ! $repair)<div class="item-row"><span>{{ __('شروط الضمان:') }} {{ $item->warranty_terms }}</span></div>@endif
    </div>
  @endforeach
  @if ($labor > 0)
    <div class="item">
      <div class="item-name">{{ __('أجور الصيانة') }}</div>
      <div class="item-row"><span></span><b class="ltr">{{ $money($labor) }}</b></div>
    </div>
  @endif
  <hr class="sep sep--solid">

  <div class="kv"><span>{{ __('المجموع') }}</span><span class="ltr">{{ $money($invoice->subtotal) }}</span></div>
  @if ($hasDiscount)<div class="kv"><span>{{ __('الخصم') }}</span><span class="ltr">-{{ $money($invoice->discount) }}</span></div>@endif
  <div class="grand"><span>{{ __('الإجمالي') }} {{ $currency }}</span><span class="ltr">{{ $money($invoice->total) }}</span></div>

  <div class="pay">
    @forelse ($payments as $p)
      <div class="kv"><span>{{ $methods[$p->method] ?? $p->method }}</span><span class="ltr">{{ $money($p->amount) }}</span></div>
    @empty
      <div class="kv"><span>{{ __('الدفع') }}</span><span>{{ __('آجل') }}</span></div>
    @endforelse
    <div class="kv"><span>{{ __('المدفوع') }}</span><span class="ltr">{{ $money($invoice->paid_amount) }}</span></div>
  </div>
  @if ((float) $invoice->due_amount > 0)
    <div class="due kv"><span>{{ __('المتبقي (آجل)') }}</span><span class="ltr">{{ $money($invoice->due_amount) }} {{ $currency }}</span></div>
  @endif

  @if ($repair && $repair->warranty_end)
    <div class="pay">
      <div class="kv"><span>{{ __('ضمان الصيانة') }} {{ $repair->warranty_days }} {{ __('يوم') }}</span><span>{{ __('حتى') }} <span class="ltr">{{ $repair->warranty_end->format('Y-m-d') }}</span></span></div>
      @if ($repair->warranty_terms)<div>{{ __('شروط الضمان:') }} {{ $repair->warranty_terms }}</div>@endif
    </div>
  @endif

  <div class="r-foot">
    <p><b>{{ __('شكراً لتسوقكم معنا') }}</b></p>
    <p class="r-terms">{{ $terms }}</p>
    @if ($footer)<p class="r-extra">{{ $footer }}</p>@endif
  </div>
  <div class="r-code">
    <div class="barcode">{!! $barcode !!}</div>
    <p class="num ltr">{{ $invoice->number }}</p>
  </div>
@else
  <div class="page">
    <header class="hdr">
      <div class="brand">
        <div class="logo" aria-hidden="true">{{ mb_substr($company['name'], 0, 1) }}</div>
        <div>
          <h1>{{ $company['name'] }}</h1>
          <p>{{ $invoice->branch->name }}@if ($company['address']) — {{ $company['address'] }}@endif</p>
          <p>@if ($company['phone'])<span class="ltr">{{ $company['phone'] }}</span>@endif @if ($company['email']) · <span class="ltr">{{ $company['email'] }}</span>@endif</p>
        </div>
      </div>
      <div class="doc">
        <div class="doc-info">
          <span class="doc-title">{{ __('فاتورة مبيعات') }}</span>
          <p class="doc-no ltr">{{ $invoice->number }}</p>
          <div class="barcode">{!! $barcode !!}</div>
          @unless ($voided)<span class="status status--{{ $invoice->payment_status }}">{{ $statuses[$invoice->payment_status] ?? '' }}</span>@endunless
        </div>
        @if ($showQr)<div class="qr" title="{{ __('رابط الفاتورة') }}">{!! $qr !!}</div>@endif
      </div>
    </header>
    @if ($header)<p style="margin:8px 0;text-align:center;white-space:pre-line">{{ $header }}</p>@endif
    @if ($voided)<p class="voided">{{ __('فاتورة ملغاة') }} @if ($invoice->void_reason) — {{ $invoice->void_reason }}@endif</p>@endif

    <section class="boxes">
      <div class="box">
        <h3>{{ __('بيانات العميل') }}</h3>
        <dl>
          <dt>{{ __('الاسم') }}</dt><dd>{{ $invoice->customer?->name ?? __('عميل نقدي') }}</dd>
          <dt>{{ __('الهاتف') }}</dt><dd class="ltr" style="text-align:{{ $start }}">{{ $invoice->customer?->phone ?? '—' }}</dd>
          <dt>{{ __('نوع الطلب') }}</dt><dd>{{ $orderTypes[$invoice->order_type] ?? $invoice->order_type }}</dd>
          @if ($invoice->delivery_address)<dt>{{ __('العنوان') }}</dt><dd>{{ $invoice->delivery_address }}</dd>@endif
        </dl>
      </div>
      <div class="box">
        <h3>{{ __('بيانات الفاتورة') }}</h3>
        <dl>
          <dt>{{ __('التاريخ') }}</dt><dd class="ltr" style="text-align:{{ $start }}">{{ $invoice->created_at->format('Y-m-d') }}</dd>
          <dt>{{ __('الوقت') }}</dt><dd class="ltr" style="text-align:{{ $start }}">{{ $invoice->created_at->format('H:i') }}</dd>
          <dt>{{ __('الكاشير') }}</dt><dd>{{ $invoice->user?->name }}</dd>
          <dt>{{ __('مصدر البيع') }}</dt><dd>{{ $sources[$invoice->source] ?? $invoice->source }}</dd>
        </dl>
      </div>
      @if ($repair)
      <div class="box">
        <h3>{{ __('بيانات الصيانة') }}</h3>
        <dl>
          <dt>{{ __('التذكرة') }}</dt><dd class="ltr" style="text-align:{{ $start }}">{{ $repair->number }}</dd>
          <dt>{{ __('الجهاز') }}</dt><dd>{{ $repair->device_model }}</dd>
          @if ($repair->imei || $repair->serial)<dt>IMEI / S/N</dt><dd class="ltr" style="text-align:{{ $start }}">{{ collect($deviceCodes($repair))->map(fn ($c) => $c[0].' '.$c[1])->implode(' · ') }}</dd>@endif
          @if ($repair->warranty_end)<dt>{{ __('ضمان الصيانة') }}</dt><dd>{{ $repair->warranty_days }} {{ __('يوم حتى') }} <span class="ltr">{{ $repair->warranty_end->format('Y-m-d') }}</span></dd>@endif
          @if ($repair->warranty_end && $repair->warranty_terms)<dt>{{ __('شروط الضمان') }}</dt><dd>{{ $repair->warranty_terms }}</dd>@endif
        </dl>
      </div>
      @endif
    </section>

    <table class="lines">
      <thead>
        <tr>
          <th class="c">#</th><th>{{ __('المنتج') }}</th><th class="n">{{ __('الكمية') }}</th><th class="n">{{ __('سعر الوحدة') }}</th>
          @if ($hasLineDiscount)<th class="n">{{ __('الخصم') }}</th>@endif
          <th class="n">{{ __('الإجمالي (:currency)', ['currency' => $currency]) }}</th>
        </tr>
      </thead>
      <tbody>
      @foreach ($invoice->items as $i => $item)
        <tr>
          <td class="c">{{ $i + 1 }}</td>
          <td>
            <div class="prod">{{ $item->product->name }}</div>
            @if ($item->product->barcode || $item->product->sku)<div class="meta ltr" style="text-align:{{ $start }}">{{ $item->product->sku ?: $item->product->barcode }}</div>@endif
            @if ($item->imei)
              <div class="imeis">@foreach ($deviceCodes($item->imei) as [$devLabel, $devCode])<span class="imei ltr">{{ $devLabel }} {{ $devCode }}</span>@endforeach</div>
            @endif
            @if (($item->product->condition ?? 'new') === 'used' || $item->warranty_days)
              <div class="meta">@if (($item->product->condition ?? 'new') === 'used'){{ __('جهاز مستعمل') }} @endif @if ($item->warranty_days){{ __('· الضمان') }} {{ $item->warranty_days }} {{ __('يوم حتى') }} <span class="ltr">{{ $item->warranty_until?->format('Y-m-d') }}</span>@endif</div>
              @if ($item->warranty_days && $item->warranty_terms && ! $repair)<div class="meta">{{ __('شروط الضمان:') }} {{ $item->warranty_terms }}</div>@endif
            @endif
          </td>
          <td class="n ltr">{{ (float) $item->quantity }}</td>
          <td class="n ltr">{{ $money($item->unit_price) }}</td>
          @if ($hasLineDiscount)<td class="n ltr">{{ (float) $item->discount > 0 ? '-'.$money($item->discount) : '—' }}</td>@endif
          <td class="n ltr"><b>{{ $money($item->line_total) }}</b></td>
        </tr>
      @endforeach
      @if ($labor > 0)
        <tr>
          <td class="c">{{ $invoice->items->count() + 1 }}</td>
          <td><div class="prod">{{ __('أجور الصيانة') }}</div></td>
          <td class="n ltr">1</td>
          <td class="n ltr">{{ $money($labor) }}</td>
          @if ($hasLineDiscount)<td class="n ltr">—</td>@endif
          <td class="n ltr"><b>{{ $money($labor) }}</b></td>
        </tr>
      @endif
      </tbody>
    </table>

    <section class="bottom">
      <div class="paybox">
        <h3>{{ __('طريقة الدفع') }}</h3>
        @forelse ($payments as $p)
          <div class="row"><span>{{ $methods[$p->method] ?? $p->method }}@if ($p->reference) <span class="meta ltr">({{ $p->reference }})</span>@endif</span><span class="ltr">{{ $money($p->amount) }} {{ $currency }}</span></div>
        @empty
          <div class="row"><span>{{ __('آجل على حساب العميل') }}</span><span></span></div>
        @endforelse
      </div>
      <div class="sum">
        <div class="row"><span>{{ __('المجموع الفرعي') }}</span><span class="ltr">{{ $money($invoice->subtotal) }}</span></div>
        <div class="row"><span>{{ __('الخصم') }}</span><span class="ltr">{{ $hasDiscount ? '-'.$money($invoice->discount) : $money(0) }}</span></div>
        <div class="row grand"><span>{{ __('الإجمالي النهائي') }}</span><span class="ltr">{{ $money($invoice->total) }} {{ $currency }}</span></div>
        <div class="row"><span>{{ __('المبلغ المدفوع') }}</span><span class="ltr">{{ $money($invoice->paid_amount) }}</span></div>
        <div class="row {{ (float) $invoice->due_amount > 0 ? 'due' : '' }}"><span>{{ __('المتبقي / المستحق') }}</span><span class="ltr">{{ $money($invoice->due_amount) }}</span></div>
      </div>
    </section>

    <footer class="ftr">
      <div>
        <p class="thanks">{{ __('شكراً لتعاملكم مع') }} {{ $company['name'] }}</p>
        <h4>{{ __('سياسة الاستبدال والاسترجاع') }}</h4>
        <p>{{ $terms }}</p>
        @if ($footer)<p style="white-space:pre-line">{{ $footer }}</p>@endif
      </div>
      <div class="sign">{{ __('توقيع المستلم') }}<span></span></div>
    </footer>
  </div>
@endif
</body>
</html>
