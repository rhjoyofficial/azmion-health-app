<?php

declare(strict_types=1);

use Tests\Architecture\Support\SourceScan;

/*
 * Verifier round 2, N2 (plan-WP-07 decision 38, B-N2). A link that LEAVES the server in a message (SMS, push, mail,
 * a stored notice) is built by App\Core\Http\PublicUrl from the configured public address (APP_URL), never from the
 * request: the Host header is chosen by whoever sends the request, so `url('/freeze/...')` let a caller put any
 * domain into the freeze SMS.
 *
 * The rule is wider than "message code", on purpose (a scan cannot know where a string ends up): NO file under app/
 * builds an absolute address from the request or the URL generator, except the files listed below, each with its
 * reason, and those files never touch a message sender.
 */

/** apps/server, found from this file: an architecture test may run before any Laravel app exists (no base_path()). */
define('OUTBOUND_LINK_ROOT', str_replace('\\', '/', dirname(__DIR__, 2)));

/** Ways to build an address from the request or the URL generator (all lower case). */
const OUTBOUND_LINK_FUNCTIONS = ['url', 'route', 'asset', 'secure_url', 'secure_asset', 'action'];
const OUTBOUND_LINK_URL_FACADE = ['to', 'secure', 'route', 'signedroute', 'temporarysignedroute', 'asset', 'secureasset', 'action', 'current', 'full', 'previous', 'query'];
const OUTBOUND_LINK_METHODS = ['getschemeandhttphost', 'gethttphost', 'gethost', 'root', 'fullurl', 'fullurlwithquery', 'fullurlwithoutquery', 'url', 'signedroute', 'temporarysignedroute'];
const OUTBOUND_LINK_HOST_NAMES = ['Host', 'host', 'HTTP_HOST', 'X-Forwarded-Host', 'x-forwarded-host', 'HTTP_X_FORWARDED_HOST', 'SERVER_NAME'];

/**
 * The only files that may use those calls, with the reason. None of them sends or stores a message; each builds an
 * address for the answer to the SAME request (the caller only reads back the host it sent, and TrustHosts refuses
 * an unknown host in production).
 */
const OUTBOUND_LINK_ALLOWED = [
    'Core/Http/PublicUrl.php' => 'the one helper: reads config(app.url), never the request',
    'Core/Http/ListQuery.php' => 'next/previous page links of a list answer, read back by the caller of that request',
    'Core/Http/InvalidListQuery.php' => 'the `instance` member of a problem answer to that request',
    'Core/Http/StaleWrite.php' => 'the X-Inertia-Redirect of a 409 answer to that request: the page the form is on, same origin only',
    'Core/Files/FileStore.php' => 'Storage disk url()/temporaryUrl(): the disk builds it from its own config (ASSET/S3 address)',
    'Modules/Payments/Http/Support/StatementFile.php' => 'the signed address of a statement, in the answer to the doctor who asks for it; the door behind it asks again whose it is',
    'Modules/Prescriptions/Http/Site/CheckPrescriptionController.php' => 'the name asked for is only compared with the addresses ever printed on a paper; the page shows the printed one, any other name is a 404 (QrPageTest)',
    'Modules/Web/Support/SiteUrl.php' => 'relative paths of named website routes, joined to PublicUrl; never the request host',
];

/** Classes an allow-listed file may not mention: with them a request-built address could leave in a message. */
const OUTBOUND_LINK_SENDERS = ['SmsSender', 'Outbox', 'OutgoingSms', 'SmsTexts', 'Notifier', 'TemplateRenderer', 'Mail', 'Mailable', 'Notification', 'NotificationTemplate', 'MessageLog'];

/**
 * @param  list<string>  $files
 * @return list<string>
 */
function outboundLinkViolations(array $files): array
{
    return [
        ...SourceScan::globalCalls($files, OUTBOUND_LINK_FUNCTIONS),
        ...SourceScan::staticCalls($files, ['URL', 'Url'], OUTBOUND_LINK_URL_FACADE),
        ...SourceScan::methodCalls($files, OUTBOUND_LINK_METHODS),
        ...SourceScan::literals($files, OUTBOUND_LINK_HOST_NAMES),
    ];
}

test('no code under app/ builds an address from the request or the URL generator, except the listed files (N2)', function (): void {
    $files = array_values(array_filter(SourceScan::appFiles(), function (string $path): bool {
        $path = str_replace('\\', '/', $path);
        expect($path)->toStartWith(OUTBOUND_LINK_ROOT.'/app/');

        return ! array_key_exists(substr($path, strlen(OUTBOUND_LINK_ROOT.'/app/')), OUTBOUND_LINK_ALLOWED);
    }));
    expect(count($files))->toBeGreaterThan(100);

    expect(outboundLinkViolations($files))->toBe([]);
});

test('every allow-listed file exists, still needs its place on the list, and never touches a message sender', function (): void {
    foreach (OUTBOUND_LINK_ALLOWED as $relative => $reason) {
        $path = OUTBOUND_LINK_ROOT.'/app/'.$relative;
        expect(is_file($path))->toBeTrue("{$relative} is on the list but does not exist")
            ->and($reason)->not->toBe('');
        if ($relative !== 'Core/Http/PublicUrl.php') {
            expect(outboundLinkViolations([$path]))->not->toBe([], "{$relative} no longer builds an address: take it off the list");
        }
        $source = (string) file_get_contents($path);
        foreach (OUTBOUND_LINK_SENDERS as $sender) {
            expect(preg_match('/\b'.preg_quote($sender, '/').'\b/', $source))->toBe(0, "{$relative} mentions {$sender}");
        }
    }
});

test('the helper itself reads only the configured address: no request, no URL generator', function (): void {
    $path = OUTBOUND_LINK_ROOT.'/app/Core/Http/PublicUrl.php';

    expect(outboundLinkViolations([$path]))->toBe([])
        ->and((string) file_get_contents($path))->toContain("config('app.url')")
        ->not->toContain('Request')
        ->not->toContain('request(');
});

test('the rule catches a planted violation: every way of building an address from the request is found', function (): void {
    $found = outboundLinkViolations([OUTBOUND_LINK_ROOT.'/tests/Architecture/Support/Planted/OutboundLinkFromRequest.php']);
    $names = array_map(fn (string $hit): string => (string) preg_replace('/^.*:\d+ /', '', $hit), $found);

    expect($names)->toEqualCanonicalizing([
        'url()', 'route()', 'asset()', 'secure_url()', 'action()',
        'URL::to()', 'URL::signedRoute()',
        '->getSchemeAndHttpHost()', '->getHttpHost()', '->getHost()', '->root()', '->fullUrl()', '->url()',
        "'Host'", "'HTTP_HOST'",
    ]);
});
