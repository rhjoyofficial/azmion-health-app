{{-- A signed prescription (App\Modules\Prescriptions\Documents\PrescriptionPage, plan-WP-17 decisions 27 to 31). Every value is printed as text; App\Core\Documents\PrintPage checks the rest: no script, no address, only shapes drawn here. --}}
<!doctype html>
<html lang="bn">
<head>
<meta charset="utf-8">
<title>{{ $words->number }}</title>
<style>
@include('documents.fonts')
@page {
size: A4; margin: 14mm 14mm 18mm;
@bottom-left { content: "{{ $words->number }}, {{ $both('version', ['n' => (string) $words->version]) }}"; font: 10pt 'Hind Siliguri'; color: #000; }
@bottom-right { content: "{{ $both('page') }} " counter(page) " / " counter(pages); font: 10pt 'Hind Siliguri'; color: #000; }
}
* { box-sizing: border-box; }
body { margin: 0; color: #000; font-family: 'Hind Siliguri'; font-size: 12pt; line-height: 1.4; }
p, h1, h2, dl, dd, ul { margin: 0; }
h1 { font-size: 17pt; line-height: 1.3; }
h2 { font-size: 13pt; margin-top: 5mm; break-after: avoid; }
.en { font-size: 10.5pt; }
.frame { border: 1.2mm solid #000; padding: 2mm 4mm; margin-bottom: 4mm; text-align: center; font-size: 15pt; font-weight: 700; }
.top { border-bottom: 0.5mm solid #000; padding-bottom: 3mm; overflow-wrap: anywhere; }
.issuer { font-size: 13pt; font-weight: 700; }
.facts { display: grid; grid-template-columns: 40mm 1fr; row-gap: 0.5mm; margin-top: 3mm; }
.facts dt { grid-column: 1; }
.facts dd { grid-column: 2; font-weight: 700; overflow-wrap: anywhere; }
.medicine { border-top: 0.5mm solid #000; padding: 2.5mm 0; break-inside: avoid; }
.contents { font-size: 15pt; font-weight: 700; line-height: 1.3; overflow-wrap: anywhere; }
.name { font-size: 12pt; overflow-wrap: anywhere; }
.pictures { border-collapse: collapse; margin: 2mm 0; }
.pictures td { border: 0.3mm solid #000; padding: 1mm 2mm; min-width: 19mm; text-align: center; vertical-align: bottom; line-height: 1.2; font-size: 10.5pt; }
.pictures svg { width: 11mm; height: 11mm; display: block; margin: 0 auto 1mm; }
.value { display: block; font-size: 17pt; font-weight: 700; }
.said { display: block; font-size: 13pt; font-weight: 700; }
.boxes { display: flex; justify-content: center; margin-bottom: 1mm; }
.boxes span { border: 0.3mm solid #000; min-width: 7mm; padding: 1mm 0.8mm; font-size: 10pt; }
.boxes .on { background: #000; color: #fff; font-weight: 700; }
.sheet { display: table; margin: 1mm auto 0; border: 0.5mm solid #000; border-top-width: 2.5mm; padding: 0.5mm 3mm; }
.how { font-size: 13pt; }
.own { margin-top: 1mm; white-space: pre-line; overflow-wrap: anywhere; }
.end { border-top: 0.5mm solid #000; border-bottom: 0.5mm solid #000; padding: 1.5mm 0; font-weight: 700; break-inside: avoid; }
.text { white-space: pre-line; overflow-wrap: anywhere; }
.check { display: flex; align-items: center; margin-top: 6mm; break-inside: avoid; }
.check svg { width: 32mm; height: 32mm; flex: none; margin-right: 4mm; }
.address { font-size: 13pt; font-weight: 700; overflow-wrap: anywhere; }
</style>
</head>
<body>
<main>
@foreach ($marks as $mark)
<p class="frame">{{ $mark['bn'] }}<br>{{ $mark['en'] }}</p>
@endforeach
@if ($isSample)
<p class="frame">{{ $both('sample') }}</p>
@endif
<header class="top">
<p class="issuer">{{ $issuer['name'] ?? '' }}</p>
@isset($issuer['address'])
<p>{{ $issuer['address'] }}</p>
@endisset
@isset($issuer['phone'])
<p>{{ $both('phone', ['phone' => $issuer['phone']]) }}</p>
@endisset
</header>
<dl class="facts">
<dt>{{ $both('doctor') }}</dt>
<dd>{{ implode(', ', array_filter(array_unique([$words->doctorNameBn, $words->doctorNameEn]))) }}<br>{{ $words->doctorDegrees }}<br>{{ $both('bmdc', ['number' => $words->bmdcNumber]) }}</dd>
<dt>{{ $both('patient') }}</dt>
<dd>{{ $words->patientName }}@foreach ($patient as $fact), {{ implode(' / ', array_filter(array_unique($fact))) }}@endforeach</dd>
<dt>{{ $both('date') }}</dt>
<dd>{{ $date }}, {{ $both("label.{$words->label}") }}</dd>
<dt>{{ $both('number') }}</dt>
<dd>{{ $words->number }}, {{ $both('version', ['n' => (string) $words->version]) }}</dd>
<dt>{{ $both('diagnosis') }}</dt>
<dd>{{ $words->diagnosis }}</dd>
</dl>
<h2>{{ $both('medicines') }}</h2>
@foreach ($lines as $line)
<section class="medicine">
<p class="contents">{{ $loop->iteration }}. {{ $line['contents'] }}</p>
<p class="name">{{ $line['name'] }}, {{ implode(' / ', $line['route']) }}</p>
<table class="pictures"><tbody><tr>
@foreach ($line['pictures'] as [$bn, $en])
<td>
@if ($bn->drawing !== null)
<svg viewBox="0 0 48 48" fill="none" stroke="#000" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">@foreach ($drawings[$bn->drawing]['circles'] as $circle)<circle cx="{{ $circle['cx'] }}" cy="{{ $circle['cy'] }}" r="{{ $circle['r'] }}"/>@endforeach @foreach ($drawings[$bn->drawing]['paths'] as $path)<path d="{{ $path }}"/>@endforeach</svg>
@endif
@if ($bn->boxes !== [])
<div class="boxes">@foreach ($bn->boxes as $i => $box)<span class="{{ $box['on'] ? 'on' : 'off' }}">{{ $box['text'] }}@if ($en->boxes[$i]['text'] !== $box['text'])<br>{{ $en->boxes[$i]['text'] }}@endif</span>@endforeach</div>
@endif
@if ($bn->label !== null)
{{ $bn->label }}<br><span lang="en">{{ $en->label }}</span>
@endif
@if ($bn->value !== null)
<strong class="{{ $bn->label === null ? 'said' : 'value' }} {{ $bn->picture === 'calendar_sheet' ? 'sheet' : '' }}">{{ $bn->value }}</strong>
@if ($en->value !== $bn->value)
<span lang="en">{{ $en->value }}</span>
@endif
@endif
</td>
@endforeach
</tr></tbody></table>
<p class="how">{{ $line['sentenceBn'] }}</p>
<p class="en" lang="en">{{ $line['sentenceEn'] }}</p>
@if ($line['ownWords'] !== null)
<p class="own">{{ $line['ownWords'] }}</p>
@endif
@if ($line['toSell'] !== null)
<p>{{ $both('to_sell') }}: <strong>{{ $line['toSell']['bn'] }} / {{ $line['toSell']['en'] }}</strong></p>
@endif
</section>
@endforeach
<p class="end">{{ $lines === [] ? $both('none') : $both('end', ['n' => (string) count($lines)]) }}</p>
@if ($words->tests !== [])
<h2>{{ $both('tests') }}</h2>
<ul>
@foreach ($words->tests as $test)
<li class="text">{{ implode(': ', array_filter([$test['name'], $test['note']])) }}</li>
@endforeach
</ul>
@endif
@if ($words->adviceBn !== null || $words->adviceEn !== null)
<h2>{{ $both('advice') }}</h2>
@if ($words->adviceBn !== null)
<p class="text">{{ $words->adviceBn }}</p>
@endif
@if ($words->adviceEn !== null)
<p class="text" lang="en">{{ $words->adviceEn }}</p>
@endif
@endif
@if ($followUpOn !== null)
<h2>{{ $both('follow_up') }}</h2>
<p><strong>{{ $followUpOn }}</strong></p>
@endif
<div class="check">
<svg viewBox="0 0 {{ $qr->size }} {{ $qr->size }}"><path d="{{ $qr->path }}"/></svg>
<div>
<p>{{ $say('scan')['bn'] }}<br><span lang="en">{{ $say('scan')['en'] }}</span></p>
<p>{{ $both('begins') }}</p>
<p class="address">{{ $address }}</p>
@if ($checkNumber !== null)
<p>{{ $both('check_number') }}: <strong>{{ $checkNumber }}</strong></p>
@endif
</div>
</div>
</main>
</body>
</html>
