<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Modules\Web\Http\Requests\ContactRequest;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;

// Plan-WP-26 part 26a: what the holes found in our packages on 2 January 2027 could do to us. Each test was red with the packages of
// that day and holds the repair, so an older version can never come back unseen.

/** The address the app believes, for a call from 10.0.0.5 with these X-Forwarded-For lines. @param  list<string>  $lines */
function closedHolesIp(array $lines): string
{
    config(['trustedproxy.proxies' => ['10.0.0.5']]);
    Route::middleware('web')->get('/_closed-holes', fn (Request $request): string => (string) $request->ip());
    $request = Request::create('/_closed-holes', server: ['REMOTE_ADDR' => '10.0.0.5']);
    $request->headers->set('X-Forwarded-For', $lines);

    return (string) app(Kernel::class)->handle($request)->getContent();
}

/**
 * What PHP makes of a form whose field names are broken on purpose: some keys are missing, and what stands under `type` came from the
 * sender word for word, a path of our server too.
 *
 * @return array<string, array<string, mixed>>
 */
function closedHolesBrokenUpload(string $path): array
{
    $empty = ['name' => '', 'type' => '', 'tmp_name' => '', 'error' => '', 'size' => ''];

    return ['photos' => [
        'full_path' => $empty,
        'type' => ['name' => 'a.txt', 'type' => 'text/plain', 'tmp_name' => $path, 'error' => '0', 'size' => '1'],
        'tmp_name' => $empty,
        'size' => array_map(intval(...), $empty),
    ]];
}

it('counts the address the proxy wrote, not one the visitor sent on a line of its own before it', function (): void {
    expect(closedHolesIp(['198.51.100.9', '203.0.113.77']))->toBe('203.0.113.77');
});

it('believes no address that stands before a hop without a name', function (): void {
    expect(closedHolesIp(['198.51.100.9, unknown']))->toBe('10.0.0.5');
});

it('never takes a path the sender wrote for an uploaded file', function (): void {
    $request = Request::create('/_closed-holes', 'POST', files: closedHolesBrokenUpload(base_path('composer.json')));

    $found = [];
    $all = $request->allFiles();
    array_walk_recursive($all, function (mixed $one) use (&$found): void {
        if ($one instanceof UploadedFile) {
            $found[] = $one->getPathname();
        }
    });

    expect($found)->toBe([]);
});

it('reads no file of the server for the key of a repeated call', function (): void {
    $hash = fn (string $file): string => Idempotency::requestHash(
        Request::create('/_closed-holes', 'POST', files: closedHolesBrokenUpload(base_path($file))),
    );

    expect($hash('composer.json'))->toBe($hash('artisan'));
});

it('does not tell a sender whether a file stands on our server', function (): void {
    Route::post('/_closed-holes', fn (): string => 'taken');

    $this->call('POST', '/_closed-holes', files: closedHolesBrokenUpload('/no/such/file'))->assertOk()->assertSee('taken');
});

it('refuses a mail address of the contact form that carries a line of its own', function (string $address): void {
    $rules = ['email' => (new ContactRequest)->rules()['email']];

    expect(Validator::make(['email' => $address], $rules)->fails())->toBeTrue()
        ->and(Validator::make(['email' => 'rahima@example.com'], $rules)->fails())->toBeFalse();
})->with([
    'in a quoted name' => ["\"a\r\nRCPT TO:<b@example.com>\"@example.com"],
    'in a comment' => ["a(\r\nRCPT TO:<b@example.com>)@example.com"],
]);
