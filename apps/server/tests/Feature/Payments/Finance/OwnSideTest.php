<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\PersonsNear;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Payments\Support\OwnSide;
use App\Modules\Payments\Support\TwoPeople;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BookingFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\IndexPlan;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/* The lists of finance hide the buttons for money of the reader's own side. The rule is TwoPeople::isOwn(); the list says the same with a few questions. */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    $this->staff = OfficeFixtures::office(['FIN'], 'Ann Office');
    [$this->user, $this->person] = BookingFixtures::signedUp();
    [$this->stranger, $this->strangersRecord] = BookingFixtures::signedUp();
});

it('says what the rule says, for every way to be on the side of the money', function (string $case, bool $isOwn): void {
    $row = [$this->user->id, $this->person->id];
    match ($case) {
        'a stranger' => null,
        'the payer' => $row[0] = $this->staff->id,
        'the phone of the payer' => Pay::samePhone($this->staff, $this->user),
        'the phone of a caregiver' => Pay::samePhone($this->staff, BookingFixtures::caregiver($this->person, ['bookings'])),
        'the phone of the parent of the patient' => (function () use (&$row): void {
            $row = [$this->stranger->id, BookingFixtures::child($this->person)->id];
            Pay::samePhone($this->staff, $this->user);
        })(),
        'the phone of the parent, and the child is no patient here' => (function () use (&$row): void {
            BookingFixtures::child($this->person);
            $row = [$this->user->id, null];
            Pay::samePhone($this->staff, $this->user);
        })(),
        'the phone of the patient whom another one paid for' => (function () use (&$row): void {
            $row = [$this->stranger->id, $this->person->id];
            Pay::samePhone($this->staff, $this->user);
        })(),
        default => throw new LogicException($case),
    };
    app()->forgetScopedInstances();
    $staff = User::query()->findOrFail($this->staff->id);
    $list = app(OwnSide::class)->of($staff, [$row, [$this->stranger->id, $this->strangersRecord->id]]);
    expect($list[OwnSide::key(...$row)])->toBe($isOwn)->and(app(TwoPeople::class)->isOwn($staff, ...$row))->toBe($isOwn)
        ->and($list[OwnSide::key($this->stranger->id, $this->strangersRecord->id)])->toBeFalse();
})->with([
    ['a stranger', false], ['the payer', true], ['the phone of the payer', true], ['the phone of a caregiver', true], ['the phone of the parent of the patient', true],
    ['the phone of the parent, and the child is no patient here', true], ['the phone of the patient whom another one paid for', true],
]);

it('says what the rule says for every kind of tie, and for one that has ended', function (string $tie, bool $isOwn): void {
    [$reader, $readersRecord] = PeopleFixtures::patient('Karim Uddin', '1985-01-01');
    $row = [$this->user->id, $this->person->id];
    $doctorShare = function () use (&$reader): AccessGrant {
        $reader = FactorsFixtures::user(['DOC']);
        $doctor = Doctor::factory()->create(['user_id' => $reader->id]);

        return AccessGrant::factory()->create(['person_id' => $this->person->id, 'grantee_type' => 'doctor', 'grantee_id' => $doctor->id, 'scope' => 'prescriptions',
            'valid_from' => $this->clock->now()->subHour(), 'valid_until' => $this->clock->now()->addDay(), 'granted_by' => $this->user->id]);
    };
    $child = function (bool $manages = true) use ($readersRecord): Person {
        $group = PeopleFixtures::group($this->person);
        $child = PeopleFixtures::dependant($group);
        PeopleFixtures::adult($group, $readersRecord, $manages);

        return $child;
    };
    match ($tie) {
        'the own record, paid by another one' => $row = [$this->stranger->id, $readersRecord->id],
        'a child that both manage' => $row = [$this->stranger->id, $child()->id],
        'a child of the payer that both manage, and the money was for the payer' => $child(),
        'a child in a family where the reader manages nothing' => $row = [$this->stranger->id, $child(false)->id],
        'a child that was removed from the family' => $row = (function () use ($child): array {
            $id = $child()->id;
            $this->clock->advance('1 hour');
            DB::table('family_members')->where('person_id', $id)->update(['left_at' => $this->clock->now()]);
            DB::table('persons')->where('id', $id)->update(['deleted_at' => $this->clock->now()]);

            return [$this->stranger->id, $id];
        })(),
        'a family the reader has left' => $row = (function () use ($child, $readersRecord): array {
            $id = $child()->id;
            DB::table('family_members')->where('person_id', $readersRecord->id)->update(['left_at' => $this->clock->now()]);

            return [$this->stranger->id, $id];
        })(),
        'somebody the reader cares for' => $reader = BookingFixtures::caregiver($this->person, ['bookings']),
        'somebody the reader cared for' => (function () use (&$reader): void {
            $reader = BookingFixtures::caregiver($this->person, ['bookings']);
            AccessGrant::query()->where('grantee_id', $reader->id)->update(['revoked_at' => $this->clock->now()]);
        })(),
        'one paper of the family' => (function () use ($child, $reader): void {
            $child(false);
            PeopleFixtures::share($this->person, $reader, ['prescriptions']);
        })(),
        'a share with the doctor whom the reader is' => $doctorShare(),
        'a share with that doctor that was taken back' => $doctorShare()->forceFill(['revoked_at' => $this->clock->now()])->save(),
        default => throw new LogicException($tie),
    };
    app()->forgetScopedInstances();
    $rule = app(TwoPeople::class)->isOwn($reader, ...$row);
    expect($rule)->toBe($isOwn)->and(app(OwnSide::class)->of($reader, [$row, [$this->stranger->id, $this->strangersRecord->id]]))
        ->toBe([OwnSide::key(...$row) => $rule, OwnSide::key($this->stranger->id, $this->strangersRecord->id) => false]);
})->with([
    ['the own record, paid by another one', true], ['a child that both manage', true], ['a child of the payer that both manage, and the money was for the payer', true],
    ['a child in a family where the reader manages nothing', false], ['a child that was removed from the family', true], ['a family the reader has left', false],
    ['somebody the reader cares for', true], ['somebody the reader cared for', false], ['one paper of the family', true],
    ['a share with the doctor whom the reader is', true], ['a share with that doctor that was taken back', false],
]);

it('finds the records shared with the reader by the index, not by reading every share there is', function (): void {
    DB::insert(<<<'SQL'
        INSERT INTO access_grants (person_id, grantee_type, grantee_id, source, scope, item_type, item_id, valid_from, valid_until, granted_by)
        SELECT ?, kind, gen_random_uuid(), CASE kind WHEN 'doctor' THEN 'doctor_share' ELSE 'family_share' END, 'vault_item', 'vault_item', gen_random_uuid(), now(), now() + interval '7 days', ?
        FROM generate_series(1, 2000) CROSS JOIN (VALUES ('user'), ('doctor')) AS kinds (kind)
        SQL, [$this->person->id, $this->user->id]);
    DB::flushQueryLog();
    DB::enableQueryLog();
    app(PersonsNear::class)->of($this->staff);
    $asked = collect(DB::getQueryLog())->sole(static fn (array $one): bool => str_contains($one['query'], 'access_grants'));
    DB::disableQueryLog();
    $plan = IndexPlan::of($asked['query'], $asked['bindings']);
    expect($plan)->not->toContain('Seq Scan on access_grants')
        ->and(preg_match_all("/Index (Only )?Scan using access_grants_grantee_active_index.*\n\s+Index Cond: \(\(grantee_type = '(user|doctor)'::text\) AND \(grantee_id = /", $plan))->toBe(2, $plan);
});

it('asks as often for twenty rows as for two', function (): void {
    $rows = [];
    foreach (range(1, 20) as $_) {
        [$payer, $record] = BookingFixtures::signedUp();
        $rows[] = [$payer->id, $record->id];
    }
    $questions = function (array $rows): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(OwnSide::class)->of($this->staff, $rows);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    expect($questions($rows))->toBe($questions(array_slice($rows, 0, 2)))->toBeLessThan(5);
});

it('asks nothing for an empty list', function (): void {
    expect(app(OwnSide::class)->of($this->staff, []))->toBe([]);
});
