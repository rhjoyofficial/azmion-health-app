<?php

declare(strict_types=1);

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Core\Audit\AuditContext;
use App\Core\Audit\AuditLogger;
use App\Core\Audit\AuditSealer;
use App\Core\Database\Partitions;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Unit\Core\Audit\Fixtures\PlainSubject;

/*
 * NFR-09: the database itself refuses to change or remove a log row, for every database user, the owner included,
 * through the partitioned parent and through a partition named directly.
 */

beforeEach(function (): void {
    $clock = TestClock::install('2027-01-15 06:00:00');
    $partitions = app(Partitions::class);
    $partitions->ensure('audit_logs', CarbonImmutable::parse('2027-01-01'), CarbonImmutable::parse('2027-01-01'));
    $partitions->ensure('access_logs', CarbonImmutable::parse('2027-01-01'), CarbonImmutable::parse('2027-01-01'));

    $this->actingAs(User::factory()->create());
    app(AuditContext::class)->setActorRole('doc');
    app(AuditLogger::class)->audit('booking.created', PlainSubject::fixture(), [], ['status' => 'held']);
    // access_logs.person_id points at a real person since WP-03.
    Person::factory()->create(['id' => '0194b3a0-0000-7000-8000-0000000000dd']);
    app(AccessLogger::class)->log('0194b3a0-0000-7000-8000-0000000000dd', PlainSubject::fixture(), AccessBasis::Consult);
    $clock->set('2027-01-16 00:00:00');
    app(AuditSealer::class)->sealThrough('2027-01-15');
});

it('refuses to change or remove a row', function (string $sql): void {
    // A savepoint, so the refused statement does not end the test's own transaction.
    expect(fn () => DB::transaction(fn () => DB::statement($sql)))
        ->toThrow(QueryException::class, 'append-only table');
})->with([
    'update audit_logs' => ["UPDATE audit_logs SET action = 'booking.forged'"],
    'delete audit_logs' => ['DELETE FROM audit_logs'],
    'update the audit partition directly' => ["UPDATE audit_logs_2027_01 SET reason = 'edited'"],
    'delete from the audit partition directly' => ['DELETE FROM audit_logs_2027_01'],
    'move a row to another month' => ["UPDATE audit_logs SET occurred_at = '2027-02-01 00:00:00+00'"],
    'truncate audit_logs' => ['TRUNCATE audit_logs'],
    'update audit_seals' => ['UPDATE audit_seals SET row_count = 0'],
    'delete audit_seals' => ['DELETE FROM audit_seals'],
    'truncate audit_seals' => ['TRUNCATE audit_seals'],
    'update access_logs' => ["UPDATE access_logs SET basis = 'own'"],
    'delete from the access partition directly' => ['DELETE FROM access_logs_2027_01'],
    'truncate access_logs' => ['TRUNCATE access_logs'],
    // A statement trigger on the parent is not cloned to partitions: each partition carries its own.
    'truncate the audit partition directly' => ['TRUNCATE audit_logs_2027_01'],
    'truncate the access partition directly' => ['TRUNCATE access_logs_2027_01'],
]);

it('leaves every row as it was after the refusals', function (): void {
    foreach (["UPDATE audit_logs SET action = 'x'", 'DELETE FROM access_logs', 'DELETE FROM audit_seals'] as $sql) {
        try {
            DB::transaction(fn () => DB::statement($sql));
        } catch (QueryException) {
        }
    }

    expect(DB::table('audit_logs')->where('action', 'booking.created')->count())->toBe(1)
        ->and(DB::table('access_logs')->count())->toBe(1)
        ->and(DB::table('audit_seals')->count())->toBe(1);
});
