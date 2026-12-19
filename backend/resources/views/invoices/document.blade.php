@php($thermal = $format === '80mm')
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>فاتورة {{ $invoice->number }}</title>
<style>
  * { box-sizing: border-box; }
  body { margin: 0; font-family: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif; color: #000; background: #fff; }
  .num { direction: ltr; unicode-bidi: isolate; white-space: nowrap; }
  table { width: 100%; border-collapse: collapse; }
  h1, h2, p { margin: 0; }
@if ($thermal)
  @page { size: 80mm auto; margin: 0; }
  body { width: 80mm; padding: 4mm 3mm 8mm; font-size: 12px; line-height: 1.45; }
  .head { text-align: center; padding-bottom: 6px; border-bottom: 1px dashed #000; }
  .head h1 { font-size: 16px; font-weight: 800; }
  .meta { padding: 6px 0; border-bottom: 1px dashed #000; }
  .meta div { display: flex; justify-content: space-between; gap: 6px; }
  .items td { padding: 3px 0; vertical-align: top; }
  .items tr.item td { border-top: 1px dotted #888; }
  .items .name { font-weight: 600; }
  .items .sub { font-size: 11px; color: #222; }
  .items .total { text-align: left; }
  .totals { margin-top: 6px; padding-top: 6px; border-top: 1px dashed #000; }
  .totals div { display: flex; justify-content: space-between; }
  .grand { font-size: 15px; font-weight: 800; padding: 4px 0; border-top: 1px solid #000; border-bottom: 1px solid #000; margin: 4px 0; }
  .foot { margin-top: 8px; text-align: center; font-size: 11px; }
  .foot .url { font-size: 9px; word-break: break-all; white-space: normal; }
@else
  @page { size: A4; margin: 14mm; }
  body { max-width: 210mm; margin: 0 auto; padding: 14mm; font-size: 13px; line-height: 1.5; }
  @media print { body { padding: 0; } }
  .top { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; padding-bottom: 12px; border-bottom: 3px solid #131921; }
  .top h1 { font-size: 22px; font-weight: 800; }
  .doc { text-align: left; }
  .doc h2 { font-size: 20px; font-weight: 800; color: #131921; }
  .boxes { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin: 14px 0; }
  .box { border: 1px solid #888c8c; border-radius: 6px; padding: 10px 12px; }
  .box h3 { margin: 0 0 4px; font-size: 12px; color: #565959; font-weight: 700; }
  .lines th, .lines td { border: 1px solid #888c8c; padding: 7px 8px; text-align: start; }
  .lines th { background: #f0f2f2; font-weight: 700; }
  .lines td.n, .lines th.n { text-align: left; }
  .sum { display: flex; justify-content: flex-end; margin-top: 12px; }
  .sum table { width: 280px; }
  .sum td { padding: 5px 8px; border-bottom: 1px solid #d5d9d9; }
  .sum td + td { text-align: left; }
  .sum .grand td { font-size: 16px; font-weight: 800; border-top: 2px solid #131921; border-bottom: 2px solid #131921; }
  .foot { margin-top: 24px; padding-top: 10px; border-top: 1px solid #d5d9d9; color: #565959; font-size: 12px; text-align: center; }
@endif
  .voided { margin: 8px 0; padding: 6px; border: 2px solid #b12704; color: #b12704; font-weight: 800; text-align: center; }
</style>
</head>
<body>
@if ($thermal)
  <div class="head">
    <h1>{{ $company['name'] }}</h1>
    <p>{{ $invoice->branch->name }}</p>
    @if ($invoice->branch->phone ?? $company['phone'])<p class="num">{{ $invoice->branch->phone ?? $company['phone'] }}</p>@endif
    @if ($invoice->branch->address ?? $company['address'])<p>{{ $invoice->branch->address ?? $company['address'] }}</p>@endif
  </div>
  @if ($invoice->status === 'voided')<div class="voided">فاتورة ملغاة</div>@endif
  <div class="meta">
    <div><span>رقم الفاتورة</span><span class="num">{{ $invoice->number }}</span></div>
    <div><span>التاريخ</span><span class="num">{{ $invoice->created_at->format('Y-m-d H:i') }}</span></div>
    <div><span>الكاشير</span><span>{{ $invoice->user?->name }}</span></div>
    <div><span>نوع الطلب</span><span>{{ $orderTypes[$invoice->order_type] ?? $invoice->order_type }}</span></div>
    @if ($invoice->customer)<div><span>العميل</span><span>{{ $invoice->customer->name }}</span></div>@endif
    @if ($invoice->delivery_address)<div><span>العنوان</span><span>{{ $invoice->delivery_address }}</span></div>@endif
  </div>
  <table class="items">
    @foreach ($invoice->items as $item)
      <tr class="item">
        <td>
          <div class="name">{{ $item->product->name }}</div>
          <div class="sub"><span class="num">{{ (float) $item->quantity }} × {{ $money($item->unit_price) }}</span>@if ((float) $item->discount > 0) — خصم <span class="num">{{ $money($item->discount) }}</span>@endif</div>
          @if ($item->imei)<div class="sub num">IMEI {{ $item->imei->imei }}</div>@endif
        </td>
        <td class="total num">{{ $money($item->line_total) }}</td>
      </tr>
    @endforeach
  </table>
  <div class="totals">
    <div><span>المجموع</span><span class="num">{{ $money($invoice->subtotal) }}</span></div>
    @if ((float) $invoice->discount > 0)<div><span>الخصم</span><span class="num">- {{ $money($invoice->discount) }}</span></div>@endif
    <div class="grand"><span>الإجمالي</span><span class="num">{{ $money($invoice->total) }}</span></div>
    @foreach ($payments as $p)<div><span>{{ $methods[$p->method] ?? $p->method }}</span><span class="num">{{ $money($p->amount) }}</span></div>@endforeach
    @if ((float) $invoice->due_amount > 0)<div><strong>المتبقي (آجل)</strong><strong class="num">{{ $money($invoice->due_amount) }}</strong></div>@endif
  </div>
  <div class="foot">
    <p>شكراً لتسوقكم معنا</p>
    <p class="num url">{{ $publicUrl }}</p>
  </div>
@else
  <div class="top">
    <div>
      <h1>{{ $company['name'] }}</h1>
      <p>{{ $invoice->branch->name }}</p>
      @if ($invoice->branch->address ?? $company['address'])<p>{{ $invoice->branch->address ?? $company['address'] }}</p>@endif
      @if ($invoice->branch->phone ?? $company['phone'])<p class="num">{{ $invoice->branch->phone ?? $company['phone'] }}</p>@endif
    </div>
    <div class="doc">
      <h2>فاتورة مبيعات</h2>
      <p class="num">{{ $invoice->number }}</p>
      <p class="num">{{ $invoice->created_at->format('Y-m-d H:i') }}</p>
    </div>
  </div>
  @if ($invoice->status === 'voided')<div class="voided">فاتورة ملغاة</div>@endif
  <div class="boxes">
    <div class="box">
      <h3>العميل</h3>
      <p><strong>{{ $invoice->customer?->name ?? 'عميل نقدي' }}</strong></p>
      @if ($invoice->customer?->phone)<p class="num">{{ $invoice->customer->phone }}</p>@endif
      @if ($invoice->delivery_address)<p>{{ $invoice->delivery_address }}</p>@endif
    </div>
    <div class="box">
      <h3>تفاصيل الطلب</h3>
      <p>نوع الطلب: {{ $orderTypes[$invoice->order_type] ?? $invoice->order_type }}</p>
      <p>الكاشير: {{ $invoice->user?->name }}</p>
    </div>
  </div>
  <table class="lines">
    <thead><tr><th>#</th><th>الصنف</th><th class="n">الكمية</th><th class="n">السعر</th><th class="n">الخصم</th><th class="n">الإجمالي</th></tr></thead>
    <tbody>
    @foreach ($invoice->items as $i => $item)
      <tr>
        <td>{{ $i + 1 }}</td>
        <td>{{ $item->product->name }}@if ($item->imei)<br><small class="num">IMEI {{ $item->imei->imei }}</small>@endif</td>
        <td class="n num">{{ (float) $item->quantity }}</td>
        <td class="n num">{{ $money($item->unit_price) }}</td>
        <td class="n num">{{ (float) $item->discount > 0 ? $money($item->discount) : '—' }}</td>
        <td class="n num">{{ $money($item->line_total) }}</td>
      </tr>
    @endforeach
    </tbody>
  </table>
  <div class="sum">
    <table>
      <tr><td>المجموع</td><td class="num">{{ $money($invoice->subtotal) }}</td></tr>
      @if ((float) $invoice->discount > 0)<tr><td>الخصم</td><td class="num">- {{ $money($invoice->discount) }}</td></tr>@endif
      <tr class="grand"><td>الإجمالي</td><td class="num">{{ $money($invoice->total) }}</td></tr>
      @foreach ($payments as $p)<tr><td>{{ $methods[$p->method] ?? $p->method }}</td><td class="num">{{ $money($p->amount) }}</td></tr>@endforeach
      @if ((float) $invoice->due_amount > 0)<tr><td><strong>المتبقي (آجل)</strong></td><td class="num"><strong>{{ $money($invoice->due_amount) }}</strong></td></tr>@endif
    </table>
  </div>
  <div class="foot">
    <p>شكراً لتعاملكم معنا — {{ $company['name'] }}</p>
    <p class="num">{{ $publicUrl }}</p>
  </div>
@endif
</body>
</html>
