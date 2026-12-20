@php
  $rtl = app()->getLocale() !== 'en';
  $q = app()->getLocale() === 'en' ? '?lang=en' : '';
  $steps = [\App\Models\RepairTicket::RECEIVED, \App\Models\RepairTicket::AWAITING, \App\Models\RepairTicket::IN_REPAIR, \App\Models\RepairTicket::READY, \App\Models\RepairTicket::DELIVERED];
  $at = array_search($ticket->status, $steps, true);
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ $rtl ? 'rtl' : 'ltr' }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>{{ __('صيانة') }} {{ $ticket->number }} — {{ $company }}</title>
<style>
  * { box-sizing: border-box; }
  body { margin: 0; font-family: system-ui, -apple-system, "Segoe UI", Tahoma, sans-serif; color: #0f1111; background: #f2f3f3; font-size: 15px; line-height: 1.5; }
  main { max-width: 560px; margin: 0 auto; padding: 14px; }
  h1 { font-size: 19px; margin: 0 0 2px; }
  .muted { color: #565959; font-size: 13px; }
  .card { background: #fff; border: 1.5px solid #0f1111; border-radius: 8px; padding: 12px 14px; margin-top: 12px; }
  .ltr { direction: ltr; unicode-bidi: isolate; }
  .row { display: flex; justify-content: space-between; gap: 10px; padding: 5px 0; border-bottom: 1px solid #e3e6e6; }
  .row:last-child { border-bottom: 0; }
  .total { font-size: 18px; font-weight: 800; }
  .steps { display: flex; gap: 4px; margin-top: 10px; }
  .steps span { flex: 1; height: 6px; border-radius: 3px; background: #d5d9d9; }
  .steps span.on { background: #067d62; }
  .status { display: inline-block; margin-top: 8px; padding: 3px 10px; border: 1.5px solid #0f1111; border-radius: 999px; font-weight: 700; font-size: 13px; }
  .actions { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-top: 12px; }
  button { width: 100%; min-height: 48px; font: inherit; font-weight: 800; border: 1.5px solid #0f1111; border-radius: 8px; cursor: pointer; }
  .ok { background: #ffd814; }
  .no { background: #fff; }
  .note { margin-top: 12px; padding: 10px 12px; border: 1.5px solid #067d62; background: #e9f7f1; border-radius: 8px; font-weight: 700; }
  .note--warn { border-color: #b12704; background: #fdecea; }
</style>
</head>
<body>
<main>
  <h1>{{ $company }}</h1>
  <p class="muted">{{ $ticket->branch?->name }} @if ($ticket->branch?->phone) · <span class="ltr">{{ $ticket->branch->phone }}</span>@endif</p>

  <section class="card">
    <div class="row"><span>{{ __('تذكرة الصيانة') }}</span><b class="ltr">{{ $ticket->number }}</b></div>
    <div class="row"><span>{{ __('العميل') }}</span><b>{{ $ticket->customer_name }}</b></div>
    <div class="row"><span>{{ __('الجهاز') }}</span><b>{{ $ticket->device_model }}</b></div>
    @if ($ticket->imei || $ticket->serial)<div class="row"><span>IMEI / S/N</span><b class="ltr">{{ collect([$ticket->imei, $ticket->imei2, $ticket->serial])->filter()->unique(fn ($c) => strtoupper(trim($c)))->implode(' · ') }}</b></div>@endif
    <div class="row"><span>{{ __('العطل') }}</span><span>{{ $ticket->issue }}</span></div>
    <span class="status">{{ \App\Models\RepairTicket::statusLabel($ticket->status) }}</span>
    @if ($at !== false)<div class="steps" aria-hidden="true">@foreach ($steps as $i => $s)<span class="{{ $i <= $at ? 'on' : '' }}"></span>@endforeach</div>@endif
  </section>

  @if ($ticket->diagnosis)
  <section class="card"><b>{{ __('نتيجة الفحص') }}</b><p style="margin:4px 0 0;white-space:pre-line">{{ $ticket->diagnosis }}</p></section>
  @endif

  <section class="card">
    <b>{{ __('عرض السعر') }}</b>
    @foreach ($parts as $p)
      <div class="row"><span>{{ $p->product?->name }} × {{ rtrim(rtrim(number_format($p->quantity, 3), '0'), '.') }}</span><span class="ltr">{{ $money($p->quantity * $p->unit_price) }}</span></div>
    @endforeach
    @if ($totals['labor'] > 0)<div class="row"><span>{{ __('أجور الصيانة') }}</span><span class="ltr">{{ $money($totals['labor']) }}</span></div>@endif
    @if ($totals['discount'] > 0)<div class="row"><span>{{ __('الخصم') }}</span><span class="ltr">-{{ $money($totals['discount']) }}</span></div>@endif
    <div class="row total"><span>{{ __('الإجمالي') }}</span><span class="ltr">{{ $money($totals['total']) }}</span></div>
    @if ($totals['deposit'] > 0)<div class="row"><span>{{ __('العربون المدفوع') }}</span><span class="ltr">{{ $money($totals['deposit']) }}</span></div>@endif
    @if ($ticket->status !== \App\Models\RepairTicket::DELIVERED && $ticket->status !== \App\Models\RepairTicket::CANCELLED)
      <div class="row"><span>{{ __('المتبقي عند الاستلام') }}</span><b class="ltr">{{ $money($totals['remaining']) }}</b></div>
    @endif
  </section>

  @if ($warranty)
  <section class="card">
    <div class="row"><span>{{ __('ضمان الصيانة') }}</span><b>{{ $warranty['days'] }} {{ __('يوم حتى') }} <span class="ltr">{{ $warranty['until'] }}</span></b></div>
    @if ($warranty['terms'])<p class="muted" style="margin:4px 0 0">{{ __('شروط الضمان:') }} {{ $warranty['terms'] }}</p>@endif
  </section>
  @endif

  @if ($done === 'approve' || $ticket->customer_decision === 'approved')
    <p class="note">{{ __('شكراً، تمت الموافقة على عرض السعر وسيبدأ الفني بالإصلاح.') }}</p>
  @elseif ($done === 'reject' || $ticket->customer_decision === 'rejected')
    <p class="note note--warn">{{ __('تم تسجيل رفضك لعرض السعر. سنتواصل معك لاستلام الجهاز.') }}</p>
  @endif

  @if ($canDecide)
  <form method="post" action="/r/{{ $ticket->public_token }}{{ $q }}" class="actions">
    <button class="ok" type="submit" name="decision" value="approve">{{ __('موافق على الإصلاح') }}</button>
    <button class="no" type="submit" name="decision" value="reject">{{ __('رفض') }}</button>
  </form>
  @endif
</main>
</body>
</html>
