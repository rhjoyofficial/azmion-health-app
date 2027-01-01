<?php

declare(strict_types=1);

use App\Core\DataRights\ErasureRun;
use App\Core\DataRights\Retention\Models\RetentionRun;
use App\Core\DataRights\Retention\RetentionNight;
use App\Core\DataRights\Retention\RetentionRules;
use App\Core\DataRights\Retention\RetentionTerm;
use App\Core\Ids\SystemActor;
use App\Core\Settings\Checks\AlarmPhones;
use App\Models\User;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\Person;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Services\Models\Partner;
use App\Modules\Services\Models\PartnerUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplicationErasureFixtures;
use Tests\Support\IndexPlan;
use Tests\Support\ServiceFixtures;

/*
 * Logins without a person (plan-WP-25 decision 12, FR-ACC-11): a login of staff or of a partner goes after the years of operations, counted
 * from the day its last role or its last place at a partner ended. The row stays, because records point at it; the name, the number,
 * the mail and the PIN go. Doctors have a rule of their own.
 */

const W25L_LOGINS = 'foundation.former_logins';
const W25L_PLACES = 'services.partner_places';

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot('2027-06-01 20:00:00');
});

/** Two nights: the second one is 2 June 2027, 20:00, so what ended before 2 June 2022, 20:00 is over. */
function w25l_nights(string $rule = W25L_LOGINS): RetentionRun
{
    foreach ([0, 24] as $hours) {
        test()->clock->advance("{$hours} hours");
        app()->forgetScopedInstances();
        $run = app(RetentionNight::class)->run($rule)[0]->refresh();
    }

    return $run;
}

/** Somebody who came long ago and whose roles ended on this day. */
function w25l_left(string $day, string $name = 'Rahima Khatun', array $roles = ['OPS']): User
{
    $user = AccessFixtures::staff($roles, $name);
    DB::table('users')->where('id', $user->id)->update(['created_at' => '2015-01-01 00:00:00+00', 'email' => Str::random(8).'@example.test']);
    DB::table('user_roles')->where('user_id', $user->id)->update(['revoked_at' => "{$day} 21:00:00+00"]);

    return $user->refresh();
}

/** @return array{string, string|null, bool, bool} */
function w25l_state(User $user): array
{
    $row = DB::table('users')->where('id', $user->id)->sole();

    return [(string) $row->status, DB::table('staff_profiles')->where('user_id', $user->id)->value('display_name'), $row->phone_enc !== null, $row->pin_hash !== null];
}

function w25l_isGone(User $user): bool
{
    return w25l_state($user) === ['erased', 'Former member of staff', false, false] && $user->refresh()->email === null;
}

function w25l_sweep(): int
{
    return app(RetentionRules::class)->all()[W25L_LOGINS]->sweep(new RetentionTerm('retention.operations.years', 5, CarbonImmutable::parse('2027-06-02 20:00:00', 'UTC')),
        new ErasureRun('retention', 'retention.operations.years', '5', (string) Str::uuid7()), null, 10)->rows;
}

it('takes the name, the number and the PIN of somebody who left, a day after the years and not a day before', function (): void {
    [$goes, $stays] = [w25l_left('2022-06-01'), w25l_left('2022-06-03', 'Karim Ali')];
    $works = AccessFixtures::staff(['ADM'], 'Admin One');
    DB::table('users')->where('id', $works->id)->update(['created_at' => '2015-01-01 00:00:00+00']);
    DB::table('staff_approvals')->insert(['id' => $approval = (string) Str::uuid7(), 'action' => 'staff_phone_change', 'target_user_id' => $goes->id, 'requested_by' => $works->id,
        'payload_hash' => DB::raw("decode(repeat('ab', 32), 'hex')"), 'new_phone_enc' => Crypt::encryptString('+8801711000999'), 'reason' => 'A new phone',
        'status' => 'cancelled', 'expires_at' => now(), 'decided_by' => $works->id, 'decided_at' => now()]);
    $before = [w25l_state($stays), w25l_state($works)];

    $run = w25l_nights();
    expect($run->only(['status', 'due', 'held', 'deleted']))->toBe(['status' => 'done', 'due' => 1, 'held' => 0, 'deleted' => 1])
        ->and(w25l_isGone($goes))->toBeTrue()->and([w25l_state($stays), w25l_state($works)])->toBe($before)
        ->and(DB::table('staff_approvals')->where('id', $approval)->value('new_phone_enc'))->toBeNull();

    $lines = DB::table('deletion_logs')->where('job_run_id', $run->id)->get();
    expect($lines->whereIn('data_type', ['users', 'staff_profiles', 'staff_approvals'])->map(fn (object $line): array => [$line->data_type, $line->record_id, $line->method])->values()->all())
        ->toEqualCanonicalizing([['users', $goes->id, 'tombstoned'], ['staff_profiles', $goes->id, 'anonymised'], ['staff_approvals', $approval, 'anonymised']])
        ->and($lines->pluck('rule_key')->unique()->all())->toBe(['retention.operations.years']);

    // Once more in the same night, and in the next: nothing left to do.
    $many = DB::table('deletion_logs')->count();
    expect(w25l_nights()->only(['status', 'due', 'deleted']))->toBe(['status' => 'done', 'due' => 0, 'deleted' => 0])->and(DB::table('deletion_logs')->count())->toBe($many);
});

it('never takes the login the system itself writes with, nor one that was made lately and has no role yet', function (): void {
    DB::table('users')->where('id', SystemActor::ID)->update(['created_at' => '2015-01-01 00:00:00+00']);
    $new = AccessFixtures::staff([], 'New Here');
    DB::table('users')->where('id', $new->id)->update(['created_at' => '2022-06-03 00:00:00+00']);

    expect(w25l_nights()->only(['status', 'due']))->toBe(['status' => 'done', 'due' => 0])
        ->and(DB::table('users')->where('id', SystemActor::ID)->value('status'))->toBe('locked')->and(w25l_state($new)[0])->toBe('active');
});

it('counts from the last role and the last place that ended, and never while there is one', function (): void {
    $twice = w25l_left('2020-01-01', 'Two Roles', ['OPS', 'FIN']);
    DB::table('user_roles')->where('id', DB::table('user_roles')->where('user_id', $twice->id)->value('id'))->update(['revoked_at' => '2024-01-01 00:00:00+00']);
    $partner = Partner::factory()->create();
    [$desk, $gone] = [ServiceFixtures::partnerLogin($partner), ServiceFixtures::partnerLogin($partner)];
    DB::table('users')->whereIn('id', [$desk->id, $gone->id])->update(['created_at' => '2015-01-01 00:00:00+00']);
    // A role that ended, but a place at the partner that did not.
    DB::table('user_roles')->whereIn('user_id', [$desk->id, $gone->id])->update(['revoked_at' => '2020-01-01 00:00:00+00']);
    PartnerUser::query()->where('user_id', $gone->id)->update(['created_at' => '2015-01-01 00:00:00+00', 'revoked_at' => '2020-01-01 00:00:00+00']);

    expect(w25l_nights()->only(['status', 'due', 'deleted']))->toBe(['status' => 'done', 'due' => 1, 'deleted' => 1])
        ->and(w25l_state($twice)[0])->toBe('active')->and(w25l_state($desk)[0])->toBe('active')->and(w25l_isGone($gone))->toBeTrue();
});

it('keeps a login whose number belongs to a patient under a legal hold, and counts it apart', function (): void {
    [$held, $other] = [w25l_left('2020-01-01'), w25l_left('2020-01-01', 'Karim Ali')];
    $patient = Person::query()->where('user_id', ApplicationErasureFixtures::patientWithTheNumberOf($held)->id)->sole();
    $hold = LegalHold::factory()->create(['person_id' => $patient->id]);

    expect(w25l_nights()->only(['status', 'due', 'held', 'deleted']))->toBe(['status' => 'done', 'due' => 1, 'held' => 1, 'deleted' => 1])
        ->and(w25l_state($held)[1])->toBe('Rahima Khatun')->and(w25l_isGone($other))->toBeTrue();

    $hold->forceFill(['released_at' => $this->clock->now(), 'released_by' => $hold->getAttribute('placed_by'), 'release_reason' => 'The case is closed'])->save();
    w25l_nights();
    expect(w25l_isGone($held))->toBeTrue();
});

it('asks again behind the locks: a hold or a new role of the last second stops it', function (string $words, Closure $meanwhile): void {
    $user = w25l_left('2020-01-01');
    $patient = Person::query()->where('user_id', ApplicationErasureFixtures::patientWithTheNumberOf($user)->id)->sole();
    $isDone = false;
    DB::listen(function (QueryExecuted $query) use ($words, $meanwhile, $user, $patient, &$isDone): void {
        if (! $isDone && str_contains($query->sql, $words)) {
            $isDone = true;
            $meanwhile($user, $patient);
        }
    });
    Exceptions::fake();

    expect(w25l_sweep())->toBe(0)->and($isDone)->toBeTrue()->and(w25l_state($user)[1])->toBe('Rahima Khatun')->and(DB::table('deletion_logs')->count())->toBe(0);
    Exceptions::assertNothingReported();
})->with([
    'a hold' => ['UPDATE persons SET updated_at = updated_at', fn (User $user, Person $patient) => LegalHold::factory()->create(['person_id' => $patient->id])],
    'a role' => ['UPDATE users SET updated_at = updated_at', fn (User $user) => DB::table('user_roles')->where('user_id', $user->id)->update(['revoked_at' => null])],
]);

it('goes on with the next one when the alarm at night still rings the phone of somebody who left, and says so', function (): void {
    [$rings, $other] = [w25l_left('2020-01-01'), w25l_left('2020-01-01', 'Karim Ali')];
    $phone = (string) $rings->phone_enc;
    DB::insert("INSERT INTO alarm_phones (phone_hash, phone_enc) VALUES (decode(?, 'hex'), ?)", [AlarmPhones::proofOf($phone), Crypt::encryptString($phone)]);
    Exceptions::fake();

    expect(w25l_nights()->only(['status', 'due', 'deleted']))->toBe(['status' => 'done', 'due' => 2, 'deleted' => 1])
        ->and(w25l_state($rings)[1])->toBe('Rahima Khatun')->and(w25l_isGone($other))->toBeTrue();
    Exceptions::assertReported(fn (RuntimeException $why): bool => str_contains($why->getMessage(), 'alarm'));
});

it('leaves the login and the name of a doctor who left to the rule of the doctors: signed papers keep their name', function (): void {
    $doctor = Doctor::factory()->create(['status' => 'left', 'full_name' => 'Farhana Haque']);
    DB::table('users')->where('id', $doctor->user_id)->update(['created_at' => '2010-01-01 00:00:00+00']);
    DB::table('user_roles')->where('user_id', $doctor->user_id)->update(['revoked_at' => '2015-01-01 00:00:00+00']);

    expect(w25l_nights()->due)->toBe(0)->and($doctor->refresh()->full_name)->toBe('Farhana Haque')
        ->and(DB::table('users')->where('id', $doctor->user_id)->value('status'))->not->toBe('erased');
});

it('takes the line of who worked for which partner after the same years, and never one that is open', function (): void {
    $partner = Partner::factory()->create();
    [$goes, $stays, $open] = array_map(fn (): string => (string) PartnerUser::query()->where('user_id', ServiceFixtures::partnerLogin($partner)->id)->value('id'), [1, 2, 3]);
    PartnerUser::query()->update(['created_at' => '2015-01-01 00:00:00+00']);
    PartnerUser::query()->whereKey($goes)->update(['revoked_at' => '2022-06-01 21:00:00+00']);
    PartnerUser::query()->whereKey($stays)->update(['revoked_at' => '2022-06-03 21:00:00+00']);

    expect(w25l_nights(W25L_PLACES)->only(['status', 'due', 'deleted']))->toBe(['status' => 'done', 'due' => 1, 'deleted' => 1])
        ->and(PartnerUser::query()->pluck('id')->all())->toEqualCanonicalizing([$stays, $open])
        ->and(DB::table('deletion_logs')->where('data_type', 'partner_users')->pluck('record_id')->all())->toBe([$goes]);
});

/** A login that works for another partner now, with the line of its old place, and a patient account with the same number. @return array{string, Person} */
function w25l_heldPlace(): array
{
    $desk = ServiceFixtures::partnerLogin(Partner::factory()->create());
    PartnerUser::query()->where('user_id', $desk->id)->update(['created_at' => '2015-01-01 00:00:00+00', 'revoked_at' => '2020-01-01 00:00:00+00']);
    $place = (string) PartnerUser::query()->where('user_id', $desk->id)->value('id');
    PartnerUser::factory()->create(['partner_id' => Partner::factory()->create()->id, 'user_id' => $desk->id]);

    return [$place, Person::query()->where('user_id', ApplicationErasureFixtures::patientWithTheNumberOf($desk)->id)->sole()];
}

it('keeps the line of a partner too while a patient with the same number is under a legal hold, and counts it as held', function (): void {
    [$place, $patient] = w25l_heldPlace();
    $hold = LegalHold::factory()->create(['person_id' => $patient->id]);

    expect(w25l_nights(W25L_PLACES)->only(['status', 'due', 'held', 'deleted']))->toBe(['status' => 'done', 'due' => 0, 'held' => 1, 'deleted' => 0])
        ->and(PartnerUser::query()->whereKey($place)->exists())->toBeTrue();

    $hold->forceFill(['released_at' => $this->clock->now(), 'released_by' => $hold->getAttribute('placed_by'), 'release_reason' => 'The case is closed'])->save();
    w25l_nights(W25L_PLACES);
    expect(PartnerUser::query()->whereKey($place)->exists())->toBeFalse();
});

it('locks the patient with the same number before it looks at the line of a partner again', function (): void {
    [$place, $patient] = w25l_heldPlace();
    $isDone = false;
    DB::listen(function (QueryExecuted $query) use ($patient, &$isDone): void {
        if (! $isDone && str_contains($query->sql, 'UPDATE persons SET updated_at = updated_at') && str_contains((string) json_encode($query->bindings), $patient->id)) {
            $isDone = true;
            LegalHold::factory()->create(['person_id' => $patient->id]);
        }
    });
    $swept = app(RetentionRules::class)->all()[W25L_PLACES]->sweep(new RetentionTerm('retention.operations.years', 5, CarbonImmutable::parse('2027-06-02 20:00:00', 'UTC')),
        new ErasureRun('retention', 'retention.operations.years', '5', (string) Str::uuid7()), null, 10);

    expect($isDone)->toBeTrue()->and($swept->rows)->toBe(0)->and(PartnerUser::query()->whereKey($place)->exists())->toBeTrue();
});

it('takes the lines of the partners together with the login: without its number nobody could find the hold any more', function (): void {
    $desk = ServiceFixtures::partnerLogin(Partner::factory()->create());
    DB::table('users')->where('id', $desk->id)->update(['created_at' => '2015-01-01 00:00:00+00']);
    DB::table('user_roles')->where('user_id', $desk->id)->update(['revoked_at' => '2020-01-01 00:00:00+00']);
    PartnerUser::query()->where('user_id', $desk->id)->update(['created_at' => '2015-01-01 00:00:00+00', 'revoked_at' => '2020-01-01 00:00:00+00']);
    $place = (string) PartnerUser::query()->where('user_id', $desk->id)->value('id');

    expect(w25l_nights()->deleted)->toBe(1)->and(w25l_isGone($desk))->toBeTrue()->and(PartnerUser::query()->count())->toBe(0)
        ->and(DB::table('deletion_logs')->where('data_type', 'partner_users')->pluck('record_id')->all())->toBe([$place]);
});

it('finds the logins by indexes among 200,000 accounts', function (): void {
    DB::statement("INSERT INTO users (id, account_kind, phone_enc, phone_hash, status, created_at, updated_at)
        SELECT uuidv7(), CASE WHEN n % 400 = 0 THEN 'staff' ELSE 'patient' END, 'x', sha256(n::text::bytea), 'active', now() - interval '9 years', now() FROM generate_series(1, 200000) n");
    DB::statement('INSERT INTO user_roles (id, user_id, role_id, granted_by, revoked_at)
        SELECT uuidv7(), u.id, r.id, u.id, now() - (row_number() OVER () % 3000) * interval \'1 day\' FROM users u JOIN roles r ON r.account_kind = u.account_kind WHERE r.code IN (\'PAT\', \'OPS\')');
    // As the database does by itself after so many new rows. Without it, it takes the table for a small one, and the question ran for 15 minutes.
    DB::statement('ANALYZE users, user_roles');
    $asked = [];
    DB::listen(function (QueryExecuted $query) use (&$asked): void {
        if (str_contains($query->sql, 'AS past')) {
            $asked[] = [$query->sql, $query->bindings];
        }
    });
    app(RetentionRules::class)->all()[W25L_LOGINS]->count(new RetentionTerm('retention.operations.years', 5, CarbonImmutable::now()));
    expect($asked)->toHaveCount(1);

    expect(IndexPlan::of(...$asked[0]))->toMatch('/(Index Scan using|Index Only Scan using|Bitmap Index Scan on) users_workers_index/')
        ->toMatch('/(Index Scan using|Index Only Scan using|Bitmap Index Scan on) user_roles_user_id_index/');
});
