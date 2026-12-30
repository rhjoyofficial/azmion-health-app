{{-- The page that checks a paper (App\Modules\Prescriptions\Http\Site\CheckPageView, plan-WP-17 decisions 32 to 35): no script, no file from anywhere, readable on the oldest phone. Every value is printed as text. --}}
<!doctype html>
<html lang="{{ $locale }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>{{ $say('title') }} - {{ $brand }}</title>
<style>
* { box-sizing: border-box; }
body { margin: 0; background: #fff; color: #101828; font: 18px/1.5 "Hind Siliguri", "Noto Sans Bengali", Vrinda, Arial, sans-serif; }
main { max-width: 640px; margin: 0 auto; padding: 16px; }
p, h1, h2, dl, dd, ol { margin: 0 0 12px; }
.top { display: block; padding: 12px 16px; border-bottom: 1px solid #98a2b3; }
.top a { float: right; }
a { color: #0b4a8f; }
.state { border: 4px solid; padding: 16px; margin-bottom: 16px; }
.state h1 { font-size: 30px; line-height: 1.2; margin-bottom: 8px; overflow-wrap: anywhere; }
.state p:last-child { margin-bottom: 0; }
.genuine { border-color: #05603a; background: #ecfdf3; }
.replaced, .cancelled, .not_found { border-color: #b42318; background: #fef3f2; }
.not_confirmed, .too_many { border-color: #93370d; background: #fffaeb; }
.sample { border: 3px dashed #101828; padding: 8px 16px; font-weight: 700; }
dt { font-size: 16px; }
dd { font-weight: 700; overflow-wrap: anywhere; }
.address { border: 1px solid #98a2b3; padding: 12px 16px; margin-bottom: 16px; }
.address strong { display: block; overflow-wrap: anywhere; }
.problem { border-left: 6px solid #b42318; padding: 8px 12px; }
label { display: block; font-weight: 700; margin-bottom: 4px; }
input { width: 100%; max-width: 240px; min-height: 48px; padding: 8px 12px; border: 2px solid #475467; font: inherit; font-size: 22px; letter-spacing: 2px; }
button { display: block; min-height: 48px; margin-top: 12px; padding: 8px 24px; border: 0; background: #0b4a8f; color: #fff; font: inherit; font-weight: 700; }
input:focus, button:focus, a:focus { outline: 3px solid #f79009; outline-offset: 2px; }
li { border-top: 1px solid #98a2b3; padding: 8px 0; overflow-wrap: anywhere; }
li strong { display: block; font-size: 20px; }
.call { display: inline-block; min-height: 48px; padding: 8px 0; font-weight: 700; }
</style>
</head>
<body>
<header class="top">
<strong>{{ $brand }}</strong>
@if ($path !== null)
<a href="/{{ $other }}{{ substr($path, 3) }}" lang="{{ $other }}">{{ $say('other_language') }}</a>
@endif
</header>
<main>
@if ($isSample)
<p class="sample">{{ $say('sample') }}</p>
@endif
<div class="state {{ $state }}">
<h1><span aria-hidden="true">{{ ['genuine' => '✓', 'too_many' => '!', 'not_confirmed' => '!'][$state] ?? '✕' }}</span> {{ $say("state.{$state}.word") }}</h1>
<p>{{ $say("state.{$state}.what", ['date' => (string) $endedOn, 'version' => (string) $version]) }}</p>
</div>
@if ($base !== null)
<p class="address">{{ $say('address') }} <strong>{{ $base }}</strong></p>
@endif
@if ($facts !== [])
<dl>
@foreach ($facts as $word => $value)
<dt>{{ $word }}</dt>
<dd>{{ $value }}</dd>
@endforeach
</dl>
@endif
@if ($problem !== null)
<p class="problem" role="alert">{{ $say("number.{$problem}") }}</p>
@endif
@if ($hasForm)
<h2>{{ $say('number.head') }}</h2>
<form method="post" action="{{ $path }}">
<label for="number">{{ $say('number.label') }}</label>
<p id="number-help">{{ $say('number.help') }}</p>
<input id="number" name="number" inputmode="numeric" autocomplete="off" maxlength="12" required aria-describedby="number-help">
<button type="submit">{{ $say('number.show') }}</button>
</form>
@endif
@if ($compared !== null)
<h2>{{ $say('compare.head') }}</h2>
<p>{{ $say('compare.what') }}</p>
<dl>
<dt>{{ $say('compare.initials') }}</dt>
<dd>{{ $compared->initials }}</dd>
<dt>{{ $say('compare.age') }}</dt>
<dd>{{ $ageGroup }}</dd>
</dl>
<ol>
@foreach ($compared->lines as $line)
<li><strong>{{ $line['contents'] }}</strong>{{ $line['name'] }}, {{ $line['route'] }}<br>{{ $line['how'] }}@if ($line['toSell'] !== null)<br>{{ $say('compare.to_sell', ['pieces' => $line['toSell']]) }}@endif</li>
@endforeach
</ol>
@endif
@if ($dial !== null)
<p><a class="call" href="tel:{{ $dial }}">{{ $say('call', ['phone' => $phone]) }}</a></p>
@elseif ($phone !== '')
<p class="call">{{ $say('call', ['phone' => $phone]) }}</p>
@endif
</main>
</body>
</html>
