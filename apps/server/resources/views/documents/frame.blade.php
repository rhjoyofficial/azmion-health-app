{{-- The sheet of every paper about money. What stands on it is checked by App\Core\Documents\PrintPage: no script, no picture, no address. --}}
<!doctype html>
<html lang="{{ $locale }}">
<head>
<meta charset="utf-8">
<title>{{ $title }}</title>
<style>
@include('documents.fonts')
@page { size: A4; margin: 18mm; }
* { box-sizing: border-box; }
body { margin: 0; color: #16211f; font-family: 'Hind Siliguri'; font-size: 11pt; line-height: 1.5; }
html[lang="en"] body { font-family: 'Inter', 'Hind Siliguri'; font-size: 10.5pt; }
p, h1, dl, dd { margin: 0; }
h1 { font-size: 17pt; line-height: 1.3; }
.test { margin-bottom: 6mm; border: 0.6mm solid #16211f; padding: 2mm 4mm; text-align: center; font-size: 13pt; font-weight: 700; }
.top { border-bottom: 0.3mm solid #8a9693; padding-bottom: 5mm; margin-bottom: 6mm; overflow-wrap: anywhere; }
.issuer { font-size: 13pt; font-weight: 700; }
.facts { display: grid; grid-template-columns: 42mm 1fr; row-gap: 1mm; margin: 4mm 0 7mm; }
.facts dt { color: #4b5856; grid-column: 1; }
.facts dd { grid-column: 2; overflow-wrap: anywhere; }
table { width: 100%; border-collapse: collapse; }
th, td { border-bottom: 0.2mm solid #c3cbc9; padding: 2.2mm 0; text-align: left; font-weight: 400; }
th.sum, td.sum { text-align: right; white-space: nowrap; }
thead th { color: #4b5856; }
tfoot th, tfoot td { border-bottom: 0.5mm solid #16211f; font-weight: 700; }
.foot { margin-top: 9mm; color: #4b5856; }
</style>
</head>
<body>
@yield('page')
</body>
</html>
