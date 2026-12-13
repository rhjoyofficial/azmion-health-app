<?php

declare(strict_types=1);

use App\Core\Audit\AuditContext;
use App\Core\Audit\AuditException;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

function auditContextFor(array $headers = [], string $ip = '203.0.113.9'): AuditContext
{
    $request = Request::create('/', 'GET', server: ['REMOTE_ADDR' => $ip]);
    foreach ($headers as $name => $value) {
        $request->headers->set($name, $value);
    }

    return new AuditContext($request, app(AuthFactory::class));
}

it('takes the request id from X-Request-Id when it is a uuid', function (): void {
    expect(auditContextFor(['X-Request-Id' => '0194B3A0-0000-7000-8000-0000000000CC'])->requestId())
        ->toBe('0194b3a0-0000-7000-8000-0000000000cc');
});

it('makes one request id per context when the header is missing or not a uuid', function (): void {
    $context = auditContextFor(['X-Request-Id' => "'; drop table audit_logs; --"]);

    expect(Str::isUuid($context->requestId()))->toBeTrue()
        ->and($context->requestId())->toBe($context->requestId())
        ->and(auditContextFor()->requestId())->not->toBe($context->requestId());
});

it('reads the ip from the request and has no actor without a signed-in user', function (): void {
    $context = auditContextFor(ip: '2001:db8::7');

    expect($context->ip())->toBe('2001:db8::7')
        ->and($context->actorUserId())->toBeNull()
        ->and($context->actorRole())->toBeNull();
});

it('keeps what the modules set, and refuses an id that is not a uuid', function (): void {
    $context = auditContextFor()
        ->setActorRole('doc')
        ->setActingForPersonId('0194B3A0-0000-7000-8000-0000000000DD')
        ->setDeviceSessionId('0194b3a0-0000-7000-8000-0000000000ee');

    expect($context->actorRole())->toBe('doc')
        ->and($context->actingForPersonId())->toBe('0194b3a0-0000-7000-8000-0000000000dd')
        ->and($context->deviceSessionId())->toBe('0194b3a0-0000-7000-8000-0000000000ee')
        ->and(fn () => $context->setActingForPersonId('42'))->toThrow(AuditException::class, 'must be a uuid');
});

it('starts fresh for the next request or job', function (): void {
    app(AuditContext::class)->setActorRole('adm');

    app()->forgetScopedInstances();

    expect(app(AuditContext::class)->actorRole())->toBeNull();
});
