<?php

declare(strict_types=1);

use App\Core\Http\PagePolicy;
use App\Core\Logging\AllowlistProcessor;
use App\Core\Ui\ThemeScript;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Monolog\Level;
use Monolog\LogRecord;
use Tests\Support\FlowsFixtures;
use Tests\Support\SiteFixtures;

uses(RefreshDatabase::class);

/*
 * plan-WP-25 decision 24: what a browser may do on a page of ours. One class writes the policy of the pages. "report" only tells us what it
 * would have stopped, "strict" stops it. The policies of files, of an export and of the page that checks a paper are stricter and stay alone.
 */

beforeEach(function (): void {
    SiteFixtures::boot();
    SiteFixtures::content();
    config(['core.page_policy' => 'strict', 'services.live.public_url' => 'wss://live.dorodi.test:443', 'services.livekit.public_url' => 'wss://calls.dorodi.test']);
});

/** @return array<string, string> the policy, by directive */
function policyOf(TestResponse $answer, string $header = 'Content-Security-Policy'): array
{
    expect($answer->headers->all(strtolower($header)))->toHaveCount(1);
    $parts = [];
    foreach (explode('; ', (string) $answer->headers->get($header)) as $part) {
        [$name, $value] = [...explode(' ', $part, 2), ''];
        expect($parts)->not->toHaveKey($name);
        $parts[$name] = $value;
    }

    return $parts;
}

/** @return list<string> the text of every script in the page that a browser would run from the page itself */
function scriptsInside(string $html): array
{
    preg_match_all('#<script\b([^>]*)>(.*?)</script>#s', $html, $found, PREG_SET_ORDER);

    return array_values(array_map(fn (array $one): string => $one[2], array_filter($found, fn (array $one): bool => ! str_contains($one[1], 'src=')
        && preg_match('/type="(application\/(ld\+)?json)"/', $one[1]) !== 1)));
}

it('lets a page run our own scripts and nothing from elsewhere', function (string $address): void {
    $policy = policyOf($this->withoutVite()->get($address));

    expect($policy)->toMatchArray([
        'default-src' => "'self'", 'object-src' => "'none'", 'base-uri' => "'self'", 'frame-ancestors' => "'none'", 'frame-src' => "'none'", 'form-action' => "'self'",
        'connect-src' => "'self' wss://live.dorodi.test:443", 'img-src' => "'self' data: blob:", 'media-src' => "'self' blob:", 'worker-src' => "'self' blob:", 'font-src' => "'self'",
    ])->and($policy['script-src'])->toStartWith("'self' ")->not->toContain('unsafe-inline')->not->toContain("'unsafe-eval'")->not->toContain('http')->not->toContain('*')->not->toContain('blob:')->not->toContain('data:');
})->with(['the website' => '/en', 'sign in' => '/app/sign-in', 'the office' => '/admin/sign-in', 'nothing there' => '/en/no-such-page', 'no route' => '/no/such/address']);

it('allows the one script that stands in a page by its fingerprint, and there is no other', function (string $address, string $theme, int $scripts): void {
    $answer = $this->withoutVite()->withUnencryptedCookie('appearance', $theme)->get($address)->assertOk();
    $inside = scriptsInside((string) $answer->getContent());

    expect($inside)->toHaveCount($scripts);
    foreach ($inside as $script) {
        expect(policyOf($answer)['script-src'])->toContain("'sha256-".base64_encode(hash('sha256', $script, true))."'");
    }
    // A handler in a tag would be stopped as well, and nobody would see why a button is dead.
    expect((string) $answer->getContent())->not->toMatch('/<[a-z][^>]*\son[a-z]+=/i')->not->toContain('javascript:')->not->toContain('nonce=');
})->with(['/en', '/app/sign-in'])->with(['light' => ['light', 0], 'dark' => ['dark', 0], 'as the device' => ['system', 1]]);

it('names one fingerprint and no more', function (): void {
    expect(substr_count(PagePolicy::text(), 'sha256-'))->toBe(1)->and(PagePolicy::text())->toContain(ThemeScript::fingerprint())->not->toContain('nonce-');
});

it('first only tells, and stops what was stopped before', function (): void {
    config(['core.page_policy' => 'report']);
    $answer = $this->withoutVite()->get('/app/sign-in');

    expect(policyOf($answer))->toBe(['object-src' => "'none'", 'base-uri' => "'self'", 'frame-ancestors' => "'none'"]);
    $told = policyOf($answer, 'Content-Security-Policy-Report-Only');
    config(['core.page_policy' => 'strict']);
    $strict = $this->withoutVite()->get('/app/sign-in');
    expect($told)->toBe(policyOf($strict))->and($strict->headers->has('Content-Security-Policy-Report-Only'))->toBeFalse();
});

it('is not switched off by a caller', function (array $headers, string $query): void {
    $usual = policyOf($this->withoutVite()->get('/app/sign-in'));

    expect(policyOf($this->flushHeaders()->withHeaders($headers)->get('/app/sign-in'.$query)))->toBe($usual);
})->with([
    'a query' => [[], '?page_policy=report&csp=off&nonce=x'],
    'a header of the same name' => [['Content-Security-Policy' => 'script-src *', 'Content-Security-Policy-Report-Only' => '*'], ''],
    'another host' => [['X-Forwarded-Host' => 'evil.test', 'X-Forwarded-Proto' => 'https', 'Origin' => 'https://evil.test'], ''],
    'another kind of answer' => [['Accept' => 'text/html;charset=evil', 'Purpose' => 'prefetch'], ''],
]);

it('leaves the stricter policy of a file alone', function (string $mode): void {
    config(['core.page_policy' => $mode]);
    Route::middleware('web')->get('_test/file', fn () => response('%PDF', 200, ['Content-Type' => 'application/pdf', 'Content-Security-Policy' => "default-src 'none'; sandbox"]));
    $file = $this->get('/_test/file');

    expect($file->headers->all('content-security-policy'))->toBe(["default-src 'none'; sandbox"])->and($file->headers->has('Content-Security-Policy-Report-Only'))->toBeFalse()
        ->and($file->headers->get('X-Content-Type-Options'))->toBe('nosniff');
})->with(['report', 'strict']);

it('gives every answer the small headers, and only a safe line the one that keeps it safe', function (): void {
    foreach (['/en', '/app/sign-in', '/api/v1/health', '/no/such/address'] as $address) {
        $plain = $this->withoutVite()->get('http://localhost'.$address)->headers;
        expect($plain->get('X-Content-Type-Options'))->toBe('nosniff', $address)->and($plain->get('Referrer-Policy'))->toBe('same-origin', $address)
            ->and($plain->has('Strict-Transport-Security'))->toBeFalse($address);
        expect($this->get('https://localhost'.$address)->headers->get('Strict-Transport-Security'))->toBe('max-age=31536000', $address);
    }
    // Only a proxy we trust may say that the line was safe.
    expect($this->withHeaders(['X-Forwarded-Proto' => 'https'])->get('http://localhost/en')->headers->has('Strict-Transport-Security'))->toBeFalse();
});

it('keeps the signed-in sides out of every search engine, also when the website is open to them', function (): void {
    SiteFixtures::setting('site.indexing_enabled', true);
    SiteFixtures::setting('system.sample_mode', false);
    expect($this->withoutVite()->get('/en')->headers->has('X-Robots-Tag'))->toBeFalse();

    foreach (['/app/sign-in', '/console/sign-in', '/admin/sign-in', '/app', '/api/v1/health'] as $address) {
        expect($this->get($address)->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow', $address);
    }
});

it('keeps the website in the cache of a browser, and what lies there stays good', function (): void {
    $first = $this->get('/en')->assertOk();
    $again = $this->get('/en')->assertOk();
    $tag = (string) $first->headers->get('ETag');
    $held = $this->withHeaders(['If-None-Match' => $tag])->get('/en')->assertStatus(304);

    // Nothing in the page belongs to one answer alone, so the kept page and a later policy always fit.
    expect($again->headers->get('ETag'))->toBe($tag)->not->toBe('')->and($again->getContent())->toBe($first->getContent())
        ->and(policyOf($held))->toBe(policyOf($first));
});

it('opens the line to our live server from any page, because a move inside the app keeps the policy of the first one', function (): void {
    $user = FlowsFixtures::patient();
    FlowsFixtures::webSignIn($user, 'app');

    expect(policyOf($this->withoutVite()->get('/app')))->toBe(policyOf($this->flushSession()->get('/en')));
});

describe('the place that takes the reports', function (): void {
    beforeEach(function (): void {
        $this->lines = [];
        Log::listen(function ($line): void {
            if (str_starts_with($line->message, 'page policy')) {
                $this->lines[] = $line->context;
            }
        });
        $this->tell = fn (mixed $body): TestResponse => $this->call('POST', '/policy-reports', server: ['CONTENT_TYPE' => 'application/csp-report'], content: is_string($body) ? $body : (string) json_encode($body));
        $this->report = fn (array $change = []): array => ['csp-report' => [
            'document-uri' => 'http://localhost/app/people/0193b6f2-7c1a-7000-8000-000000000001/bookings?name=Rahima', 'effective-directive' => 'script-src-elem',
            'blocked-uri' => 'https://evil.test/a.js?phone=01811000001', 'script-sample' => 'Rahima', 'referrer' => 'http://localhost/app/secret', ...$change]];
    });

    it('keeps which rule, which page and which host, and nothing of a person', function (): void {
        ($this->tell)(($this->report)())->assertNoContent();

        expect($this->lines)->toBe([['check' => 'script-src-elem', 'route' => 'app/people/{person}/bookings', 'reason' => 'https://evil.test']]);
        // Our log drops every word it does not know, and then the line would say nothing.
        $kept = (new AllowlistProcessor)(new LogRecord(new DateTimeImmutable, 'test', Level::Warning, 'page policy', $this->lines[0]));
        expect($kept->context)->toBe($this->lines[0]);
    });

    it('hears from a page that broke while it was shown: the kind of the error and the page, nothing else', function (mixed $name, array $line): void {
        $lines = [];
        Log::listen(function ($one) use (&$lines): void {
            $lines[] = [$one->level, $one->message, $one->context];
        });
        $body = ['page-error' => ['document-uri' => 'http://localhost/admin/money/payments/0193b6f2-7c1a-7000-8000-000000000001?name=Rahima', 'name' => $name, 'message' => 'Rahima, 01811000001']];
        ($this->tell)($body)->assertNoContent();
        ($this->tell)($body)->assertNoContent();

        expect($lines)->toBe([['warning', 'page error: a page broke while a browser showed it', $line]]);
    })->with([
        'a kind we know' => ['RangeError', ['check' => 'page-error', 'route' => 'admin/money/payments/{payment}', 'reason' => 'RangeError']],
        'something else' => ["Rahima\nfake line", ['check' => 'page-error', 'route' => 'admin/money/payments/{payment}', 'reason' => 'Error']],
        'no word at all' => [['x'], ['check' => 'page-error', 'route' => 'admin/money/payments/{payment}', 'reason' => 'Error']],
    ]);

    it('says the same thing once an hour', function (): void {
        foreach (range(1, 5) as $ignored) {
            ($this->tell)(($this->report)())->assertNoContent();
        }
        expect($this->lines)->toHaveCount(1);
    });

    it('keeps quiet about what is no report', function (mixed $body): void {
        ($this->tell)($body)->assertNoContent();
        expect($this->lines)->toBe([]);
    })->with([
        'nothing' => [''], 'no json' => ['<x>'], 'a list' => [[1, 2]], 'a word' => [['csp-report' => 'x']],
        'a rule we do not know' => [['csp-report' => ['effective-directive' => "script-src\nfake line", 'document-uri' => 'http://localhost/en', 'blocked-uri' => 'inline']]],
        'an extension of the browser' => [['csp-report' => ['effective-directive' => 'script-src-elem', 'document-uri' => 'http://localhost/en', 'blocked-uri' => 'chrome-extension']]],
        'too long' => [['csp-report' => ['effective-directive' => 'script-src-elem', 'document-uri' => 'http://localhost/en', 'blocked-uri' => 'inline', 'script-sample' => str_repeat('a', 9000)]]],
    ]);

    it('takes twenty in a minute from one place', function (): void {
        foreach (range(1, 20) as $ignored) {
            ($this->tell)('')->assertNoContent();
        }
        ($this->tell)('')->assertStatus(429);
    });

    it('is the address both policies name', function (): void {
        expect(policyOf($this->withoutVite()->get('/en'))['report-uri'])->toBe('/policy-reports');
    });
});
