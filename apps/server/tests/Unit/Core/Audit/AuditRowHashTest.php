<?php

declare(strict_types=1);

use App\Core\Audit\AuditRowHash;
use Carbon\CarbonImmutable;

/** @return array<string, mixed> */
function auditRow(array $overrides = []): array
{
    return array_merge([
        'id' => '0194b3a0-0000-7000-8000-000000000001',
        'occurred_at' => '2027-01-15T06:00:00.123456Z',
        'actor_user_id' => '0194b3a0-0000-7000-8000-0000000000aa',
        'actor_role' => 'ops',
        'acting_for_person_id' => null,
        'device_session_id' => null,
        'action' => 'booking.cancelled',
        'subject_type' => 'bookings',
        'subject_id' => '0194b3a0-0000-7000-8000-0000000000bb',
        'before' => ['status' => 'confirmed', 'fee_taka' => 500],
        'after' => ['status' => 'cancelled', 'fee_taka' => 0],
        'reason' => 'patient asked',
        'request_id' => '0194b3a0-0000-7000-8000-0000000000cc',
        'ip' => '203.0.113.9',
    ], $overrides);
}

it('gives the same hash for the same content in any of its written-back forms', function (): void {
    $hash = AuditRowHash::of(auditRow());

    expect(AuditRowHash::of(auditRow([
        // what PostgreSQL hands back: JSON text with its own key order, another time notation, upper-case uuid
        'before' => '{"fee_taka": 500, "status": "confirmed"}',
        'after' => '{"status": "cancelled", "fee_taka": 0}',
        'occurred_at' => '2027-01-15 12:00:00.123456+06',
        'id' => '0194B3A0-0000-7000-8000-000000000001',
    ])))->toBe($hash)
        ->and(AuditRowHash::of(auditRow(['occurred_at' => CarbonImmutable::parse('2027-01-15 06:00:00.123456', 'UTC')])))->toBe($hash)
        ->and($hash)->toMatch('/^[0-9a-f]{64}$/');
});

it('changes the hash when any one column changes', function (string $column, mixed $value): void {
    expect(AuditRowHash::of(auditRow([$column => $value])))->not->toBe(AuditRowHash::of(auditRow()));
})->with([
    'id' => ['id', '0194b3a0-0000-7000-8000-000000000002'],
    'time by one microsecond' => ['occurred_at', '2027-01-15T06:00:00.123457Z'],
    'actor' => ['actor_user_id', null],
    'role' => ['actor_role', 'adm'],
    'acting for' => ['acting_for_person_id', '0194b3a0-0000-7000-8000-0000000000dd'],
    'action' => ['action', 'booking.created'],
    'subject' => ['subject_id', '0194b3a0-0000-7000-8000-0000000000ee'],
    'a before value' => ['before', ['status' => 'confirmed', 'fee_taka' => 501]],
    'an after value' => ['after', ['status' => 'cancelled', 'fee_taka' => '0']],
    'reason' => ['reason', null],
    'ip' => ['ip', '203.0.113.10'],
]);

it('reads the same address in its short and long IPv6 forms', function (): void {
    expect(AuditRowHash::of(auditRow(['ip' => '2001:db8::1'])))
        ->toBe(AuditRowHash::of(auditRow(['ip' => '2001:0db8:0000:0000:0000:0000:0000:0001'])));
});

it('turns enums, times and nested arrays into plain sorted JSON data', function (): void {
    expect(AuditRowHash::plain(['b' => CarbonImmutable::parse('2027-01-15 12:00:00', 'Asia/Dhaka'), 'a' => [3, 1]]))
        ->toBe(['a' => [3, 1], 'b' => '2027-01-15T06:00:00.000000Z'])
        ->and(AuditRowHash::json(['x' => 1.0, 'y' => 'ঢাকা/1']))->toBe('{"x":1.0,"y":"ঢাকা/1"}');
});
