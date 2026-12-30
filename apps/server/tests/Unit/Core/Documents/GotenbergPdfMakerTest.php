<?php

declare(strict_types=1);

use App\Core\Documents\GotenbergPdfMaker;
use App\Core\Documents\PdfMaker;
use App\Core\Documents\PdfNotMade;
use App\Core\Documents\PrintPage;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\PaperFixtures;

/* The container that makes a PDF (plan-WP-13 decision 36): what it is given, and that nothing but a whole PDF of the expected pages comes back. */

const PDF13_ADDRESS = 'http://pdf.test:3000/forms/chromium/convert/html';

beforeEach(function (): void {
    config(['core.pdf' => ['url' => 'http://pdf.test:3000', 'connect_seconds' => 2, 'total_seconds' => 20]]);
    Http::preventStrayRequests();
    $this->page = new PrintPage('<!doctype html><html lang="bn"><head><meta charset="utf-8"><title>T</title></head><body><p>গোপন লেখা</p></body></html>');
    $this->made = fn (?int $pages = null): string => app(PdfMaker::class)->make($pages === null ? $this->page : new PrintPage($this->page->html, $pages));
    $this->why = function (Closure $work): PdfNotMade {
        try {
            $work();
        } catch (PdfNotMade $e) {
            return $e;
        }
        throw new LogicException('it was made');
    };
});

it('sends the page and our own fonts, and nothing else', function (): void {
    Http::fake([PDF13_ADDRESS => Http::response(PaperFixtures::pdf('one'))]);

    expect(app(PdfMaker::class))->toBeInstanceOf(GotenbergPdfMaker::class)->and(($this->made)())->toBe(PaperFixtures::pdf('one'));

    Http::assertSentCount(1);
    Http::assertSent(function (Request $request): bool {
        $files = array_filter($request->data(), static fn (array $part): bool => $part['name'] === 'files');
        expect($request->method())->toBe('POST')->and($request->url())->toBe(PDF13_ADDRESS)
            ->and(array_column($files, 'filename'))->toBe(['index.html', ...PrintPage::FONTS])
            ->and(array_values(array_diff(array_column($request->data(), 'name'), ['files'])))->toBe(['preferCssPageSize', 'printBackground', 'failOnResourceLoadingFailed'])
            ->and($request->body())->toContain($this->page->html);

        return true;
    });
});

it('counts the pages', function (): void {
    Http::fake([PDF13_ADDRESS => Http::response(PaperFixtures::pdf('two', 2))]);

    expect(($this->made)(2))->toBe(PaperFixtures::pdf('two', 2))->and(($this->why)(fn () => ($this->made)(1))->isAway)->toBeFalse();
});

it('takes a paper of any length up to the most it may have', function (): void {
    Http::fake([PDF13_ADDRESS => Http::sequence([Http::response(PaperFixtures::pdf('three', 3)), Http::response(PaperFixtures::pdf('four', 4))])]);
    $make = fn (): string => app(PdfMaker::class)->make(new PrintPage($this->page->html, 1, 3));

    expect($make())->toBe(PaperFixtures::pdf('three', 3))
        ->and(($this->why)($make)->getMessage())->toContain('4 pages instead of 1 to 3');
});

it('is away: it says so, and the page can be tried again', function (Closure $answer): void {
    Http::fake([PDF13_ADDRESS => $answer]);

    $why = ($this->why)($this->made);

    expect($why->isAway)->toBeTrue()->and($why->getMessage())->not->toContain('গোপন', 'pdf.test');
})->with([
    'down' => [fn () => throw new ConnectionException('cURL error 7: Failed to connect to pdf.test port 3000')],
    'too slow' => [fn () => throw new ConnectionException('cURL error 28: Operation timed out')],
    'busy' => [fn () => Http::response('Too Many Requests', 429)],
    'full' => [fn () => Http::response('Service Unavailable', 503)],
    'broken' => [fn () => Http::response('Internal Server Error', 500)],
]);

it('takes no answer that is not a whole PDF', function (Closure $answer): void {
    Http::fake([PDF13_ADDRESS => $answer]);

    $why = ($this->why)($this->made);

    expect($why->isAway)->toBeFalse()->and($why->getMessage())->not->toContain('গোপন', 'pdf.test');
})->with([
    'words' => [fn () => Http::response('<html>hello</html>')],
    'nothing' => [fn () => Http::response('')],
    'half a file' => [fn () => Http::response(substr(PaperFixtures::pdf('one'), 0, 200))],
    'a script inside' => [fn () => Http::response(str_replace('/Type /Catalog', '/Type /Catalog /OpenAction << /S /JavaScript /JS (x) >>', PaperFixtures::pdf('one')))],
    'the page was refused' => [fn () => Http::response('Invalid form data', 400)],
    'another address' => [fn () => Http::response('', 302, ['Location' => 'http://evil.test'])],
]);
