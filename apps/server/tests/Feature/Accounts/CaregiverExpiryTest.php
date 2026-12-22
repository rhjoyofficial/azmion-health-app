<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Jobs\ExpireCaregiverLinksJob;
use App\Modules\Accounts\Jobs\ExpireInvitationsJob;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\Person;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\PeopleFixtures;

/*
 * plan-WP-08 decision 15: whether an invitation or a link still counts is read from its time; the two hourly jobs only tidy
 * up afterwards. Each may run late, twice or not at all without anyone keeping an access that ended.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

/** An active link of $person to $caregiver with a `profile` and a `bookings` grant, roles synced. */
function cgxLink(Person $person, User $caregiver, ?CarbonImmutable $until): CaregiverLink
{
    $link = CaregiverLink::factory()->active()->create(['person_id' => $person->id, 'caregiver_user_id' => $caregiver->id, 'invited_by' => $person->user_id, 'valid_until' => $until]);
    foreach (['profile', 'bookings'] as $scope) {
        AccessGrant::factory()->create([
            'person_id' => $person->id, 'grantee_type' => 'user', 'grantee_id' => $caregiver->id, 'scope' => $scope, 'source' => 'caregiver_link',
            'caregiver_link_id' => $link->id, 'valid_from' => CarbonImmutable::now(), 'valid_until' => $until, 'granted_by' => $person->user_id,
        ]);
    }
    PeopleFixtures::sync(Person::query()->where('user_id', $caregiver->id)->sole());

    return $link;
}

function cgxLiveGrants(CaregiverLink $link): int
{
    return AccessGrant::query()->where('caregiver_link_id', $link->id)->whereNull('revoked_at')->count();
}

function cgxHolds(User $user, string $role): bool
{
    return DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')->where('user_roles.user_id', $user->id)
        ->whereNull('user_roles.revoked_at')->where('roles.code', $role)->exists();
}

it('closes the record at the end date itself, before any job has run', function (): void {
    [, $rahima] = PeopleFixtures::patient('Rahima Begum');
    [$caregiver] = PeopleFixtures::patient('Nasrin');
    cgxLink($rahima, $caregiver, CarbonImmutable::now()->addDay());
    PeopleFixtures::web($caregiver);
    PeopleFixtures::visit("/app/people/{$rahima->id}")->assertOk();

    $this->clock->advance('1 day');
    PeopleFixtures::web($caregiver);

    PeopleFixtures::visit("/app/people/{$rahima->id}")->assertNotFound();
    [, $props] = PeopleFixtures::page('/app/caregivers');
    expect($props['caringFor'])->toBe([]);
});

it('expires a passed link: its grants revoked, the role gone, other links untouched; a second run changes nothing', function (): void {
    [, $rahima] = PeopleFixtures::patient('Rahima Begum');
    [, $karim] = PeopleFixtures::patient('Karim Ali');
    [$ending] = PeopleFixtures::patient('Nasrin');
    [$staying] = PeopleFixtures::patient('Moyna');
    $passed = cgxLink($rahima, $ending, CarbonImmutable::now()->addDay());
    $later = cgxLink($rahima, $staying, CarbonImmutable::now()->addDays(2));
    $open = cgxLink($karim, $staying, null);
    $this->clock->advance('1 day');

    dispatch_sync(new ExpireCaregiverLinksJob);
    $audits = DB::table('audit_logs')->count();
    dispatch_sync(new ExpireCaregiverLinksJob);

    expect($passed->refresh()->only(['status', 'ended_by']))->toBe(['status' => 'expired', 'ended_by' => null])
        ->and(cgxLiveGrants($passed))->toBe(0)
        ->and(cgxHolds($ending, 'CG'))->toBeFalse()
        ->and($later->refresh()->status)->toBe('active')->and(cgxLiveGrants($later))->toBe(2)
        ->and($open->refresh()->status)->toBe('active')->and(cgxLiveGrants($open))->toBe(2)
        ->and(cgxHolds($staying, 'CG'))->toBeTrue()
        ->and(AccessFixtures::audits('caregiver_link.expired'))->toHaveCount(1)
        ->and(DB::table('audit_logs')->count())->toBe($audits);
});

it('keeps the caregiver role while another link of the same caregiver is live', function (): void {
    [, $rahima] = PeopleFixtures::patient('Rahima Begum');
    [, $karim] = PeopleFixtures::patient('Karim Ali');
    [$caregiver] = PeopleFixtures::patient('Nasrin');
    cgxLink($rahima, $caregiver, CarbonImmutable::now()->addDay());
    cgxLink($karim, $caregiver, null);
    $this->clock->advance('1 day');

    dispatch_sync(new ExpireCaregiverLinksJob);

    expect(cgxHolds($caregiver, 'CG'))->toBeTrue();
});

it('takes a new link for the same two people while the passed one still waits for the job', function (): void {
    [$patient, $rahima] = PeopleFixtures::patient('Rahima Begum');
    [$caregiver] = PeopleFixtures::patient('Nasrin');
    $old = cgxLink($rahima, $caregiver, CarbonImmutable::now()->addDay());
    $this->clock->advance('2 days');
    PeopleFixtures::web($patient, stepUp: true);
    PeopleFixtures::form('post', "/app/people/{$rahima->id}/caregivers", ['phone' => $caregiver->phone_enc, 'confirmed' => true, 'scopes' => ['bookings'], 'end_preset_days' => null])->assertSessionHasNoErrors();
    [, $props] = PeopleFixtures::page("/app/people/{$rahima->id}/caregivers/new");
    PeopleFixtures::web($caregiver);

    PeopleFixtures::form('post', '/app/invitations/'.AccountInvitation::query()->sole()->id.'/accept', ['code' => $props['issuedCode']])->assertSessionHasNoErrors();

    expect($old->refresh()->status)->toBe('expired')->and(cgxLiveGrants($old))->toBe(0)
        ->and(CaregiverLink::query()->where('status', 'active')->count())->toBe(1)->and(cgxHolds($caregiver, 'CG'))->toBeTrue();
});

it('expires passed invitations only, once, and frees their places in the family', function (): void {
    [$holder, $karim] = PeopleFixtures::patient('Karim Ali');
    $group = PeopleFixtures::group($karim, max: 2);
    $at = CarbonImmutable::now();
    $passed = AccountInvitation::factory()->create(['family_group_id' => $group->id, 'invited_by' => $holder->id, 'expires_at' => $at->addDay()]);
    $waiting = AccountInvitation::factory()->create(['invited_by' => $holder->id, 'expires_at' => $at->addDays(3)]);
    $answered = AccountInvitation::factory()->create(['invited_by' => $holder->id, 'expires_at' => $at->addDay(), 'status' => 'declined', 'responded_at' => $at]);
    $this->clock->advance('1 day');

    dispatch_sync(new ExpireInvitationsJob);
    dispatch_sync(new ExpireInvitationsJob);

    expect($passed->refresh()->status)->toBe('expired')->and($waiting->refresh()->status)->toBe('pending')->and($answered->refresh()->status)->toBe('declined')
        ->and(AccessFixtures::audits('invitation.expired'))->toHaveCount(1);
});

it('repairs a side role that disagrees with the memberships and links', function (string $job): void {
    [$parent, $karim] = PeopleFixtures::patient('Karim Ali');
    $group = PeopleFixtures::group($karim);
    PeopleFixtures::dependant($group);
    [$stale] = PeopleFixtures::patient('Stale');
    // As if a sync had been lost: a parent without FAD, and an account with a CG that no link gives.
    DB::table('user_roles')->where('user_id', $parent->id)->whereIn('role_id', DB::table('roles')->where('code', 'FAD')->pluck('id'))->update(['revoked_at' => now()]);
    DB::table('user_roles')->insert(['id' => (string) Str::uuid7(), 'user_id' => $stale->id, 'role_id' => DB::table('roles')->where('code', 'CG')->value('id'), 'granted_by' => $stale->id, 'granted_at' => now()]);

    dispatch_sync(new $job);

    expect(cgxHolds($parent, 'FAD'))->toBeTrue()->and(cgxHolds($stale, 'CG'))->toBeFalse();
})->with([ExpireInvitationsJob::class, ExpireCaregiverLinksJob::class]);

it('runs both jobs every hour, never two of one at a time', function (string $job): void {
    $event = collect(app(Schedule::class)->events())->first(fn (object $event): bool => $event->description === $job);

    expect($event)->not->toBeNull()->and($event->expression)->toBe('0 * * * *')->and($event->withoutOverlapping)->toBeTrue();
})->with([ExpireInvitationsJob::class, ExpireCaregiverLinksJob::class]);

/* "repairs a side role" above inserts into a column user_roles does not have (granted_at): wrong as committed. The same, rightly: */
it('gives a lost family role back and takes a caregiver role no link gives', function (string $job): void {
    [$parent, $karim] = PeopleFixtures::patient('Karim Ali');
    PeopleFixtures::dependant(PeopleFixtures::group($karim));
    [$stale] = PeopleFixtures::patient('Stale');
    $role = fn (string $code): string => (string) DB::table('roles')->where('code', $code)->value('id');
    DB::table('user_roles')->where('user_id', $parent->id)->where('role_id', $role('FAD'))->update(['revoked_at' => now()]);
    DB::table('user_roles')->insert(['id' => (string) Str::uuid7(), 'user_id' => $stale->id, 'role_id' => $role('CG')]);
    expect(cgxHolds($parent, 'FAD'))->toBeFalse()->and(cgxHolds($stale, 'CG'))->toBeTrue();

    dispatch_sync(new $job);
    dispatch_sync(new $job);

    expect(cgxHolds($parent, 'FAD'))->toBeTrue()->and(cgxHolds($stale, 'CG'))->toBeFalse();
})->with([ExpireInvitationsJob::class, ExpireCaregiverLinksJob::class]);
