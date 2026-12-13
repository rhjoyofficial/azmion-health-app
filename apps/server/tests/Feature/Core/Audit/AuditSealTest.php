<?php

declare(strict_types=1);

use App\Core\Audit\AuditException;
use App\Core\Audit\AuditLogger;
use App\Core\Audit\AuditRowHash;
use App\Core\Audit\AuditSealer;
use App\Core\Audit\SealAuditDay;
use App\Core\Database\Partitions;
use App\Core\Time\Clock;
use App\Core\Time\TestClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Unit\Core\Audit\Fixtures\PlainSubject;

/*
 * RT-19: one seal per Dhaka day (spec/01 section 7, AuditSealJob 00:10 Dhaka). A Dhaka day runs from 18:00 UTC
 * the evening before to 18:00 UTC. audit:verify-seals must fail, naming the day, after any tampering.
 */

beforeEach(function (): void {
    TestClock::install('2027-01-14 12:00:00');
    app(Partitions::class)->ensure('audit_logs', CarbonImmutable::parse('2027-01-01'), CarbonImmutable::parse('2027-01-01'));
});

function auditClock(): TestClock
{
    $clock = app(Clock::class);
    assert($clock instanceof TestClock);

    return $clock;
}

function auditAt(string $utc, string $action = 'booking.created'): string
{
    auditClock()->set($utc);
    app(AuditLogger::class)->audit($action, PlainSubject::fixture(), ['status' => 'held'], ['status' => 'confirmed']);

    return (string) DB::table('audit_logs')->orderByDesc('id')->value('id');
}

/** Rows on Dhaka days 14, 15 (two) and 16 January, then the clock moves to Dhaka 17 January 06:00. */
function threeAuditDays(): void
{
    auditAt('2027-01-14 17:59:59.999999'); // Dhaka 14 Jan 23:59:59
    auditAt('2027-01-14 18:00:00');        // Dhaka 15 Jan 00:00:00
    auditAt('2027-01-15 17:59:59');        // Dhaka 15 Jan 23:59:59
    auditAt('2027-01-15 18:00:00');        // Dhaka 16 Jan 00:00:00
    auditClock()->set('2027-01-17 00:00:00');
}

function tamper(string $sql): void
{
    DB::statement('ALTER TABLE audit_logs DISABLE TRIGGER audit_logs_append_only');
    DB::statement($sql);
    DB::statement('ALTER TABLE audit_logs ENABLE TRIGGER audit_logs_append_only');
}

it('seals each Dhaka day from 18:00 UTC to 18:00 UTC, chained to the day before', function (): void {
    threeAuditDays();

    expect(app(AuditSealer::class)->sealThrough('2027-01-16'))->toBe(['2027-01-14', '2027-01-15', '2027-01-16']);

    $seals = DB::select("SELECT day::text AS day, row_count, encode(seal_hash, 'hex') AS hash, encode(previous_seal_hash, 'hex') AS previous FROM audit_seals ORDER BY day");
    expect(array_map(fn ($s) => [$s->day, $s->row_count], $seals))->toBe([['2027-01-14', 1], ['2027-01-15', 2], ['2027-01-16', 1]])
        ->and($seals[0]->previous)->toBeNull()
        ->and($seals[1]->previous)->toBe($seals[0]->hash)
        ->and($seals[2]->previous)->toBe($seals[1]->hash);
});

it('refuses to seal a day that has not ended in Dhaka', function (): void {
    auditAt('2027-01-15 17:00:00'); // Dhaka 15 Jan 23:00, the day still running

    expect(fn () => app(AuditSealer::class)->sealThrough('2027-01-15'))->toThrow(AuditException::class, 'has not ended');
});

it('is safe to run twice and catches up nights it missed', function (): void {
    threeAuditDays();
    $sealer = app(AuditSealer::class);

    expect($sealer->sealThrough('2027-01-14'))->toBe(['2027-01-14'])
        ->and($sealer->sealThrough('2027-01-16'))->toBe(['2027-01-15', '2027-01-16'])
        ->and($sealer->sealThrough('2027-01-16'))->toBe([])
        ->and(DB::table('audit_seals')->count())->toBe(3);
});

it('seals empty days too, so the chain has no hole', function (): void {
    auditAt('2027-01-13 12:00:00');
    auditClock()->set('2027-01-17 00:00:00');

    app(AuditSealer::class)->sealThrough('2027-01-16');

    expect(DB::table('audit_seals')->orderBy('day')->pluck('row_count')->all())->toBe([1, 0, 0, 0]);
});

it('runs nightly as a job that seals yesterday in Dhaka', function (): void {
    auditAt('2027-01-15 10:00:00');
    auditClock()->set('2027-01-15 18:15:00'); // Dhaka 16 Jan 00:15

    SealAuditDay::dispatchSync();

    expect(DB::table('audit_seals')->pluck('day')->map(fn ($d) => (string) $d)->all())->toBe(['2027-01-15']);
});

it('passes on clean data', function (): void {
    threeAuditDays();
    app(AuditSealer::class)->sealThrough('2027-01-16');

    $this->artisan('audit:verify-seals')
        ->expectsOutputToContain('Audit seals verified: 3 days, 4 rows.')
        ->assertSuccessful();
});

it('fails, naming the day, when a row was changed', function (): void {
    threeAuditDays();
    app(AuditSealer::class)->sealThrough('2027-01-16');
    $id = DB::table('audit_logs')->where('occurred_at', '2027-01-15 17:59:59+00')->value('id');

    tamper("UPDATE audit_logs SET after = '{\"status\": \"refunded\"}' WHERE id = '{$id}'");

    $this->artisan('audit:verify-seals')
        ->expectsOutputToContain('day 2027-01-15: 1 audit row(s) changed')
        ->assertFailed();
});

it('fails when a row was changed and its row hash forged to match', function (): void {
    threeAuditDays();
    app(AuditSealer::class)->sealThrough('2027-01-16');
    $row = (array) DB::selectOne("SELECT id, to_char(occurred_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') AS occurred_at, actor_user_id, actor_role, acting_for_person_id, device_session_id, action, subject_type, subject_id, before::text AS before, reason, request_id, host(ip) AS ip FROM audit_logs WHERE occurred_at = '2027-01-14 18:00:00+00'");
    $forged = AuditRowHash::of([...$row, 'after' => ['status' => 'refunded']]);

    tamper("UPDATE audit_logs SET after = '{\"status\": \"refunded\"}', row_hash = decode('{$forged}', 'hex') WHERE id = '{$row['id']}'");

    $this->artisan('audit:verify-seals')
        ->expectsOutputToContain('day 2027-01-15: seal does not match')
        ->doesntExpectOutputToContain('2027-01-16')
        ->assertFailed();
});

it('fails, naming the day, when a row was removed', function (): void {
    threeAuditDays();
    app(AuditSealer::class)->sealThrough('2027-01-16');

    tamper("DELETE FROM audit_logs WHERE occurred_at = '2027-01-15 18:00:00+00'");

    $this->artisan('audit:verify-seals')
        ->expectsOutputToContain('day 2027-01-16: seal does not match (sealed 1 rows, found 0')
        ->assertFailed();
});

it('fails when a row is slipped into a sealed day', function (): void {
    threeAuditDays();
    app(AuditSealer::class)->sealThrough('2027-01-16');

    auditAt('2027-01-14 12:00:00', 'booking.backdated');
    auditClock()->set('2027-01-17 00:00:00');

    $this->artisan('audit:verify-seals')
        ->expectsOutputToContain('day 2027-01-14: seal does not match (sealed 1 rows, found 2')
        ->assertFailed();
});

it('fails when a seal was removed from the chain', function (): void {
    threeAuditDays();
    app(AuditSealer::class)->sealThrough('2027-01-16');

    DB::statement('ALTER TABLE audit_seals DISABLE TRIGGER audit_seals_append_only');
    DB::statement("DELETE FROM audit_seals WHERE day = '2027-01-15'");
    DB::statement('ALTER TABLE audit_seals ENABLE TRIGGER audit_seals_append_only');

    $this->artisan('audit:verify-seals')
        ->expectsOutputToContain('day 2027-01-16: the seal before it is missing')
        ->expectsOutputToContain('day 2027-01-16: chain broken')
        ->assertFailed();
});

it('fails when an ended day was never sealed', function (): void {
    threeAuditDays();

    $this->artisan('audit:verify-seals')
        ->expectsOutputToContain('day 2027-01-14: ended more than a day ago but has no seal')
        ->assertFailed();
});

it('checks only from a given day, still against the seal before it', function (): void {
    threeAuditDays();
    app(AuditSealer::class)->sealThrough('2027-01-16');
    tamper("DELETE FROM audit_logs WHERE occurred_at < '2027-01-14 18:00:00+00'");

    $this->artisan('audit:verify-seals', ['--since' => '2027-01-15'])
        ->expectsOutputToContain('Audit seals verified: 2 days, 3 rows.')
        ->assertSuccessful();
    $this->artisan('audit:verify-seals', ['--since' => 'yesterday'])->assertExitCode(2);
});
