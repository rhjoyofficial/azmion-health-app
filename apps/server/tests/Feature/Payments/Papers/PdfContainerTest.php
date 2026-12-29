<?php

declare(strict_types=1);

use App\Core\Documents\PdfMaker;
use App\Core\Documents\PrintPage;
use App\Modules\Payments\Actions\Papers\IssuePaper;
use App\Modules\Payments\Support\PaperPage;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\PaperFixtures as Papers;
use Tests\Support\PayFixtures as Pay;

/*
 * The switches of the service `pdf` in infra/local/compose.yaml, each asked of the real container, past PrintPage, as if somebody had got
 * a page of their own through (plan-WP-13 decision 36). Without the container every test here is skipped and says so.
 *
 * To run it, start the service in a project of its own and let the container of the tests into its network:
 *   docker compose -p <mine> -f infra/local/compose.yaml up -d --no-deps pdf
 *   docker network connect --alias pdf <mine>_pdf <container of the tests>
 */

beforeEach(function (): void {
    $url = config()->string('core.pdf.url');
    // No test of Payments calls anybody outside (tests/Pest.php). This one asks our own container, and only that one.
    Http::allowStrayRequests(["{$url}/*"]);
    try {
        $isUp = Http::connectTimeout(1)->timeout(5)->get("{$url}/health")->successful();
    } catch (ConnectionException) {
        $isUp = false;
    }
    if (! $isUp) {
        $this->markTestSkipped('NOT PROVEN HERE: no PDF container answers. Start the service `pdf` and run this file again.');
    }
    /** A page past every check of ours. */
    $this->raw = static fn (string $body, array $fields = [], array $headers = []): Response => Http::timeout(20)->withHeaders($headers)
        ->attach('files', "<!doctype html><html><head><meta charset=\"utf-8\"></head><body>{$body}</body></html>", 'index.html')
        ->post("{$url}/forms/chromium/convert/html", $fields);
    $this->address = static fn (string $address): Response => Http::timeout(20)->asMultipart()->post("{$url}/forms/chromium/convert/url", ['url' => $address]);
    /** Is any text in it? A frame that stayed empty needs no font. */
    $this->hasText = static fn (Response $answer): bool => str_contains($answer->body(), '/Font');
});

it('makes a receipt with our fonts, in both languages, on one page', function (string $locale, string $font): void {
    Pay::boot();
    Queue::fake();
    $basket = Papers::bought(1_234_567);
    Papers::speaks(Papers::payer($basket), $locale);

    $pdf = app(PdfMaker::class)->make(app(PaperPage::class)->of(app(IssuePaper::class)->ofBasket($basket->id)[0]));

    preg_match_all('~/FontName\s*/(?:[A-Z]{6}\+)?([A-Za-z]+)~', $pdf, $names);
    expect($pdf)->toStartWith('%PDF-')->toContain('RCT-2027-000001')->and($names[1])->toContain($font)
        ->and(array_values(array_diff(array_unique($names[1]), ['HindSiliguri', 'Inter', 'InterVariable'])))->toBe([]);
    if (is_string($folder = getenv('PAPER_LOOK')) && $folder !== '') {
        file_put_contents("{$folder}/receipt-{$locale}.pdf", $pdf);
    }
})->with([['bn', 'HindSiliguri'], ['en', 'Inter']]);

it('makes the whole of a page of two sheets, and says so when it is not what was expected', function (): void {
    $two = '<!doctype html><html><head><meta charset="utf-8"><style>h1{break-after:page}</style></head><body><h1>1</h1><p>2</p></body></html>';

    expect(app(PdfMaker::class)->make(new PrintPage($two, 2)))->toStartWith('%PDF-')
        ->and(fn () => app(PdfMaker::class)->make(new PrintPage($two, 1)))->toThrow('2 pages instead of 1');
});

it('draws text in a frame, so that an empty one below means something', function (): void {
    expect(($this->hasText)(($this->raw)('hello')))->toBeTrue()->and(($this->hasText)(($this->raw)('<iframe></iframe>')))->toBeFalse();
});

it('opens no file of its own machine', function (): void {
    // The page may read what came with it, so a file that opens is seen here.
    $own = Http::timeout(20)->attach('files', '<!doctype html><html><body><iframe src="beside.html"></iframe></body></html>', 'index.html')
        ->attach('files', '<!doctype html><html><body>hello</body></html>', 'beside.html')
        ->post(config()->string('core.pdf.url').'/forms/chromium/convert/html');
    expect($own->status())->toBe(200)->and(($this->hasText)($own))->toBeTrue();

    // Two locks: our switch, and a rule of Gotenberg itself. Without the switch alone this stays green (tried 28 Dec 2026).
    $answer = ($this->raw)('<iframe src="file:///etc/passwd"></iframe>');
    expect($answer->status())->toBe(200)->and(($this->hasText)($answer))->toBeFalse();
});

it('opens no address of our own network', function (): void {
    $answer = ($this->raw)('<iframe src="http://127.0.0.1:3000/health"></iframe>');

    expect($answer->status())->toBe(200)->and(($this->hasText)($answer))->toBeFalse()->and(($this->address)('http://127.0.0.1:3000/health')->status())->toBe(403);
});

it('opens no address outside: the switch says no, not only the network', fn () => expect(($this->address)('http://1.1.1.1/')->status())->toBe(403));

it('runs no script', function (): void {
    expect(($this->hasText)(($this->raw)('<p id="x"></p><script>document.getElementById("x").textContent = "it ran"</script>')))->toBeFalse();
});

it('sends its answer to nobody else', function (): void {
    $answer = ($this->raw)('hello', headers: ['Gotenberg-Webhook-Url' => 'http://1.1.1.1/', 'Gotenberg-Webhook-Error-Url' => 'http://1.1.1.1/', 'Gotenberg-Webhook-Events-Url' => 'http://1.1.1.1/']);

    expect($answer->status())->toBe(200)->and($answer->body())->toStartWith('%PDF-');
});

it('fetches no file from an address', function (): void {
    $answer = ($this->raw)('hello', ['downloadFrom' => '[{"url":"http://1.1.1.1/x"}]']);

    expect($answer->status())->toBe(200)->and($answer->body())->toStartWith('%PDF-');
});

it('has none of its other tools', function (): void {
    $url = config()->string('core.pdf.url');

    expect(Http::attach('files', Papers::pdf(), 'a.pdf')->attach('files', Papers::pdf(), 'b.pdf')->post("{$url}/forms/pdf/merge")->status())->toBe(404)
        ->and(($this->raw)('hello', ['stages' => '[{"type":"flatten"}]'])->body())->not->toStartWith('%PDF-');
});
