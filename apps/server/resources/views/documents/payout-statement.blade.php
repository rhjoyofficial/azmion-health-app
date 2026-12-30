{{-- The paper of one payment to a doctor (App\Modules\Payments\Support\StatementPage). Every value is printed as text. --}}
@extends('documents.frame', ['title' => __('earnings.statement.title')])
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
</header>
<h1>{{ __('earnings.statement.title') }}</h1>
<dl class="facts">
@foreach ($facts as $word => $value)
<dt>{{ __($word) }}</dt>
<dd>{{ $value }}</dd>
@endforeach
</dl>
<table>
<tbody><tr><th scope="row">{{ __('earnings.statement.sum') }}</th><td class="sum">{{ $total }}</td></tr></tbody>
</table>
<dl class="facts">
<dt>{{ __('papers.in_words') }}</dt>
<dd>{{ $inWords }}</dd>
</dl>
</main>
@endsection
