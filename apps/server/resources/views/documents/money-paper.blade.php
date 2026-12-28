{{-- A receipt, an invoice or a credit note (App\Modules\Payments\Support\PaperPage). Every value is printed as text. --}}
@extends('documents.frame', ['title' => $number])
@section('page')
<main>
@if ($isTest)
<p class="test">{{ __('papers.test') }}</p>
@endif
<header class="top">
<p class="issuer">{{ $issuer['name'] }}</p>
<p>{{ $issuer['address'] }}</p>
@if ($issuer['phone'] !== '')
<p>{{ \App\Core\Ui\Words::get('papers.phone', ['phone' => $issuer['phone']]) }}</p>
@endif
@if ($issuer['bin'] !== '')
<p>{{ \App\Core\Ui\Words::get('papers.bin', ['bin' => $issuer['bin']]) }}</p>
@endif
</header>
<h1>{{ $kind }}</h1>
<dl class="facts">
@foreach ($facts as $word => $value)
<dt>{{ __($word) }}</dt>
<dd>{{ $value }}</dd>
@endforeach
</dl>
<table>
<thead><tr><th scope="col">{{ __('papers.what') }}</th><th scope="col" class="sum">{{ __('papers.amount') }}</th></tr></thead>
<tbody>
@foreach ($lines as [$what, $amount])
<tr><td>{{ $what }}</td><td class="sum">{{ $amount }}</td></tr>
@endforeach
</tbody>
<tfoot><tr><th scope="row">{{ __('papers.total') }}</th><td class="sum">{{ $total }}</td></tr></tfoot>
</table>
<dl class="facts">
<dt>{{ __('papers.in_words') }}</dt>
<dd>{{ $inWords }}</dd>
@if ($paidBy !== [])
<dt>{{ __('papers.paid_by') }}</dt>
@foreach ($paidBy as $word => $amount)
<dd class="way">{{ \App\Core\Ui\Words::get($word, ['taka' => $amount]) }}</dd>
@endforeach
@endif
</dl>
<p class="foot">{{ __('papers.no_vat_invoice') }}</p>
</main>
@endsection
