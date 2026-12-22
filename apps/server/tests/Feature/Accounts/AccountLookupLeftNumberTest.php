<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Models\User;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Accounts\Support\StaffLookups;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\AdminPagesContract;
use Tests\Support\FlowsFixtures;
use Tests\Support\MoveFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\SettingsFixtures;

/*
 * Review RW8D2, H-2 and the ids of AD-09 (plan-WP-08 decisions 36 and 37): the owner of a stolen account calls with the
 * only number they know, the one the account left, so the look-up finds it by that number too while the reuse block of the
 * number lasts, with the date and the way. The result carries the ids the staff forms ask for, and every person it shows
 * has an access row of its own.
 */

const LEFT_NUMBER_REASON = 'The owner calls and lost the account';

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->staff = AccessFixtures::staff(['OPS'], 'Sadia Support');
    AccessFixtures::signIn($this->staff, stepUp: false);
});

/** $user moved from its number of now to $new, $daysAgo days ago. */
function leftNumber(User $user, string $new, string $method = 'support_check', string $ago = '0 seconds'): PhoneChangeRequest
{
    $old = (string) $user->phone_enc;
    $at = test()->clock->now()->sub($ago);
    $row = PhoneChangeRequest::factory()->when($method === 'support_check', fn ($factory) => $factory->support())->create([
        'user_id' => $user->id, 'status' => 'verified', 'method' => $method,
        'old_phone_hash' => BlindIndex::of(BlindIndex::PHONE, $old), 'new_phone_hash' => BlindIndex::of(BlindIndex::PHONE, $new),
        'checked_by' => AccessFixtures::staff(['OPS'], 'Ops Checker')->id, 'approved_by' => AccessFixtures::staff(['OPS'], 'Ops Approver')->id,
    ] + MoveFixtures::facts());
    $row->forceFill(['status' => 'completed', 'completed_at' => $at, 'new_phone_enc' => null])->save();
    $user->forceFill(['phone_enc' => $new, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, $new)])->save();

    return $row->refresh();
}

/** The path of the look-up a search for $phone led to. */
function leftNumberSearch(string $phone): string
{
    $answer = test()->withHeaders(SettingsFixtures::inertia('http://localhost/admin/accounts'))
        ->post('/admin/accounts/search', ['phone' => $phone, 'reason' => LEFT_NUMBER_REASON])->assertStatus(303);
    test()->flushHeaders();

    return (string) parse_url((string) $answer->headers->get('Location'), PHP_URL_PATH);
}

/** @return array<string, mixed>|null the account of the look-up page, its props held to the contract */
function leftNumberAccount(string $path): ?array
{
    $answer = test()->withHeaders(SettingsFixtures::inertia())->get($path)->assertOk();
    test()->flushHeaders();
    $props = array_intersect_key($answer->json('props'), array_flip(['searched', 'account', 'actions']));
    expect(AdminPagesContract::mismatches('admin/accounts/lookup', $props))->toBe([]);

    return $props['account'];
}

/** @return list<string> the persons the access log names since the last call, in id order */
function leftNumberReads(): array
{
    $ids = DB::table('access_logs')->where('basis', 'staff_permission')->where('user_id', test()->staff->id)->orderBy('person_id')->pluck('person_id')->all();

    return array_map(strval(...), $ids);
}

it('finds an account by the number it left, with the date and the way, and reads the number of now for the staff', function (string $method, string $by): void {
    [$user, $person] = PeopleFixtures::patient();
    $old = (string) $user->phone_enc;
    $new = FlowsFixtures::phone();
    leftNumber($user, $new, $method, '3 days');

    $account = leftNumberAccount(leftNumberSearch($old));

    expect($account)->not->toBeNull()
        ->and($account['userId'])->toBe($user->id)
        ->and($account['personId'])->toBe($person->id)
        ->and($account['phoneMasked'])->toEndWith(substr($new, -3))
        ->and($account['leftNumberAt'])->toStartWith($this->clock->now()->subDays(3)->setTimezone('Asia/Dhaka')->format('Y-m-d\TH:i:s'))
        ->and($account['leftNumberBy'])->toBe($by)
        ->and(json_encode($account))->not->toContain(substr($old, 4))
        ->and(json_encode($account))->not->toContain(substr($new, 4))
        // Written like every look-up: on the account, with the reason, and counted.
        ->and(AccessFixtures::audits(StaffLookups::SEARCHED_ACCOUNT)[0]->subject_id)->toBe($user->id)
        ->and(leftNumberReads())->toBe([$person->id])
        ->and(app(StaffLookups::class)->countToday($this->staff->id))->toBe(1);

    // By its number of now it is the same account, and no number left behind is spoken of.
    $now = leftNumberAccount(leftNumberSearch($new));
    expect($now['userId'])->toBe($user->id)
        ->and($now['leftNumberAt'])->toBeNull()
        ->and($now['leftNumberBy'])->toBeNull();
})->with([
    'a support move' => ['support_check', 'support'],
    'a move with both codes' => ['old_and_new_codes', 'both_codes'],
]);

it('says no match for a number nobody left, one of an open or refused move, and one past the reuse block', function (): void {
    [$open] = PeopleFixtures::patient();
    PhoneChangeRequest::factory()->support()->create(['user_id' => $open->id, 'status' => 'rejected',
        'old_phone_hash' => BlindIndex::of(BlindIndex::PHONE, $refused = FlowsFixtures::phone())]);
    [$inside] = PeopleFixtures::patient('Inside Block');
    $insideOld = (string) $inside->phone_enc;
    leftNumber($inside, FlowsFixtures::phone(), ago: '89 days');
    [$past] = PeopleFixtures::patient('Past Block');
    $pastOld = (string) $past->phone_enc;
    leftNumber($past, FlowsFixtures::phone(), ago: '90 days');

    expect(leftNumberAccount(leftNumberSearch(FlowsFixtures::phone())))->toBeNull()
        ->and(leftNumberAccount(leftNumberSearch($refused)))->toBeNull()
        ->and(leftNumberAccount(leftNumberSearch($pastOld)))->toBeNull()
        ->and(leftNumberAccount(leftNumberSearch($insideOld))['userId'])->toBe($inside->id);
});

it('shows the account that holds the number now, not the one that left it', function (): void {
    [$gone] = PeopleFixtures::patient('Gone Person');
    $old = (string) $gone->phone_enc;
    leftNumber($gone, FlowsFixtures::phone());
    [$holder] = PeopleFixtures::patient('Holder Person');
    $holder->forceFill(['phone_enc' => $old, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, $old)])->save();

    $account = leftNumberAccount(leftNumberSearch($old));

    expect($account['userId'])->toBe($holder->id)
        ->and($account['leftNumberAt'])->toBeNull();
});

it('reads the same number of times for a holder, a number left behind, a staff number and nobody', function (): void {
    [$holder] = PeopleFixtures::patient();
    [$moved] = PeopleFixtures::patient('Moved Person');
    $old = (string) $moved->phone_enc;
    leftNumber($moved, FlowsFixtures::phone());
    $numbers = ['holder' => (string) $holder->phone_enc, 'left' => $old, 'staff' => (string) AccessFixtures::staff(['OPS'], 'Other')->phone_enc, 'nobody' => FlowsFixtures::phone()];
    // The first search of a process fills caches (settings, permissions).
    leftNumberSearch(FlowsFixtures::phone());

    $reads = [];
    foreach ($numbers as $case => $phone) {
        DB::enableQueryLog();
        leftNumberSearch($phone);
        $reads[$case] = count(array_filter(DB::getQueryLog(), fn (array $query): bool => str_starts_with(strtolower(ltrim($query['query'])), 'select')));
        DB::flushQueryLog();
        DB::disableQueryLog();
    }

    expect(array_unique($reads))->toHaveCount(1, (string) json_encode($reads));
});

it('carries the person ids of the family and of the dependants removed inside the restore window, and logs one read for each', function (): void {
    [$user, $person] = PeopleFixtures::patient('Rahima Begum');
    $group = PeopleFixtures::group($person);
    $child = PeopleFixtures::dependant($group, 'Tuni');
    [, $husband] = PeopleFixtures::patient('Karim Uddin');
    PeopleFixtures::adult($group, $husband);
    $removed = PeopleFixtures::dependant($group, 'Removed Child');
    $late = PeopleFixtures::dependant($group, 'Late Child');
    $days = 30;
    foreach ([[$removed, '2 days'], [$late, "{$days} days"]] as [$gone, $ago]) {
        $at = $this->clock->now()->sub($ago);
        FamilyMember::query()->where('person_id', $gone->id)->update(['left_at' => $at]);
        Person::query()->whereKey($gone->id)->update(['deleted_at' => $at]);
    }
    // Another family, which this person is an adult of without managing its dependants.
    [, $mother] = PeopleFixtures::patient('Amena Khatun');
    $second = PeopleFixtures::group($mother);
    PeopleFixtures::adult($second, $person, manages: false);
    $theirs = PeopleFixtures::dependant($second, 'Not Hers');
    FamilyMember::query()->where('person_id', $theirs->id)->update(['left_at' => $this->clock->now()]);
    Person::query()->whereKey($theirs->id)->update(['deleted_at' => $this->clock->now()]);

    $path = leftNumberSearch((string) $user->phone_enc);
    $account = leftNumberAccount($path);

    $families = collect($account['families'])->keyBy('groupId');
    expect(collect($families[$group->id]['members'])->pluck('personId')->sort()->values()->all())
        ->toBe(collect([$person->id, $child->id, $husband->id])->sort()->values()->all())
        ->and($account['removedDependants'])->toHaveCount(1)
        ->and(array_keys($account['removedDependants'][0]))->toEqualCanonicalizing(['personId', 'name', 'removedOn'])
        ->and($account['removedDependants'][0]['personId'])->toBe($removed->id)
        ->and($account['removedDependants'][0]['name'])->toBe('Removed Child')
        ->and($account['removedDependants'][0]['removedOn'])->toStartWith($this->clock->now()->subDays(2)->setTimezone('Asia/Dhaka')->format('Y-m-d\T'))
        // Everybody the page shows, once each: the holder, the child, the husband, the removed child, the mother.
        ->and(leftNumberReads())->toBe(collect([$person->id, $child->id, $husband->id, $removed->id, $mother->id])->sort()->values()->all());

    // Reading the page again is no new look-up, and somebody who joined after the search is not on it: no row names them.
    [, $new] = PeopleFixtures::patient('Joined Later');
    PeopleFixtures::adult($group, $new);
    $again = leftNumberAccount($path);
    expect(json_encode($again))->not->toContain('Joined Later')
        ->and(leftNumberReads())->toHaveCount(5);
});

it('says there is no person id for an account without a profile', function (): void {
    $user = User::factory()->withPhone()->create();
    Person::query()->where('user_id', $user->id)->delete();

    $account = leftNumberAccount(leftNumberSearch((string) $user->phone_enc));

    expect($account['userId'])->toBe($user->id)
        ->and($account['personId'])->toBe('')
        ->and($account['families'])->toBe([])
        ->and($account['removedDependants'])->toBe([])
        ->and(leftNumberReads())->toBe([]);
});
