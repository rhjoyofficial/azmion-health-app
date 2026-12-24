<?php

declare(strict_types=1);

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AuditContext;
use App\Core\Audit\AuditException;
use App\Models\User;
use App\Modules\Accounts\Actions\Access\GrantAccess;
use App\Modules\Accounts\Actions\Access\RevokeAccess;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\DoctorShare;
use App\Modules\Accounts\Support\DoctorShares;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Doctors\Models\Doctor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\PeopleFixtures;

/*
 * The door of Accounts to the shares with doctors (plan-WP-18, "Step 0: for the lead", points 1 and 7): the Vault gives ids
 * and gets plain values, so it needs neither our models nor a word about `access_grants`.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient('Rahima Begum');
    $this->doctor = Doctor::factory()->create(['full_name' => 'Farhana Haque']);
    $this->shares = app(DoctorShares::class);
});

/** One paper shared by the person of the test, as the Vault will do it. */
function dshShare(Doctor $doctor, ?string $itemId = null, string $for = '7 days', ?Person $person = null, ?User $by = null): AccessGrant
{
    return app(GrantAccess::class)->handle($by ?? test()->user, ($person ?? test()->person)->id, 'doctor_share', 'doctor', $doctor->id, Scope::VaultItem,
        validUntil: test()->clock->now()->add($for), itemType: 'vault_item', itemId: $itemId ?? strtolower((string) Str::uuid7()));
}

function dshIsLive(AccessGrant $grant): bool
{
    return $grant->refresh()->revoked_at === null;
}

/** @param list<DoctorShare> $shares @return list<string> */
function dshIds(array $shares): array
{
    return array_map(fn (DoctorShare $share): string => $share->id, $shares);
}

it('lists the live shares of a person with everything the page shows, and nothing of anybody else', function (): void {
    $begun = $this->clock->now();
    $paper = strtolower((string) Str::uuid7());
    $grant = dshShare($this->doctor, $paper);
    [$other, $stranger] = PeopleFixtures::patient('Other One');
    dshShare($this->doctor, $paper, person: $stranger, by: $other);
    PeopleFixtures::share($this->person, $other, ['vault_all']);

    $live = $this->shares->live($this->person->id);

    expect($live)->toHaveCount(1)
        ->and($live[0]->id)->toBe($grant->id)
        ->and($live[0]->doctorId)->toBe($this->doctor->id)
        ->and($live[0]->doctorName)->toBe('Farhana Haque')
        ->and($live[0]->scope)->toBe('vault_item')
        ->and($live[0]->itemId)->toBe($paper)
        ->and($live[0]->sharedByUserId)->toBe($this->user->id)
        ->and($live[0]->sharedByName)->toBe('Rahima Begum')
        ->and($live[0]->startedAt->equalTo($begun))->toBeTrue()
        ->and($live[0]->endsAt->equalTo($begun->addDays(7)))->toBeTrue()
        ->and($live[0]->endedAt)->toBeNull()
        ->and($this->shares->ended($this->person->id))->toBe([])
        ->and($this->shares->live('not-an-id'))->toBe([])
        ->and($this->shares->ended((string) Str::uuid7()))->toBe([]);
});

it('lists what ended in the last 30 days, the newest first, with the real end: the stop or the last moment', function (): void {
    $begun = $this->clock->now();
    $long = dshShare($this->doctor, for: '2 days');
    $stopped = dshShare($this->doctor, for: '20 days');
    $this->clock->advance('1 hour');
    app(RevokeAccess::class)->handle($this->user, $stopped);

    expect(dshIds($this->shares->live($this->person->id)))->toBe([$long->id])
        ->and(dshIds($this->shares->ended($this->person->id)))->toBe([$stopped->id]);

    // The last moment itself is over: PersonAccess gives nothing any more.
    $this->clock->advance('47 hours');
    $ended = $this->shares->ended($this->person->id);
    expect($this->shares->live($this->person->id))->toBe([])
        ->and(dshIds($ended))->toBe([$long->id, $stopped->id])
        ->and($ended[0]->endedAt?->equalTo($begun->addDays(2)))->toBeTrue()
        ->and($ended[1]->endedAt?->equalTo($begun->addHour()))->toBeTrue()
        ->and($ended[1]->endsAt->equalTo($begun->addDays(20)))->toBeTrue()
        ->and($ended[1]->startedAt->equalTo($begun))->toBeTrue();

    $this->clock->advance('29 days');
    expect(dshIds($this->shares->ended($this->person->id)))->toBe([$long->id]);
    $this->clock->advance('1 day');
    expect($this->shares->ended($this->person->id))->toBe([]);
});

it('shows an extended share as one, from its first day on: the row it replaced has not ended', function (): void {
    $begun = $this->clock->now();
    $paper = strtolower((string) Str::uuid7());
    $first = dshShare($this->doctor, $paper, '2 days');
    $this->clock->advance('1 day');
    app(RevokeAccess::class)->handle($this->user, $first);
    $this->clock->advance('1 second');
    $second = dshShare($this->doctor, $paper, '5 days');

    $live = $this->shares->live($this->person->id);
    expect(dshIds($live))->toBe([$second->id])
        ->and($live[0]->startedAt->equalTo($begun))->toBeTrue()
        ->and($this->shares->ended($this->person->id))->toBe([]);

    $this->clock->advance('6 days');
    $ended = $this->shares->ended($this->person->id);
    expect(dshIds($ended))->toBe([$second->id])
        ->and($ended[0]->startedAt->equalTo($begun))->toBeTrue();
});

it('keeps a share that was stopped and given again later as two, so the trace of the first stays', function (): void {
    $paper = strtolower((string) Str::uuid7());
    $first = dshShare($this->doctor, $paper);
    $this->clock->advance('1 minute');
    app(RevokeAccess::class)->handle($this->user, $first);
    $this->clock->advance('1 minute');
    $again = dshShare($this->doctor, $paper);

    expect(dshIds($this->shares->live($this->person->id)))->toBe([$again->id])
        ->and(dshIds($this->shares->ended($this->person->id)))->toBe([$first->id]);
});

it('ends the live doctor shares of one item, and no other grant', function (): void {
    $paper = strtolower((string) Str::uuid7());
    $one = dshShare($this->doctor, $paper);
    $two = dshShare(Doctor::factory()->create(), $paper);
    $otherPaper = dshShare($this->doctor);
    [$adult, $stranger] = PeopleFixtures::patient('Other One');
    $elsewhere = dshShare($this->doctor, $paper, person: $stranger, by: $adult);
    $family = AccessGrant::factory()->create(['person_id' => $this->person->id, 'grantee_id' => $adult->id, 'scope' => 'vault_item', 'item_type' => 'vault_item', 'item_id' => $paper, 'granted_by' => $this->user->id]);

    expect($this->shares->endOfItem($this->person->id, $paper, 'item_hidden'))->toBe(2)
        ->and(array_map(dshIsLive(...), [$one, $two, $otherPaper, $elsewhere, $family]))->toBe([false, false, true, true, true])
        ->and($this->shares->endOfItem($this->person->id, $paper, 'item_hidden'))->toBe(0)
        ->and($this->shares->endOfItem($this->person->id, 'not-an-id'))->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'access_grant.revoked')->pluck('reason')->all())->toBe(['item_hidden', 'item_hidden']);
});

it('ends every live share with one doctor, whatever was shared', function (): void {
    $paper = dshShare($this->doctor);
    $whole = AccessGrant::factory()->doctorShare()->create(['person_id' => $this->person->id, 'grantee_id' => $this->doctor->id, 'granted_by' => $this->user->id, 'valid_from' => $this->clock->now(), 'valid_until' => $this->clock->now()->addDays(3)]);
    // Nothing writes a share that starts later; if one is there, "stop" stops it too.
    $later = AccessGrant::factory()->doctorShare()->create(['person_id' => $this->person->id, 'grantee_id' => $this->doctor->id, 'scope' => 'consults', 'granted_by' => $this->user->id, 'valid_from' => $this->clock->now()->addDay(), 'valid_until' => $this->clock->now()->addDays(3)]);
    $other = dshShare(Doctor::factory()->create());

    expect($this->shares->endOfDoctor($this->person->id, $this->doctor->id))->toBe(3)
        ->and(array_map(dshIsLive(...), [$paper, $whole, $later, $other]))->toBe([false, false, false, true]);
});

it('ends one share by its id once, and only a doctor share of this person', function (): void {
    $grant = dshShare($this->doctor);
    [$adult, $stranger] = PeopleFixtures::patient('Other One');
    $elsewhere = dshShare($this->doctor, person: $stranger, by: $adult);
    $family = AccessGrant::factory()->create(['person_id' => $this->person->id, 'grantee_id' => $adult->id, 'granted_by' => $this->user->id]);
    $over = dshShare($this->doctor, for: '1 hour');
    $this->clock->advance('2 hours');

    expect($this->shares->endOne($this->person->id, $elsewhere->id))->toBeFalse()
        ->and($this->shares->endOne($this->person->id, $family->id))->toBeFalse()
        ->and($this->shares->endOne($this->person->id, $over->id))->toBeFalse()
        ->and($this->shares->endOne($this->person->id, 'not-an-id'))->toBeFalse()
        ->and(array_map(dshIsLive(...), [$elsewhere, $family, $over]))->toBe([true, true, true])
        ->and($this->shares->endOne($this->person->id, strtoupper($grant->id)))->toBeTrue()
        ->and(dshIsLive($grant))->toBeFalse()
        ->and($this->shares->endOne($this->person->id, $grant->id))->toBeFalse();
});

it('knows a share under an id it had before: the live share of the same doctor and paper, or the last one that ended', function (): void {
    $paper = strtolower((string) Str::uuid7());
    $first = dshShare($this->doctor, $paper);
    dshShare($this->doctor);
    dshShare(Doctor::factory()->create(), $paper);
    $replace = function (AccessGrant $old) use ($paper): AccessGrant {
        $this->clock->advance('1 day');
        app(RevokeAccess::class)->handle($this->user, $old, 'extended');

        return dshShare($this->doctor, $paper);
    };
    $second = $replace($first);
    $third = $replace($second);
    [$adult, $stranger] = PeopleFixtures::patient('Other One');
    $elsewhere = dshShare($this->doctor, $paper, person: $stranger, by: $adult);
    $family = AccessGrant::factory()->create(['person_id' => $this->person->id, 'grantee_id' => $adult->id, 'granted_by' => $this->user->id]);
    $standing = fn (string $id): ?DoctorShare => $this->shares->standing($this->person->id, $id);

    foreach ([$first->id, strtoupper($second->id), $third->id] as $id) {
        expect($standing($id)?->id)->toBe($third->id)->and($standing($id)?->endedAt)->toBeNull();
    }
    foreach ([$elsewhere->id, $family->id, (string) Str::uuid7(), 'not-an-id'] as $id) {
        expect($standing($id))->toBeNull();
    }

    // Long after its end too: longer than "My shares" shows it.
    $this->shares->endOne($this->person->id, $third->id);
    $overAt = $this->clock->now();
    $this->clock->advance('40 days');
    expect($standing($first->id)?->id)->toBe($third->id)
        ->and($standing($first->id)?->endedAt?->equalTo($overAt))->toBeTrue();
});

it('ends by an id the share had before whatever is live of the same doctor and paper, and nothing else', function (): void {
    $paper = strtolower((string) Str::uuid7());
    $old = dshShare($this->doctor, $paper);
    $this->clock->advance('1 day');
    app(RevokeAccess::class)->handle($this->user, $old, 'extended');
    $live = dshShare($this->doctor, $paper);
    $otherPaper = dshShare($this->doctor);
    $otherDoctor = dshShare(Doctor::factory()->create(), $paper);
    $whole = AccessGrant::factory()->doctorShare()->create(['person_id' => $this->person->id, 'grantee_id' => $this->doctor->id, 'granted_by' => $this->user->id, 'valid_from' => $this->clock->now(), 'valid_until' => $this->clock->now()->addDays(3)]);
    [$adult, $stranger] = PeopleFixtures::patient('Other One');
    $elsewhere = dshShare($this->doctor, $paper, person: $stranger, by: $adult);

    expect($this->shares->endStanding($this->person->id, $elsewhere->id))->toBeNull()
        ->and($this->shares->endStanding($this->person->id, 'not-an-id'))->toBeNull()
        ->and($this->shares->endStanding($this->person->id, $old->id, 'stopped'))->toBe(1)
        ->and(array_map(dshIsLive(...), [$live, $otherPaper, $otherDoctor, $whole, $elsewhere]))->toBe([false, true, true, true, true])
        ->and($this->shares->endStanding($this->person->id, $old->id, 'stopped'))->toBe(0)
        // A share that is not of one paper is a share of its own.
        ->and($this->shares->endStanding($this->person->id, $whole->id))->toBe(1)
        ->and(array_map(dshIsLive(...), [$otherPaper, $otherDoctor, $whole]))->toBe([true, true, false]);
});

it('keeps the microseconds of the end, so a share stopped in its first second does not end before it began', function (): void {
    $this->clock->advance('400 milliseconds');
    $grant = dshShare($this->doctor);
    $this->clock->advance('200 milliseconds');
    $this->shares->endOne($this->person->id, $grant->id);

    $ended = $this->shares->ended($this->person->id);
    expect($grant->refresh()->revoked_at?->equalTo($this->clock->now()))->toBeTrue()
        ->and($ended[0]->endedAt?->greaterThan($ended[0]->startedAt))->toBeTrue();
});

/** What the condition for lists says, asked for one person and one item. @return array{bool, string|null} live, until */
function dshSql(User $doctor, string $personId, string $itemId): array
{
    $values = app(DoctorShares::class)->liveValues($doctor);
    $row = DB::selectOne('SELECT '.DoctorShares::liveSql('?', '?').' AS live, '.DoctorShares::liveUntilSql('?', '?').' AS until', [$personId, $itemId, ...$values, $personId, $itemId, ...$values]);

    return [(bool) $row->live, $row->until];
}

it('answers in a list exactly as PersonAccess answers for one item', function (Closure $change, bool $live): void {
    $paper = strtolower((string) Str::uuid7());
    $grant = dshShare($this->doctor, $paper);
    $viewer = User::query()->findOrFail($this->doctor->user_id);
    $asked = $change->call($this, $grant, $this->person, $viewer) ?? [$viewer, $paper];

    app()->forgetScopedInstances();
    $access = app(PersonAccess::class)->hasShare($asked[0], $this->person->id, 'vault_item', $asked[1]);
    [$inList, $until] = dshSql($asked[0], $this->person->id, $asked[1]);

    expect($access)->toBe($live)
        ->and($inList)->toBe($live)
        ->and($until !== null)->toBe($live);
})->with([
    'a live share' => [fn () => null, true],
    'the last moment' => [function (): void {
        $this->clock->advance('7 days');
    }, false],
    'a stopped share' => [function (AccessGrant $grant): void {
        app(RevokeAccess::class)->handle($this->user, $grant);
    }, false],
    'a share that has not begun' => [function (AccessGrant $grant): void {
        $grant->forceFill(['valid_from' => $this->clock->now()->addHour()])->save();
    }, false],
    'a share of everything, which is no share of one paper' => [function (AccessGrant $grant): void {
        $grant->forceFill(['scope' => 'vault_all', 'item_type' => null, 'item_id' => null])->save();
    }, false],
    'another paper' => [fn (AccessGrant $grant, Person $person, User $viewer): array => [$viewer, strtolower((string) Str::uuid7())], false],
    'another doctor' => [fn (AccessGrant $grant): array => [User::query()->findOrFail(Doctor::factory()->create()->user_id), (string) $grant->item_id], false],
    'a removed person' => [function (AccessGrant $grant, Person $person): void {
        DB::table('persons')->where('id', $person->id)->update(['deleted_at' => $this->clock->now()]);
    }, false],
    'an erased person' => [function (AccessGrant $grant, Person $person): void {
        DB::table('persons')->where('id', $person->id)->update(['erased_at' => $this->clock->now()]);
    }, false],
    'a switched-off person' => [function (AccessGrant $grant, Person $person): void {
        DeletionFixtures::off($person);
    }, false],
    'a doctor whose login is locked' => [function (AccessGrant $grant, Person $person, User $viewer): void {
        $viewer->forceFill(['status' => 'locked'])->save();
    }, false],
]);

it('gives a doctor who is not approved nothing in a list, which PersonAccess does not ask', function (string $status): void {
    $paper = strtolower((string) Str::uuid7());
    dshShare($this->doctor, $paper);
    $viewer = User::query()->findOrFail($this->doctor->user_id);
    expect(dshSql($viewer, $this->person->id, $paper)[0])->toBeTrue();

    DB::table('doctors')->where('id', $this->doctor->id)->update(['status' => $status, 'is_bookable' => false]);

    expect(dshSql($viewer, $this->person->id, $paper))->toBe([false, null])
        // The person still sees it and can stop it.
        ->and($this->shares->live($this->person->id))->toHaveCount(1);
})->with(['suspended', 'left', 'under_review']);

it('finds the shares of a doctor and of a person by an index', function (): void {
    dshShare($this->doctor);
    $viewer = User::query()->findOrFail($this->doctor->user_id);
    DB::statement('ANALYZE access_grants');
    DB::statement('SET LOCAL enable_seqscan = off');
    $plan = fn (string $sql, array $values): string => implode("\n", array_column(DB::select('EXPLAIN '.$sql, $values), 'QUERY PLAN'));
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = [$query->sql, $query->bindings];
    });
    $this->shares->live($this->person->id);
    [$sql, $values] = $queries[0];

    expect($plan('SELECT v.id FROM vault_items v WHERE '.DoctorShares::liveSql('v.person_id', 'v.id'), $this->shares->liveValues($viewer)))->toMatch('/access_grants_\w+_(index|unique)/')
        ->and($plan($sql, $values))->toMatch('/access_grants_\w+_(index|unique)/');
});

it('writes the row of the access log for a list page, with the person as its subject', function (): void {
    $viewer = User::query()->findOrFail($this->doctor->user_id);
    $this->actingAs($viewer);
    expect(fn () => $this->shares->logListRead($this->person->id, AccessBasis::Share))->toThrow(AuditException::class);

    app(AuditContext::class)->setActorRole('DOC');
    $this->shares->logListRead($this->person->id, AccessBasis::Share);

    $rows = DB::table('access_logs')->get(['user_id', 'role', 'person_id', 'subject_type', 'subject_id', 'basis'])->map(fn (object $row): array => (array) $row)->all();
    expect($rows)->toBe([[
        'user_id' => $viewer->id, 'role' => 'DOC', 'person_id' => $this->person->id, 'subject_type' => 'persons', 'subject_id' => $this->person->id, 'basis' => 'share',
    ]]);
});
