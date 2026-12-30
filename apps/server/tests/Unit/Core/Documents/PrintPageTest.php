<?php

declare(strict_types=1);

use App\Core\Documents\PrintPage;

/*
 * A page that becomes a PDF names nothing outside of itself (plan-WP-13 decision 36): the PDF maker answers 200 even when it has blocked an
 * outside picture, so the page is refused before it leaves us. Only what is on a short list may stand in it.
 */

function pdf13_html(string $body = '<p>Hello</p>', string $style = 'p{margin:0}'): string
{
    return "<!doctype html><html lang=\"bn\"><head><meta charset=\"utf-8\"><title>A paper</title><style>{$style}</style></head><body>{$body}</body></html>";
}

it('takes a page of plain text, tables and our own fonts', function (): void {
    $fonts = implode('', array_map(static fn (string $font): string => "@font-face{font-family:x;src:url(\"{$font}\") format(\"woff2\")}", PrintPage::FONTS));
    $page = new PrintPage(pdf13_html('<main class="a"><h1>A</h1><p>src=http://evil.test and file:///etc/passwd as words</p><table><thead><tr><th scope="col">x</th></tr></thead>'
        .'<tbody><tr><td colspan="2">y &lt;img src=x&gt;</td></tr></tbody></table><dl><dt>a</dt><dd><strong>b</strong><br></dd></dl></main>', $fonts), 2);

    expect($page->pages)->toBe(2)->and(PrintPage::FONTS)->not->toBeEmpty();
    foreach (PrintPage::FONTS as $font) {
        expect(is_file(PrintPage::fontPath($font)))->toBeTrue($font);
    }
});

it('refuses every way out of the page', function (string $html): void {
    expect(fn () => new PrintPage($html))->toThrow(InvalidArgumentException::class);
})->with([
    'a picture' => [pdf13_html('<img src="http://evil.test/x.png">')],
    'a picture of ours' => [pdf13_html('<img src="data:image/png;base64,AAAA">')],
    'a script' => [pdf13_html('<script>1</script>')],
    'a frame with a file' => [pdf13_html('<iframe src="file:///etc/passwd"></iframe>')],
    'an object' => [pdf13_html('<object data="file:///etc/passwd"></object>')],
    'a link' => [pdf13_html('<a href="http://evil.test">x</a>')],
    'a drawing' => [pdf13_html('<svg><use href="http://evil.test"/></svg>')],
    'a form' => [pdf13_html('<form action="http://evil.test"><button>x</button></form>')],
    'an event' => [pdf13_html('<p onclick="x()">x</p>')],
    'a style on an element' => [pdf13_html('<p style="background:url(http://evil.test)">x</p>')],
    'another table picture' => [pdf13_html('<table background="http://evil.test"><tr><td>x</td></tr></table>')],
    'a second style in the body' => [pdf13_html('<style>@import "http://evil.test";</style>')],
    'an imported style' => [pdf13_html('<p>x</p>', '@import "http://evil.test/x.css";')],
    'an address in the style' => [pdf13_html('<p>x</p>', 'p{background:url(http://evil.test/x.png)}')],
    'an address without a scheme' => [pdf13_html('<p>x</p>', 'p{background:url(//evil.test/x.png)}')],
    'an address in capitals' => [pdf13_html('<p>x</p>', 'p{background:URL( "http://evil.test/x.png" )}')],
    'an address written with signs' => [pdf13_html('<p>x</p>', 'p{background:u\\72l(http://evil.test/x.png)}')],
    'a comment inside the word' => [pdf13_html('<p>x</p>', 'p{background:/**/url(/etc/passwd)}')],
    'a set of pictures' => [pdf13_html('<p>x</p>', 'p{background:image-set("http://evil.test/x.png" 1x)}')],
    'a font that is not ours' => [pdf13_html('<p>x</p>', '@font-face{font-family:x;src:url("other.woff2")}')],
    'a font of ours in another folder' => [pdf13_html('<p>x</p>', '@font-face{font-family:x;src:url("../hind-siliguri-latin-400.woff2")}')],
    'a redirect' => ['<!doctype html><html><head><meta charset="utf-8"><meta http-equiv="refresh" content="0;url=http://evil.test"></head><body>x</body></html>'],
    'a base' => ['<!doctype html><html><head><base href="http://evil.test"></head><body>x</body></html>'],
    'an outside style' => ['<!doctype html><html><head><link rel="stylesheet" href="http://evil.test/x.css"></head><body>x</body></html>'],
    'another language of markup' => [pdf13_html('<math><mtext>x</mtext></math>')],
    'a hidden template' => [pdf13_html('<template><img src="http://evil.test"></template>')],
    'nothing' => [''],
]);

it('takes shapes that are drawn on the page itself', function (): void {
    $drawing = '<svg class="pic" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 48 48" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round">'
        .'<circle cx="24" cy="24" r="9.5"/><path d="M24 3v7M8 8l5 5a1.5 1.5 0 0 1-2 -3z"/><rect x="1" y="2" width="3" height="4" fill="#000"/></svg>';

    expect(new PrintPage(pdf13_html("<p>{$drawing}</p><table><tbody><tr><td>{$drawing}</td></tr></tbody></table>")))->toBeInstanceOf(PrintPage::class);
});

it('refuses a drawing that could load, say or run something', function (string $inside, string $attributes = ''): void {
    expect(fn () => new PrintPage(pdf13_html("<svg viewBox=\"0 0 9 9\"{$attributes}>{$inside}</svg>")))->toThrow(InvalidArgumentException::class);
})->with([
    'a picture' => ['<image href="http://evil.test/x.png"/>'],
    'a picture the old way' => ['<image xlink:href="http://evil.test/x.png"/>'],
    'a style' => ['<style>@import "http://evil.test";</style>'],
    'a script' => ['<script>1</script>'],
    'a link' => ['<a href="http://evil.test"><path d="M0 0"/></a>'],
    'markup of ours inside' => ['<foreignObject><p>x</p></foreignObject>'],
    'a colour from an address' => ['<path d="M0 0" fill="url(http://evil.test#a)"/>'],
    'a filter' => ['<path d="M0 0" filter="url(http://evil.test#a)"/>'],
    'a style on a shape' => ['<path d="M0 0" style="fill:url(http://evil.test#a)"/>'],
    'an event' => ['<path d="M0 0" onclick="x()"/>'],
    'an event on the drawing' => ['<path d="M0 0"/>', ' onload="x()"'],
    'a movement' => ['<animate attributeName="href" to="http://evil.test"/>'],
    'a text' => ['hello'],
    'a text element' => ['<text>hello</text>'],
    'a drawing in a drawing' => ['<svg viewBox="0 0 1 1"></svg>'],
    'a path that is no path' => ['<path d="M0 0 url(x)"/>'],
]);

it('refuses a drawing in the head and shapes without a drawing', function (): void {
    expect(fn () => new PrintPage('<!doctype html><html><head><title>x</title></head><path d="M0 0"></path></html>'))->toThrow(InvalidArgumentException::class);
});

it('says how many sheets it may have', function (): void {
    expect((new PrintPage(pdf13_html(), 2))->mayHave(2))->toBeTrue()->and((new PrintPage(pdf13_html(), 2))->mayHave(3))->toBeFalse()
        ->and((new PrintPage(pdf13_html(), 1, 3))->mayHave(3))->toBeTrue()->and((new PrintPage(pdf13_html(), 1, 3))->mayHave(4))->toBeFalse()
        ->and(fn () => new PrintPage(pdf13_html(), 3, 2))->toThrow(InvalidArgumentException::class);
});

it('has at least one page', fn () => new PrintPage(pdf13_html(), 0))->throws(InvalidArgumentException::class);
