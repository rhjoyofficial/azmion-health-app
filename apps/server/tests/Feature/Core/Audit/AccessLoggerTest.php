<?php

declare(strict_types=1);

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Core\Audit\AuditContext;
use App\Core\Audit\AuditException;
use App\Core\Database\Partitions;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Models\EmergencyAccess;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Unit\Core\Audit\Fixtures\PlainSubject;

const ACCESS_PERSON = '0194b3a0-0000-7000-8000-0000000000dd';
const ACCESS_EMERGENCY = '0194b3a0-0000-7000-8000-0000000000ee';

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    app(Partitions::class)->ensure('access_logs', CarbonImmutable::parse('2027-01-01'), CarbonImmutable::parse('2027-01-01'));
    // access_logs.person_id and emergency_access_id point at real rows since WP-03.
    Person::factory()->create(['id' => ACCESS_PERSON]);
    EmergencyAccess::factory()->create(['id' => ACCESS_EMERGENCY, 'person_id' => ACCESS_PERSON]);
});

function signedInAs(string $role): User
{
    $user = User::factory()->create();
    test()->actingAs($user);
    app(AuditContext::class)->setActorRole($role);

    return $user;
}

it('records who read whose record, as what, on which basis, when and from where', function (): void {
    $user = signedInAs('doc');
    $subject = PlainSubject::fixture('0194b3a0-0000-7000-8000-0000000000bb');

    app(AccessLogger::class)->log(ACCESS_PERSON, $subject, AccessBasis::Consult);

    $row = DB::selectOne("SELECT a.*, to_char(occurred_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') AS at_utc, host(ip) AS ip_text, tableoid::regclass::text AS part FROM access_logs a");
    expect($row->user_id)->toBe($user->id)
        ->and($row->role)->toBe('doc')
        ->and($row->person_id)->toBe(ACCESS_PERSON)
        ->and($row->subject_type)->toBe('plain_subjects')
        ->and($row->subject_id)->toBe('0194b3a0-0000-7000-8000-0000000000bb')
        ->and($row->basis)->toBe('consult')
        ->and($row->emergency_access_id)->toBeNull()
        ->and($row->at_utc)->toBe('2027-01-15 06:00:00')
        ->and($row->ip_text)->toBe('127.0.0.1')
        ->and($row->part)->toBe('access_logs_2027_01');
});

it('writes the reads of one page in one insert, each with its own person and record', function (): void {
    $user = signedInAs('ops');
    $other = Person::factory()->create();
    $reads = [
        ['person' => ACCESS_PERSON, 'subject' => PlainSubject::fixture('0194b3a0-0000-7000-8000-0000000000bb')],
        ['person' => $other->id, 'subject' => PlainSubject::fixture('0194b3a0-0000-7000-8000-0000000000cc')],
    ];
    DB::enableQueryLog();
    DB::flushQueryLog();
    app(AccessLogger::class)->logMany($reads, AccessBasis::StaffPermission);
    app(AccessLogger::class)->logMany([], AccessBasis::StaffPermission);

    expect(DB::getQueryLog())->toHaveCount(1);
    $rows = DB::table('access_logs')->orderBy('subject_id')->get();
    expect($rows->pluck('person_id')->all())->toBe([ACCESS_PERSON, $other->id])
        ->and($rows->pluck('subject_id')->all())->toBe(['0194b3a0-0000-7000-8000-0000000000bb', '0194b3a0-0000-7000-8000-0000000000cc'])
        ->and($rows->pluck('user_id')->unique()->all())->toBe([$user->id])
        ->and($rows->pluck('basis')->unique()->all())->toBe(['staff_permission'])
        ->and($rows->pluck('id')->unique())->toHaveCount(2);
});

it('writes nothing of a page when one of its reads is refused', function (): void {
    signedInAs('ops');
    $good = ['person' => ACCESS_PERSON, 'subject' => PlainSubject::fixture()];

    expect(fn () => app(AccessLogger::class)->logMany([$good, ['person' => '42', 'subject' => PlainSubject::fixture()]], AccessBasis::StaffPermission))
        ->toThrow(AuditException::class, 'person id must be a uuid')
        ->and(fn () => app(AccessLogger::class)->logMany([$good], AccessBasis::Emergency))->toThrow(AuditException::class, 'emergency access id')
        ->and(DB::table('access_logs')->count())->toBe(0);
});

it('records an emergency read with its emergency access', function (): void {
    signedInAs('doc');

    app(AccessLogger::class)->log(ACCESS_PERSON, PlainSubject::fixture(), AccessBasis::Emergency, ACCESS_EMERGENCY);

    expect(DB::table('access_logs')->value('emergency_access_id'))->toBe(ACCESS_EMERGENCY);
});

it('refuses an emergency read without its emergency access, and an emergency id on any other basis', function (AccessBasis $basis, ?string $emergencyId): void {
    signedInAs('doc');

    expect(fn () => app(AccessLogger::class)->log(ACCESS_PERSON, PlainSubject::fixture(), $basis, $emergencyId))
        ->toThrow(AuditException::class, 'emergency access id');
})->with([
    'emergency without id' => [AccessBasis::Emergency, null],
    'consult with an emergency id' => [AccessBasis::Consult, ACCESS_EMERGENCY],
]);

it('refuses a read with no signed-in user or no role', function (): void {
    expect(fn () => app(AccessLogger::class)->log(ACCESS_PERSON, PlainSubject::fixture(), AccessBasis::Own))
        ->toThrow(AuditException::class, 'signed-in user');

    $this->actingAs(User::factory()->create());

    expect(fn () => app(AccessLogger::class)->log(ACCESS_PERSON, PlainSubject::fixture(), AccessBasis::Own))
        ->toThrow(AuditException::class, 'role');
});

it('refuses ids that are not uuids', function (): void {
    signedInAs('ops');

    expect(fn () => app(AccessLogger::class)->log('42', PlainSubject::fixture(), AccessBasis::StaffPermission))
        ->toThrow(AuditException::class, 'person id must be a uuid')
        ->and(fn () => app(AccessLogger::class)->log(ACCESS_PERSON, new PlainSubject, AccessBasis::StaffPermission))
        ->toThrow(AuditException::class, 'subject id must be a uuid');
});

it('has a database check that refuses a basis outside the spec list', function (): void {
    expect(fn () => DB::transaction(fn () => DB::table('access_logs')->insert([
        'occurred_at' => '2027-01-15 06:00:00+00', 'user_id' => ACCESS_PERSON, 'role' => 'doc', 'person_id' => ACCESS_PERSON,
        'subject_type' => 'x', 'subject_id' => ACCESS_PERSON, 'basis' => 'curiosity',
    ])))->toThrow(QueryException::class, 'access_logs_basis_check');

    expect(array_map(fn (AccessBasis $b) => $b->value, AccessBasis::cases()))
        ->toBe(['own', 'acting_for', 'consult', 'share', 'emergency', 'partner_order', 'staff_permission']);
});
