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
<title>{{ __('ملصقات IMEI') }}</title>
<style>
  * { box-sizing: border-box; }
  body { margin: 0; font-family: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Tahoma, sans-serif; color: #0f1111; background: #fff; }
  .lbl { overflow: hidden; display: flex; flex-direction: column; justify-content: space-between; padding: 1.6mm 2mm; }
  .lbl__top { display: flex; justify-content: space-between; gap: 2mm; align-items: baseline; }
  .lbl__name { font-weight: 800; font-size: 8.5pt; line-height: 1.15; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
  .lbl__co { font-size: 6.5pt; color: #333; white-space: nowrap; }
  .code { direction: ltr; text-align: center; }
  .code svg { display: block; width: 100%; height: 6.2mm; }
  .code b { display: block; font: 700 7.5pt/1.1 ui-monospace, Menlo, Consolas, monospace; letter-spacing: .4px; }
  .code b small { font: 700 6.5pt system-ui, sans-serif; margin-inline-end: 1mm; }
  .sn { direction: ltr; text-align: center; font: 600 6.5pt ui-monospace, Menlo, Consolas, monospace; }
@if ($size === 'a4')
  @page { size: A4; margin: 8mm; }
  .sheet { display: grid; grid-template-columns: repeat(3, 1fr); gap: 3mm; }
  .lbl { height: 34mm; border: 1.5px solid #0f1111; border-radius: 2mm; break-inside: avoid; }
@else
  @page { size: 50mm 30mm; margin: 0; }
  .lbl { width: 50mm; height: 30mm; page-break-after: always; break-after: page; }
  .lbl:last-child { page-break-after: auto; break-after: auto; }
  .lbl.one .code svg { height: 10mm; }
@endif
  @media screen { body { background: #eaeded; padding: 12px; } .lbl { background: #fff; margin: 0 auto 8px; border: 1.5px solid #0f1111; } .sheet .lbl { margin: 0; } }
</style>
</head>
<body>
<div class="{{ $size === 'a4' ? 'sheet' : 'roll' }}">
@foreach ($labels as $l)
  @php
    // a serial-only device is stored with imei = serial: the barcode still encodes that code, labelled S/N once
    $snOnly = $l['serial'] && strcasecmp(trim((string) $l['imei']), trim((string) $l['serial'])) === 0;
  @endphp
  <div class="lbl {{ $l['imei2'] ? 'two' : 'one' }}">
    <div class="lbl__top">
      <span class="lbl__name">{{ $l['name'] }}</span>
      <span class="lbl__co">{{ $company }}</span>
    </div>
    <div class="code">{!! $l['bar1'] !!}<b><small>{{ $snOnly ? 'S/N' : 'IMEI1' }}</small>{{ $l['imei'] }}</b></div>
    @if ($l['imei2'])
      <div class="code">{!! $l['bar2'] !!}<b><small>IMEI2</small>{{ $l['imei2'] }}</b></div>
    @endif
    @if ($l['serial'] && ! $snOnly)
      <div class="sn">S/N {{ $l['serial'] }}</div>
    @endif
  </div>
@endforeach
</div>
</body>
</html>
