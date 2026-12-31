<?php

declare(strict_types=1);

use App\Core\Audit\AuditContext;
use App\Core\Audit\AuditLogger;
use App\Core\Audit\AuditTrailReader;
use App\Core\Database\Partitions;
use App\Core\Http\InvalidListQuery;
use App\Core\Http\ListQuery;
use App\Core\Ids\SystemActor;
use App\Core\Time\Clock;
use App\Core\Time\TestClock;
use App\Core\Ui\Contracts\AuditActorLabels;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Unit\Core\Audit\Fixtures\PlainSubject;

const AUDIT_TRAIL_SUBJECT = '0194b3a0-0000-7000-8000-0000000000b1';

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    app(Partitions::class)->ensure('audit_logs', CarbonImmutable::parse('2027-01-01'), CarbonImmutable::parse('2027-02-01'));
    config()->set('core.pagination.default_size', 20);
    config()->set('core.pagination.max_size', 100);
});

/** Writes one audit row for $subject through the real logger, then moves the clock (UUIDv7 order, CLAUDE.md). */
function auditTrailWrite(string $action, PlainSubject $subject, array $before = [], array $after = [], ?string $reason = null): void
{
    app(AuditLogger::class)->audit($action, $subject, $before, $after, $reason);
    $clock = app(Clock::class);
    assert($clock instanceof TestClock);
    $clock->advance('1 minute');
}

function auditTrailRead(string $query = '', string $type = 'plain_subjects', string $id = AUDIT_TRAIL_SUBJECT): array
{
    $request = Request::create('/records/history'.($query === '' ? '' : '?'.$query));

    return app(AuditTrailReader::class)->forSubject($type, $id, ListQuery::from($request))->toArray();
}

it('lists only that subject\'s rows, newest first', function (): void {
    $subject = PlainSubject::fixture(AUDIT_TRAIL_SUBJECT);
    auditTrailWrite('record.created', $subject, [], ['status' => 'draft']);
    auditTrailWrite('record.changed', PlainSubject::fixture('0194b3a0-0000-7000-8000-0000000000b2'), ['status' => 'draft'], ['status' => 'final']);
    auditTrailWrite('record.submitted', $subject, ['status' => 'draft'], ['status' => 'submitted']);
    auditTrailWrite('record.closed', $subject, ['status' => 'submitted'], ['status' => 'closed']);

    $page = auditTrailRead();

    expect(array_column($page['data'], 'action'))->toBe(['record.closed', 'record.submitted', 'record.created'])
        ->and($page['meta'])->toBe(['limit' => 20, 'has_more' => false, 'next_cursor' => null])
        ->and($page['data'][0]['occurred_at'])->toBe('2027-01-15T06:03:00.000Z');
});

it('does not mix in a row of another table that has the same id', function (): void {
    auditTrailWrite('record.created', PlainSubject::fixture(AUDIT_TRAIL_SUBJECT), [], ['status' => 'draft']);

    expect(auditTrailRead(type: 'other_subjects')['data'])->toBe([]);
});

it('walks every row once with cursor pages', function (): void {
    $subject = PlainSubject::fixture(AUDIT_TRAIL_SUBJECT);
    foreach (range(1, 5) as $step) {
        auditTrailWrite("record.step_{$step}", $subject, ['version' => $step - 1], ['version' => $step]);
    }

    $seen = [];
    $query = 'limit=2';
    $pages = 0;
    do {
        $page = auditTrailRead($query);
        $seen = [...$seen, ...array_column($page['data'], 'action')];
        $pages++;
        $next = $page['meta']['next_cursor'];
        $query = 'limit=2&cursor='.$next;
    } while ($next !== null && $pages < 10);

    expect($seen)->toBe(['record.step_5', 'record.step_4', 'record.step_3', 'record.step_2', 'record.step_1'])
        ->and($pages)->toBe(3)
        ->and($page['meta']['has_more'])->toBeFalse()
        ->and($page['links']['next'])->toBeNull();
});

it('names the changed fields (sorted), shows clear values and only "changed" for hashed or redacted ones', function (): void {
    auditTrailWrite(
        'person.updated',
        PlainSubject::fixture(AUDIT_TRAIL_SUBJECT),
        ['status' => 'active', 'name' => 'Rahima Begum', 'api_token' => 'old-secret', 'fee_taka' => 500],
        ['status' => 'paused', 'name' => 'Rahima Khatun', 'api_token' => 'new-secret', 'fee_taka' => 300, 'is_verified' => true],
    );

    $page = auditTrailRead();
    $changes = $page['data'][0]['changes'];
    $json = json_encode($page, JSON_THROW_ON_ERROR);

    expect($changes)->toBe([
        ['field' => 'api_token', 'kind' => 'hidden', 'before' => null, 'after' => null],
        ['field' => 'fee_taka', 'kind' => 'clear', 'before' => 500, 'after' => 300],
        ['field' => 'is_verified', 'kind' => 'clear', 'before' => null, 'after' => true],
        ['field' => 'name', 'kind' => 'hidden', 'before' => null, 'after' => null],
        ['field' => 'status', 'kind' => 'clear', 'before' => 'active', 'after' => 'paused'],
    ])
        ->and($json)->not->toContain('hmac-sha256')
        ->and($json)->not->toContain(AuditLogger::CHANGED)
        ->and($json)->not->toContain('Rahima')
        ->and($json)->not->toContain('secret');
});

it('hides a field when only one side is hashed (a personal value set from empty)', function (): void {
    auditTrailWrite('person.updated', PlainSubject::fixture(AUDIT_TRAIL_SUBJECT), ['phone' => null], ['phone' => '01711000001']);

    expect(auditTrailRead()['data'][0]['changes'])->toBe([
        ['field' => 'phone', 'kind' => 'hidden', 'before' => null, 'after' => null],
    ]);
});

it('passes the reason, the role and acting-for through, with a short actor label', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);
    app(AuditContext::class)->setActorRole('caregiver')->setActingForPersonId('0194b3a0-0000-7000-8000-0000000000dd');

    auditTrailWrite('booking.cancelled', PlainSubject::fixture(AUDIT_TRAIL_SUBJECT), ['status' => 'confirmed'], ['status' => 'cancelled'], 'patient asked');

    $row = auditTrailRead()['data'][0];

    expect($row['reason'])->toBe('patient asked')
        ->and($row['acting_for'])->toBe('0194b3a0-0000-7000-8000-0000000000dd')
        ->and($row['actor'])->toBe(['kind' => 'user', 'label' => substr($user->id, -8), 'role' => 'caregiver'])
        ->and($row)->not->toHaveKeys(['ip', 'request_id', 'device_session_id', 'row_hash', 'before', 'after']);
});

it('marks rows written by no signed-in user or by the system user as the system', function (): void {
    $subject = PlainSubject::fixture(AUDIT_TRAIL_SUBJECT);
    auditTrailWrite('record.created', $subject, [], ['status' => 'draft']);
    $this->actingAs(User::query()->findOrFail(SystemActor::ID));
    auditTrailWrite('record.closed', $subject, ['status' => 'draft'], ['status' => 'closed']);

    expect(array_column(auditTrailRead()['data'], 'actor'))->toBe([
        ['kind' => 'system', 'label' => null, 'role' => null],
        ['kind' => 'system', 'label' => null, 'role' => null],
    ]);
});

it('labels actors through the bound AuditActorLabels, once per page (no N+1)', function (): void {
    $calls = 0;
    app()->instance(AuditActorLabels::class, new class($calls) implements AuditActorLabels
    {
        public function __construct(private int &$calls) {}

        public function labels(array $actors): array
        {
            $this->calls++;

            return array_map(fn (array $actor): ?string => $actor['user_id'] === null ? null : 'Named person', $actors);
        }
    });
    $this->actingAs(User::factory()->create());
    $subject = PlainSubject::fixture(AUDIT_TRAIL_SUBJECT);
    foreach (range(1, 6) as $step) {
        auditTrailWrite("record.step_{$step}", $subject, [], ['version' => $step]);
    }

    DB::flushQueryLog();
    DB::enableQueryLog();
    $page = auditTrailRead();
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($calls)->toBe(1)
        ->and(array_unique(array_column(array_column($page['data'], 'actor'), 'label')))->toBe(['Named person'])
        ->and($queries)->toHaveCount(1);
});

it('reads through the subject index', function (): void {
    auditTrailWrite('record.created', PlainSubject::fixture(AUDIT_TRAIL_SUBJECT), [], ['status' => 'draft']);
    // 2,000 rows of other records in the same month: in a table of one row the index of the time costs as much as the index of the subject,
    // and PostgreSQL may take either. With real rows the index of the time would read the whole log for one record.
    DB::statement(<<<'SQL'
        INSERT INTO audit_logs (occurred_at, action, subject_type, subject_id, row_hash)
        SELECT timestamptz '2027-01-01 00:00:00+00' + n * interval '15 minutes', 'record.changed', 'plain_subjects',
            ('01955555-0000-7000-8000-' || lpad(n::text, 12, '0'))::uuid, decode('00', 'hex')
        FROM generate_series(1, 2000) AS n
        SQL);
    DB::statement('ANALYZE audit_logs');

    $plan = collect(DB::select(
        "EXPLAIN SELECT id, occurred_at FROM audit_logs WHERE subject_type = 'plain_subjects' AND subject_id = ?
         ORDER BY occurred_at DESC, id DESC LIMIT 21",
        [AUDIT_TRAIL_SUBJECT],
    ))->pluck('QUERY PLAN')->implode("\n");

    // Partition indexes are named after the parent's columns; accept any index that serves the query (CLAUDE.md), and each way to read it: for one
    // row PostgreSQL may take the bitmap ("Bitmap Index Scan on") as well. The empty months are left out.
    expect($plan)->toMatch('/(Index (Only )?Scan using|Bitmap Index Scan on) audit_logs_2027_01_subject\S*/');
});

it('refuses a filter or a sort the trail does not offer, and a subject id that is not a uuid', function (): void {
    expect(fn () => auditTrailRead('filter[action]=x'))->toThrow(InvalidListQuery::class)
        ->and(fn () => auditTrailRead('sort=action'))->toThrow(InvalidListQuery::class)
        ->and(fn () => auditTrailRead(id: 'not-a-uuid'))->toThrow(InvalidArgumentException::class);
});

it('refuses a trail of several tables when it is given no table at all (forSubjects, plan-WP-09 step 4)', function (): void {
    $list = ListQuery::from(Request::create('/records/history'));

    expect(fn () => app(AuditTrailReader::class)->forSubjects([], AUDIT_TRAIL_SUBJECT, $list))
        ->toThrow(InvalidArgumentException::class, 'An audit trail needs at least one subject type.');
});
