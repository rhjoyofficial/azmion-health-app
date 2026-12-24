<?php

declare(strict_types=1);

use App\Core\Http\ETag;
use App\Models\User;
use App\Modules\Accounts\Actions\Access\GrantAccess;
use App\Modules\Accounts\Actions\Access\RevokeAccess;
use App\Modules\Accounts\Actions\Family\RemoveFamilyAdult;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PrivacyRule;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Foundation\Actions\LockAccount;
use App\Modules\Foundation\Support\AuthProblem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsPagesContract;
use Tests\Support\ActingFor;
use Tests\Support\DeletionFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;

/*
 * plan-WP-08 decision 17: the grant writers. Step 1 builds GrantAccess (revokes a passed row of the same key, then
 * inserts, so a re-share after an expiry never trips the live-scope UNIQUE) and RevokeAccess (sets revoked_at once).
 * The sharing page (GET/PUT /profiles/{id}/sharing, the diff under the person row lock, the set version) is added here
 * by its group.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->owner = FactorsFixtures::user(['PAT']);
    $this->person = Person::factory()->create(['user_id' => $this->owner->id, 'created_by' => $this->owner->id]);
    $this->grantee = FactorsFixtures::user(['PAT']);
});

/** @return list<string> the action words of the audit rows of one grant row, oldest first */
function shaAudits(string $grantId): array
{
    return DB::table('audit_logs')->where('subject_id', $grantId)->orderBy('occurred_at')->orderBy('id')->pluck('action')->all();
}

it('writes a live family share and audits it', function (): void {
    $grant = app(GrantAccess::class)->handle($this->owner, $this->person->id, 'family_share', 'user', $this->grantee->id, Scope::Bookings);

    expect($grant->source)->toBe('family_share')
        ->and($grant->scope)->toBe('bookings')
        ->and($grant->granted_by)->toBe($this->owner->id)
        ->and($grant->valid_from->equalTo(CarbonImmutable::now()))->toBeTrue()
        ->and($grant->valid_until)->toBeNull()
        ->and($grant->revoked_at)->toBeNull()
        ->and(shaAudits($grant->id))->toBe(['access_grant.granted']);
});

it('returns the live row unchanged when the same scope is granted twice', function (): void {
    $first = app(GrantAccess::class)->handle($this->owner, $this->person->id, 'family_share', 'user', $this->grantee->id, Scope::Bookings);
    $second = app(GrantAccess::class)->handle($this->owner, $this->person->id, 'family_share', 'user', $this->grantee->id, Scope::Bookings);

    expect($second->id)->toBe($first->id)
        ->and(AccessGrant::query()->where('person_id', $this->person->id)->count())->toBe(1)
        ->and(shaAudits($first->id))->toBe(['access_grant.granted']);
});

it('revokes a passed row of the same key before it inserts, so a re-share after an expiry works', function (): void {
    $old = app(GrantAccess::class)->handle($this->owner, $this->person->id, 'family_share', 'user', $this->grantee->id, Scope::Payments, validUntil: CarbonImmutable::now()->addDay());
    $this->clock->advance('2 days');

    $new = app(GrantAccess::class)->handle($this->owner, $this->person->id, 'family_share', 'user', $this->grantee->id, Scope::Payments);

    expect($new->id)->not->toBe($old->id)
        ->and($old->refresh()->revoked_at?->equalTo(CarbonImmutable::now()))->toBeTrue()
        ->and(shaAudits($old->id))->toBe(['access_grant.granted', 'access_grant.revoked'])
        ->and(AccessGrant::query()->where('person_id', $this->person->id)->whereNull('revoked_at')->pluck('id')->all())->toBe([$new->id]);
});

it('keeps a caregiver grant and a family share of the same scope as two rows with two lives', function (): void {
    $link = CaregiverLink::factory()->active()->create(['person_id' => $this->person->id, 'caregiver_user_id' => $this->grantee->id, 'invited_by' => $this->owner->id]);
    $share = app(GrantAccess::class)->handle($this->owner, $this->person->id, 'family_share', 'user', $this->grantee->id, Scope::Bookings);
    $care = app(GrantAccess::class)->handle($this->owner, $this->person->id, 'caregiver_link', 'user', $this->grantee->id, Scope::Bookings, $link->id);

    app(RevokeAccess::class)->handle($this->owner, $care);

    expect($care->id)->not->toBe($share->id)
        ->and($care->caregiver_link_id)->toBe($link->id)
        ->and($care->refresh()->revoked_at)->not->toBeNull()
        ->and($share->refresh()->revoked_at)->toBeNull();
});

it('writes a doctor share for one vault item with its end date', function (): void {
    $doctor = Doctor::factory()->create();
    $itemId = strtolower((string) Str::uuid7());
    $until = CarbonImmutable::now()->addDays(7);

    $grant = app(GrantAccess::class)->handle($this->owner, $this->person->id, 'doctor_share', 'doctor', $doctor->id, Scope::VaultItem, validUntil: $until, itemType: 'vault_document', itemId: $itemId);

    expect($grant->grantee_type)->toBe('doctor')
        ->and($grant->item_id)->toBe($itemId)
        ->and($grant->valid_until?->equalTo($until))->toBeTrue();
});

it('refuses the two scopes that are never a grant row', function (Scope $scope): void {
    expect(fn () => app(GrantAccess::class)->handle($this->owner, $this->person->id, 'family_share', 'user', $this->grantee->id, $scope))
        ->toThrow(InvalidArgumentException::class);
})->with([[Scope::Manage], [Scope::RemovedRecord]]);

it('revokes once and audits once; a second revoke changes nothing', function (): void {
    $grant = app(GrantAccess::class)->handle($this->owner, $this->person->id, 'family_share', 'user', $this->grantee->id, Scope::Consults);
    $this->clock->advance('60 seconds');

    expect(app(RevokeAccess::class)->handle($this->owner, $grant, 'no longer needed'))->toBeTrue();
    $revokedAt = $grant->refresh()->revoked_at;
    $this->clock->advance('60 seconds');

    expect(app(RevokeAccess::class)->handle($this->owner, $grant))->toBeFalse()
        ->and($grant->refresh()->revoked_at?->equalTo($revokedAt))->toBeTrue()
        ->and(shaAudits($grant->id))->toBe(['access_grant.granted', 'access_grant.revoked'])
        ->and(DB::table('audit_logs')->where('subject_id', $grant->id)->where('action', 'access_grant.revoked')->value('reason'))->toBe('no longer needed');
});

/*
 * Step 2, group B: the sharing page (PA-91) and SetSharing, web and app (decisions 8, 17, 46).
 */

/**
 * Karim holds a family with his wife Salma (an adult who manages nobody), his brother Rafiq (who manages the dependants)
 * and his daughter Tuni.
 *
 * @return array{karim: User, karimP: Person, salma: User, salmaP: Person, rafiq: User, rafiqP: Person, tuni: Person, group: FamilyGroup, salmaRow: FamilyMember}
 */
function shaFamily(): array
{
    [$karim, $karimP] = PeopleFixtures::patient('Karim Ali');
    [$salma, $salmaP] = PeopleFixtures::patient('Salma Ali');
    [$rafiq, $rafiqP] = PeopleFixtures::patient('Rafiq Ali');
    $group = PeopleFixtures::group($karimP);
    $salmaRow = PeopleFixtures::adult($group, $salmaP, manages: false);
    PeopleFixtures::adult($group, $rafiqP);
    $tuni = PeopleFixtures::dependant($group, 'Tuni');

    return ['group' => $group->refresh()] + compact('karim', 'karimP', 'salma', 'salmaP', 'rafiq', 'rafiqP', 'tuni', 'salmaRow');
}

/** The set version of a person's sharing, as decision 8 names it: the ids of every grant row not revoked. */
function shaVersion(Person $person): string
{
    return ETag::ofSet('person_sharing', AccessGrant::query()->where('person_id', $person->id)->whereNull('revoked_at')->pluck('id')->all());
}

/** @return array<string, list<string>> grantee user id => the live family-share scopes, sorted */
function shaLive(Person $person): array
{
    $live = [];
    foreach (AccessGrant::query()->where('person_id', $person->id)->where('source', 'family_share')->whereNull('revoked_at')->orderBy('scope')->get() as $grant) {
        $live[$grant->grantee_id][] = $grant->scope;
    }

    return $live;
}

/** The page's save. @param array<string, list<string>> $grants */
function shaSave(Person $person, array $grants, ?string $version = null): TestResponse
{
    return PeopleFixtures::form('put', "/app/people/{$person->id}/sharing", ['grants' => $grants, 'version' => $version ?? shaVersion($person)], "/app/people/{$person->id}/sharing");
}

/** The app's save. @param array<string, list<string>> $grants */
function shaPut(User $by, Person $person, array $grants, ?string $version = null, bool $stepUp = true): TestResponse
{
    return PeopleFixtures::api('PUT', "/api/v1/profiles/{$person->id}/sharing", ['grants' => $grants], PeopleFixtures::app($by, $stepUp) + ['If-Match' => $version ?? shaVersion($person)]);
}

it('opens the page with exactly the props of the contract: the other adults, what each may see, the caregivers', function (): void {
    $f = shaFamily();
    PeopleFixtures::share($f['karimP'], $f['salma'], ['bookings', 'profile']);
    $caregiver = ActingFor::asCaregiver($f['karimP'], ['payments', 'bookings']);
    DB::table('persons')->where('user_id', $caregiver->id)->update(['display_name' => 'Nasrin']);
    $link = CaregiverLink::query()->where('person_id', $f['karimP']->id)->sole();
    PeopleFixtures::web($f['karim']);

    [$component, $props] = PeopleFixtures::page("/app/people/{$f['karimP']->id}/sharing");

    expect($component)->toBe('patient/account/sharing')
        ->and(AccountsPagesContract::mismatches($component, $props))->toBe([])
        ->and($props['person'])->toBe(['personId' => $f['karimP']->id, 'name' => 'Karim Ali'])
        ->and($props['grantees'])->toBe([
            ['userId' => $f['rafiq']->id, 'name' => 'Rafiq Ali', 'notInUse' => false, 'scopes' => []],
            ['userId' => $f['salma']->id, 'name' => 'Salma Ali', 'notInUse' => false, 'scopes' => ['profile', 'bookings']],
        ])
        ->and($props['caregivers'])->toBe([
            ['linkId' => $link->id, 'name' => 'Nasrin', 'notInUse' => false, 'scopes' => ['bookings', 'payments'], 'validUntil' => null, 'url' => "/app/caregiver-links/{$link->id}"],
        ])
        ->and($props['hidden'])->toBe([])
        ->and($props['version'])->toBe(shaVersion($f['karimP']))
        ->and($props['actions'])->toBe(['save' => "/app/people/{$f['karimP']->id}/sharing", 'back' => '/app/account']);
});

it('offers for a dependant only the adults who do not manage them: a manager sees everything already', function (): void {
    $f = shaFamily();
    PeopleFixtures::web($f['karim']);

    [$component, $props] = PeopleFixtures::page("/app/people/{$f['tuni']->id}/sharing");

    expect(AccountsPagesContract::mismatches($component, $props))->toBe([])
        ->and(array_column($props['grantees'], 'name'))->toBe(['Salma Ali'])
        ->and($props['actions']['back'])->toBe("/app/people/{$f['tuni']->id}");
});

it('gives the app the same answer with its ETag', function (): void {
    $f = shaFamily();
    PeopleFixtures::share($f['tuni'], $f['salma'], ['consults']);

    $answer = PeopleFixtures::api('GET', "/api/v1/profiles/{$f['tuni']->id}/sharing", headers: PeopleFixtures::app($f['rafiq']))->assertOk();

    $answer->assertHeader('ETag', shaVersion($f['tuni']));
    expect($answer->headers->get('Cache-Control'))->toContain('no-store');
    expect($answer->json())->toBe([
        'person_id' => $f['tuni']->id,
        'grantees' => [['user_id' => $f['salma']->id, 'name' => 'Salma Ali', 'in_use' => true, 'scopes' => ['consults']]],
        'caregivers' => [],
        'hidden' => [],
    ]);
});

it('saves a full replacement as a diff: a scope gone is revoked, a new one is a new row, one that stays is not touched', function (): void {
    $f = shaFamily();
    PeopleFixtures::share($f['karimP'], $f['salma'], ['profile', 'bookings']);
    PeopleFixtures::share($f['karimP'], $f['rafiq'], ['payments']);
    $kept = AccessGrant::query()->where('person_id', $f['karimP']->id)->where('scope', 'profile')->sole();
    PeopleFixtures::web($f['karim'], stepUp: true);

    shaSave($f['karimP'], [$f['salma']->id => ['prescriptions', 'profile'], $f['rafiq']->id => []])
        ->assertStatus(303)->assertRedirect("/app/people/{$f['karimP']->id}/sharing")->assertSessionHasNoErrors();

    $rows = AccessGrant::query()->where('person_id', $f['karimP']->id)->get();
    $new = $rows->firstWhere('scope', 'prescriptions');
    expect(shaLive($f['karimP']))->toBe([$f['salma']->id => ['prescriptions', 'profile']])
        ->and($rows)->toHaveCount(4)
        ->and($kept->refresh()->getAttributes())->toBe($rows->firstWhere('scope', 'profile')->getAttributes())
        ->and($kept->revoked_at)->toBeNull()
        ->and($new->only(['source', 'grantee_type', 'granted_by', 'valid_until']))->toBe(['source' => 'family_share', 'grantee_type' => 'user', 'granted_by' => $f['karim']->id, 'valid_until' => null]);

    $audit = AccessFixtures::audits('sharing.changed');
    expect($audit)->toHaveCount(1)
        ->and($audit[0]->subject_id)->toBe($f['karimP']->id)
        ->and($audit[0]->actor_user_id)->toBe($f['karim']->id)
        ->and($audit[0]->actor_role)->toBe('PAT')
        ->and($audit[0]->acting_for_person_id)->toBeNull()
        ->and(json_decode((string) $audit[0]->after, true))->toBe(['granted_count' => 1, 'revoked_count' => 2])
        ->and(AccessFixtures::audits('access_grant.granted'))->toHaveCount(1)
        ->and(AccessFixtures::audits('access_grant.revoked'))->toHaveCount(2);
});

it('ends the share of an adult the save does not name', function (): void {
    $f = shaFamily();
    PeopleFixtures::share($f['karimP'], $f['salma'], ['profile']);
    PeopleFixtures::share($f['karimP'], $f['rafiq'], ['profile']);
    PeopleFixtures::web($f['karim']);

    shaSave($f['karimP'], [$f['rafiq']->id => ['profile']])->assertSessionHasNoErrors();
    expect(shaLive($f['karimP']))->toBe([$f['rafiq']->id => ['profile']]);

    shaSave($f['karimP'], [])->assertSessionHasNoErrors();
    expect(shaLive($f['karimP']))->toBe([]);
});

it('writes nothing and no audit row when nothing changed', function (): void {
    $f = shaFamily();
    PeopleFixtures::share($f['karimP'], $f['salma'], ['profile']);
    PeopleFixtures::web($f['karim']);
    $before = [DB::table('access_grants')->orderBy('id')->get()->toJson(), DB::table('audit_logs')->count()];

    shaSave($f['karimP'], [$f['salma']->id => ['profile', 'profile']])->assertStatus(303)->assertSessionHasNoErrors();

    expect([DB::table('access_grants')->orderBy('id')->get()->toJson(), DB::table('audit_logs')->count()])->toBe($before);
});

it('writes who was acted for when a family manager shares a dependant', function (): void {
    $f = shaFamily();

    shaPut($f['rafiq'], $f['tuni'], [$f['salma']->id => ['profile', 'consults']])->assertOk()
        ->assertJsonPath('grantees.0.scopes', ['profile', 'consults'])
        ->assertHeader('ETag', shaVersion($f['tuni']));

    $audit = AccessFixtures::audits('sharing.changed');
    expect($audit)->toHaveCount(1)->and($audit[0]->actor_role)->toBe('FAD')
        ->and(array_unique(DB::table('audit_logs')->where('actor_user_id', $f['rafiq']->id)->where('action', '~', '^(sharing|access_grant)')->pluck('acting_for_person_id')->all()))->toBe([$f['tuni']->id])
        ->and(app(PersonAccess::class)->basis($f['salma'], $f['tuni']->id, Scope::Consults))->toBe(PersonBasis::Shared);
});

it('asks a step-up and no cool-off to share more, on the page and in the app', function (): void {
    $f = shaFamily();
    $more = [$f['salma']->id => ['profile']];
    PeopleFixtures::web($f['karim']);
    shaSave($f['karimP'], $more)->assertStatus(303)->assertSessionHas(AuthProblem::FLASH.'.code', 'step_up_required');
    shaPut($f['karim'], $f['karimP'], $more, stepUp: false)->assertForbidden()->assertJsonPath('code', 'step_up_required');
    expect(shaLive($f['karimP']))->toBe([]);

    $f['karim']->forceFill(['pin_reset_at' => CarbonImmutable::now()->subHour()])->save();
    PeopleFixtures::web($f['karim'], stepUp: true);
    shaSave($f['karimP'], $more)->assertStatus(303)->assertSessionHas(AuthProblem::FLASH.'.code', 'cooloff_active');
    shaPut($f['karim'], $f['karimP'], $more)->assertStatus(409)->assertJsonPath('code', 'cooloff_active');
    expect(shaLive($f['karimP']))->toBe([])->and(AccessFixtures::audits('sharing.changed'))->toBe([]);
});

it('takes a share away with neither a step-up nor the end of the cool-off', function (string $side): void {
    $f = shaFamily();
    PeopleFixtures::share($f['karimP'], $f['salma'], ['profile', 'payments']);
    $f['karim']->forceFill(['pin_reset_at' => CarbonImmutable::now()->subHour()])->save();
    PeopleFixtures::web($f['karim']);

    $less = [$f['salma']->id => ['profile']];
    $side === 'web'
        ? shaSave($f['karimP'], $less)->assertStatus(303)->assertSessionHasNoErrors()->assertSessionMissing(AuthProblem::FLASH)
        : shaPut($f['karim'], $f['karimP'], $less, stepUp: false)->assertOk();

    expect(shaLive($f['karimP']))->toBe([$f['salma']->id => ['profile']])
        ->and(app(PersonAccess::class)->basis($f['salma'], $f['karimP']->id, Scope::Payments))->toBeNull();
})->with(['web', 'app']);

it('shares only with an adult of a common family whose account is active, and says the same to every other id', function (string $who): void {
    $f = shaFamily();
    [$stranger, $strangerP] = PeopleFixtures::patient('Stranger');
    PeopleFixtures::group($strangerP);
    [$person, $id] = match ($who) {
        'a stranger' => [$f['karimP'], $stranger->id],
        'nobody' => [$f['karimP'], strtolower((string) Str::uuid7())],
        'oneself' => [$f['karimP'], $f['karim']->id],
        'a dependant' => [$f['karimP'], $f['tuni']->id],
        'a person id' => [$f['karimP'], $f['salmaP']->id],
        'a manager of the dependant' => [$f['tuni'], $f['rafiq']->id],
        'an adult who left', 'an adult whose profile was removed' => [$f['karimP'], $f['salma']->id],
        'a locked account', 'a closed account' => [$f['karimP'], $f['salma']->id],
        'a caregiver' => [$f['karimP'], ActingFor::asCaregiver($f['karimP'], ['bookings'])->id],
    };
    if ($who === 'an adult who left') {
        $f['salmaRow']->forceFill(['left_at' => CarbonImmutable::now()])->save();
    }
    if ($who === 'an adult whose profile was removed') {
        DB::table('persons')->where('id', $f['salmaP']->id)->update(['deleted_at' => CarbonImmutable::now()]);
    }
    if (in_array($who, ['a locked account', 'a closed account'], true)) {
        shaOff($f['salma'], $who === 'a locked account' ? 'locked' : 'closed');
    }
    $grants = AccessGrant::query()->count();

    $answer = shaPut($f['karim'], $person, [$id => ['profile']])->assertStatus(422)->assertJsonPath('code', 'scope_not_offered');
    PeopleFixtures::web($f['karim'], stepUp: true);
    $web = shaSave($person, [$id => ['profile']])->assertStatus(303);

    expect(array_keys($answer->json('errors')))->toBe(['grants'])
        ->and(array_keys(PeopleFixtures::errors($web)))->toBe(['grants'])
        ->and(AccessGrant::query()->count())->toBe($grants);
})->with(['a stranger', 'nobody', 'oneself', 'a dependant', 'a person id', 'a manager of the dependant', 'an adult who left', 'an adult whose profile was removed', 'a locked account', 'a closed account', 'a caregiver']);

it('refuses a wrong form on its field', function (mixed $grants): void {
    $f = shaFamily();
    $grants = $grants instanceof Closure ? $grants($f['salma']->id) : $grants;

    $answer = PeopleFixtures::api('PUT', "/api/v1/profiles/{$f['karimP']->id}/sharing", $grants === null ? [] : ['grants' => $grants],
        PeopleFixtures::app($f['karim'], stepUp: true) + ['If-Match' => shaVersion($f['karimP'])])->assertStatus(422);

    expect(array_keys($answer->json('errors')))->toBe(['grants'])->and(shaLive($f['karimP']))->toBe([]);
})->with([
    'no grants' => [null],
    'words' => ['everything'],
    'a key that is no id' => [['salma' => ['profile']]],
    'a list' => [[['profile']]],
    'scopes that are no list' => [fn () => fn (string $id): array => [$id => 'profile']],
    'act_for' => [fn () => fn (string $id): array => [$id => ['profile', 'act_for']]],
    'manage' => [fn () => fn (string $id): array => [$id => ['manage']]],
    'recordings' => [fn () => fn (string $id): array => [$id => ['recordings']]],
    'one vault item' => [fn () => fn (string $id): array => [$id => ['vault_item']]],
    'a scope that is no word' => [fn () => fn (string $id): array => [$id => [['profile']]]],
]);

/**
 * The account of $user is off for now: locked by staff or by the freeze link, or switched off by an accepted deletion
 * (decision 33); `active` ends either. A patient login is closed only together with its request (the commit check of
 * 003090), so the state comes from DeletionFixtures (review RW8F0, M1; the lead confirmed that this helper was wrong).
 */
function shaOff(User $user, string $status): void
{
    $person = Person::query()->where('user_id', $user->id)->first();
    if ($status === 'closed' && $person !== null) {
        DeletionFixtures::off($person, $user);

        return;
    }
    if ($person !== null) {
        DataRightsRequest::query()->where('person_id', $person->id)->where('status', 'switched_off')->update(['status' => 'cancelled']);
    }
    DB::table('users')->where('id', $user->id)->update(['status' => $status, 'closed_at' => $status === 'closed' ? CarbonImmutable::now() : null]);
}

it('lists an adult whose account is off for now while they hold a share: a save can keep it, take from others and end it', function (string $status, string $side): void {
    $f = shaFamily();
    PeopleFixtures::share($f['karimP'], $f['salma'], ['prescriptions']);
    PeopleFixtures::share($f['karimP'], $f['rafiq'], ['profile', 'payments']);
    shaOff($f['salma'], $status);
    PeopleFixtures::web($f['karim']);
    $app = PeopleFixtures::app($f['karim']);
    $url = "/api/v1/profiles/{$f['karimP']->id}/sharing";
    $save = fn (array $grants) => $side === 'web'
        ? shaSave($f['karimP'], $grants)->assertStatus(303)->assertSessionHasNoErrors()
        : PeopleFixtures::api('PUT', $url, ['grants' => $grants], $app + ['If-Match' => shaVersion($f['karimP'])])->assertOk();

    if ($side === 'web') {
        [$component, $props] = PeopleFixtures::page("/app/people/{$f['karimP']->id}/sharing");
        expect(AccountsPagesContract::mismatches($component, $props))->toBe([])
            ->and($props['grantees'])->toBe([
                ['userId' => $f['rafiq']->id, 'name' => 'Rafiq Ali', 'notInUse' => false, 'scopes' => ['profile', 'payments']],
                ['userId' => $f['salma']->id, 'name' => 'Salma Ali', 'notInUse' => $status === 'closed', 'scopes' => ['prescriptions']],
            ]);
    } else {
        expect(PeopleFixtures::api('GET', $url, headers: $app)->assertOk()->json('grantees'))->toBe([
            ['user_id' => $f['rafiq']->id, 'name' => 'Rafiq Ali', 'in_use' => true, 'scopes' => ['profile', 'payments']],
            ['user_id' => $f['salma']->id, 'name' => 'Salma Ali', 'in_use' => $status !== 'closed', 'scopes' => ['prescriptions']],
        ]);
    }

    // What the page shows is what is sent back; only Rafiq loses something, so no step-up.
    $save([$f['salma']->id => ['prescriptions'], $f['rafiq']->id => ['profile']]);
    expect(shaLive($f['karimP']))->toBe([$f['salma']->id => ['prescriptions'], $f['rafiq']->id => ['profile']]);

    shaOff($f['salma'], 'active');
    app()->forgetScopedInstances();
    expect(app(PersonAccess::class)->basis($f['salma']->refresh(), $f['karimP']->id, Scope::Prescriptions))->toBe(PersonBasis::Shared);

    shaOff($f['salma'], $status);
    $save([$f['rafiq']->id => ['profile']]);
    expect(shaLive($f['karimP']))->toBe([$f['rafiq']->id => ['profile']]);
})->with(['locked', 'closed'])->with(['web', 'app']);

it('gives an adult whose account is off for now nothing more than they hold, and does not offer one who holds nothing', function (string $status): void {
    $f = shaFamily();
    PeopleFixtures::share($f['karimP'], $f['salma'], ['prescriptions']);
    shaOff($f['salma'], $status);
    shaOff($f['rafiq'], $status);

    shaPut($f['karim'], $f['karimP'], [$f['salma']->id => ['prescriptions', 'payments']])->assertStatus(422)->assertJsonPath('code', 'scope_not_offered');
    PeopleFixtures::web($f['karim']);
    [, $props] = PeopleFixtures::page("/app/people/{$f['karimP']->id}/sharing");

    expect(shaLive($f['karimP']))->toBe([$f['salma']->id => ['prescriptions']])
        ->and(array_column($props['grantees'], 'name'))->toBe(['Salma Ali']);
})->with(['locked', 'closed']);

it('leaves the grants of a caregiver link and of a doctor alone', function (): void {
    $f = shaFamily();
    PeopleFixtures::share($f['karimP'], $f['salma'], ['profile']);
    ActingFor::asCaregiver($f['karimP'], ['bookings']);
    AccessGrant::factory()->doctorShare()->create(['person_id' => $f['karimP']->id, 'grantee_id' => Doctor::factory()->create()->id]);
    PeopleFixtures::web($f['karim']);

    shaSave($f['karimP'], [])->assertSessionHasNoErrors();

    expect(AccessGrant::query()->where('person_id', $f['karimP']->id)->whereNull('revoked_at')->orderBy('source')->orderBy('scope')->pluck('scope', 'source')->keys()->all())
        ->toBe(['caregiver_link', 'doctor_share'])
        ->and(shaLive($f['karimP']))->toBe([]);
});

it('opens a scope again whose row has passed its end date', function (): void {
    $f = shaFamily();
    app(GrantAccess::class)->handle($f['karim'], $f['karimP']->id, 'family_share', 'user', $f['salma']->id, Scope::Payments, validUntil: CarbonImmutable::now()->addDay());
    $this->clock->advance('2 days');
    PeopleFixtures::web($f['karim'], stepUp: true);
    [, $props] = PeopleFixtures::page("/app/people/{$f['karimP']->id}/sharing");
    expect(collect($props['grantees'])->firstWhere('userId', $f['salma']->id)['scopes'])->toBe([]);

    shaSave($f['karimP'], [$f['salma']->id => ['payments']])->assertSessionHasNoErrors();

    expect(app(PersonAccess::class)->basis($f['salma'], $f['karimP']->id, Scope::Payments))->toBe(PersonBasis::Shared)
        ->and(AccessGrant::query()->where('person_id', $f['karimP']->id)->whereNull('revoked_at')->count())->toBe(1);
});

it('needs If-Match in the app: none 428, an old one 412, the current one passes with the new ETag', function (): void {
    $f = shaFamily();
    PeopleFixtures::share($f['karimP'], $f['salma'], ['profile', 'payments']);
    $url = "/api/v1/profiles/{$f['karimP']->id}/sharing";
    $headers = PeopleFixtures::app($f['karim'], stepUp: true);
    $old = shaVersion($f['karimP']);
    $form = ['grants' => [$f['salma']->id => ['profile', 'payments', 'bookings']]];

    PeopleFixtures::api('PUT', $url, $form + ['version' => $old], $headers)->assertStatus(428)->assertJsonPath('code', 'precondition_required');
    app(RevokeAccess::class)->handle($f['karim'], AccessGrant::query()->where('person_id', $f['karimP']->id)->where('scope', 'payments')->sole());
    PeopleFixtures::api('PUT', $url, $form, $headers + ['If-Match' => $old])->assertStatus(412)->assertJsonPath('code', 'stale_write');
    expect(shaLive($f['karimP']))->toBe([$f['salma']->id => ['profile']]);

    $answer = PeopleFixtures::api('PUT', $url, $form, $headers + ['If-Match' => shaVersion($f['karimP'])])->assertOk();
    expect($answer->headers->get('ETag'))->toBe(shaVersion($f['karimP']))->not->toBe($old)
        ->and(shaLive($f['karimP']))->toBe([$f['salma']->id => ['bookings', 'payments', 'profile']]);
});

it('refuses a stale save of the page and sends the browser back to it', function (?string $version): void {
    $f = shaFamily();
    PeopleFixtures::share($f['karimP'], $f['salma'], ['profile']);
    PeopleFixtures::web($f['karim'], stepUp: true);
    $page = "/app/people/{$f['karimP']->id}/sharing";

    $stale = PeopleFixtures::form('put', $page, ['grants' => []] + ($version === null ? [] : ['version' => $version]), $page);

    $stale->assertStatus(409)->assertHeader('X-Inertia-Redirect', url($page));
    expect(array_keys(PeopleFixtures::errors($stale)))->toBe(['stale_write'])->and(shaLive($f['karimP']))->toBe([$f['salma']->id => ['profile']]);
})->with(['no version' => [null], 'the version of an empty set' => [fn () => ETag::ofSet('person_sharing', [])], 'a star' => ['*']]);

it('moves the version with every grant of the person, a caregiver\'s too, so a page never hides a change', function (): void {
    $f = shaFamily();
    $before = shaVersion($f['karimP']);
    ActingFor::asCaregiver($f['karimP'], ['bookings']);
    PeopleFixtures::web($f['karim'], stepUp: true);

    shaSave($f['karimP'], [$f['salma']->id => ['profile']], $before)->assertStatus(409);
    expect(shaLive($f['karimP']))->toBe([]);
});

it('answers 404 to everyone who does not manage the person, and changes nothing', function (string $who, string $side): void {
    $f = shaFamily();
    PeopleFixtures::share($f['tuni'], $f['salma'], ['profile', 'bookings', 'consults', 'prescriptions', 'vault_all', 'payments']);
    $caller = match ($who) {
        'a stranger' => PeopleFixtures::patient('Stranger')[0],
        'an adult they share with' => $f['salma'],
        'a caregiver with every scope' => ActingFor::asCaregiver($f['tuni'], ['bookings', 'consults', 'consult_on_behalf', 'prescriptions', 'vault_all', 'payments', 'act_for']),
        'a caregiver' => ActingFor::asCaregiver($f['tuni'], []),
        'a manager without the permission' => $f['rafiq'],
    };
    if ($who === 'a manager without the permission') {
        DB::table('user_roles')->where('user_id', $caller->id)->whereIn('role_id', DB::table('roles')->select('id')->where('code', 'FAD'))->update(['revoked_at' => CarbonImmutable::now()]);
    }
    $before = DB::table('access_grants')->orderBy('id')->get()->toJson();
    $version = shaVersion($f['tuni']);

    if ($side === 'web') {
        PeopleFixtures::web($caller, stepUp: true);
        PeopleFixtures::visit("/app/people/{$f['tuni']->id}/sharing")->assertNotFound();
        shaSave($f['tuni'], [$caller->id => ['profile', 'payments']], $version)->assertNotFound();
    } else {
        PeopleFixtures::api('GET', "/api/v1/profiles/{$f['tuni']->id}/sharing", headers: PeopleFixtures::app($caller))->assertNotFound();
        shaPut($caller, $f['tuni'], [$caller->id => ['profile', 'payments']], $version)->assertNotFound();
    }

    expect(DB::table('access_grants')->orderBy('id')->get()->toJson())->toBe($before);
})->with(['a stranger', 'an adult they share with', 'a caregiver with every scope', 'a caregiver', 'a manager without the permission'])->with(['web', 'app']);

it('lets no other account kind and no guest in', function (string $role): void {
    $f = shaFamily();
    $url = "/app/people/{$f['karimP']->id}/sharing";
    if ($role === 'guest') {
        $this->get($url)->assertRedirect('/app/sign-in');
        PeopleFixtures::api('GET', "/api/v1/profiles/{$f['karimP']->id}/sharing")->assertUnauthorized();

        return;
    }
    $caller = FactorsFixtures::user([$role]);
    PeopleFixtures::web($caller, stepUp: true);
    expect(PeopleFixtures::visit($url)->getStatusCode())->toBeIn([302, 303, 403, 404])
        ->and(shaSave($f['karimP'], [$f['salma']->id => ['profile']])->getStatusCode())->toBeIn([302, 303, 403, 404]);
    $headers = ['Authorization' => 'Bearer '.FlowsFixtures::bareToken($caller, ['app:patient'])];
    PeopleFixtures::api('GET', "/api/v1/profiles/{$f['karimP']->id}/sharing", headers: $headers)->assertStatus(403);
    PeopleFixtures::api('PUT', "/api/v1/profiles/{$f['karimP']->id}/sharing", ['grants' => [$f['salma']->id => ['profile']]], $headers + ['If-Match' => shaVersion($f['karimP'])])->assertStatus(403);
    expect(shaLive($f['karimP']))->toBe([]);
})->with(['guest', 'OPS', 'ADM', 'DOC']);

it('gives nothing at once to an adult who left, was removed, is locked, closed or erased', function (string $what): void {
    $f = shaFamily();
    PeopleFixtures::share($f['karimP'], $f['salma'], ['profile', 'prescriptions']);
    $url = "/app/people/{$f['karimP']->id}";
    $app = PeopleFixtures::app($f['salma']);
    PeopleFixtures::api('GET', "/api/v1/profiles/{$f['karimP']->id}", headers: $app)->assertOk();
    PeopleFixtures::web($f['salma']);
    PeopleFixtures::visit($url)->assertOk();
    $session = session()->all();

    match ($what) {
        'left' => DB::table('family_members')->where('id', $f['salmaRow']->id)->update(['left_at' => CarbonImmutable::now()]),
        'removed by the holder' => app(RemoveFamilyAdult::class)->handle($f['karim'], $f['group']->id, $f['salmaRow']->id),
        'locked' => app(LockAccount::class)->handle(AccessFixtures::actor(['ADM']), $f['salma']->id, 'Reported stolen phone'),
        'locked by the row alone' => DB::table('users')->where('id', $f['salma']->id)->update(['status' => 'locked']),
        'closed' => shaOff($f['salma'], 'closed'),
        'the profile was removed' => DB::table('persons')->where('id', $f['salmaP']->id)->update(['deleted_at' => CarbonImmutable::now()]),
        'erased' => DB::table('persons')->where('id', $f['salmaP']->id)->update(['erased_at' => CarbonImmutable::now()]),
    };

    app()->forgetScopedInstances();
    foreach ([Scope::Profile, Scope::Prescriptions] as $scope) {
        expect(app(PersonAccess::class)->basis($f['salma']->refresh(), $f['karimP']->id, $scope))->toBeNull();
    }
    app('auth')->forgetGuards();
    test()->actingAs($f['salma'])->withSession($session);
    expect(PeopleFixtures::visit($url)->getStatusCode())->toBeIn([302, 303, 401, 404])
        ->and(PeopleFixtures::api('GET', "/api/v1/profiles/{$f['karimP']->id}", headers: $app)->getStatusCode())->toBeIn([401, 403, 404, 423]);
})->with(['left', 'removed by the holder', 'locked', 'locked by the row alone', 'closed', 'the profile was removed', 'erased']);

it('answers no basis for a viewer whose account is locked or closed, also to a job that has no request; only the own record of a locked one stays', function (string $basis, string $status): void {
    $f = shaFamily();
    [$viewer, $personId, $scope] = match ($basis) {
        'share' => [$f['salma'], $f['karimP']->id, Scope::Prescriptions],
        'manager' => [$f['rafiq'], $f['tuni']->id, Scope::Manage],
        'manager of a removed dependant' => [$f['rafiq'], $f['tuni']->id, Scope::RemovedRecord],
        'caregiver' => [ActingFor::asCaregiver($f['karimP'], ['prescriptions']), $f['karimP']->id, Scope::Prescriptions],
        'share with a doctor' => [User::query()->findOrFail(($doctor = Doctor::factory()->create())->user_id), $f['karimP']->id, Scope::VaultAll],
        'own' => [$f['karim'], $f['karimP']->id, Scope::Manage],
    };
    if ($basis === 'share') {
        PeopleFixtures::share($f['karimP'], $f['salma'], ['prescriptions']);
    }
    if ($basis === 'share with a doctor') {
        AccessGrant::factory()->doctorShare()->create(['person_id' => $f['karimP']->id, 'grantee_id' => $doctor->id]);
    }
    if ($basis === 'manager of a removed dependant') {
        DB::table('persons')->where('id', $personId)->update(['deleted_at' => CarbonImmutable::now()]);
        DB::table('family_members')->where('person_id', $personId)->update(['left_at' => CarbonImmutable::now()]);
    }
    $answer = function () use ($viewer, $personId, $scope): ?PersonBasis {
        app()->forgetScopedInstances();

        return app(PersonAccess::class)->basis($viewer->refresh(), $personId, $scope);
    };
    $before = $answer();
    expect($before)->not->toBeNull();

    shaOff($viewer, $status);

    // Switched off, the record is open to nobody, its owner included (decision 51).
    expect($answer())->toBe($basis === 'own' && $status === 'locked' ? $before : null);
})->with(['share', 'manager', 'manager of a removed dependant', 'caregiver', 'share with a doctor', 'own'])->with(['locked', 'closed']);

it('does not bring an old share back when an adult joins again', function (): void {
    $f = shaFamily();
    PeopleFixtures::share($f['karimP'], $f['salma'], ['profile']);
    app(RemoveFamilyAdult::class)->handle($f['karim'], $f['group']->id, $f['salmaRow']->id);
    PeopleFixtures::adult($f['group'], $f['salmaP'], manages: false);
    app()->forgetScopedInstances();

    expect(app(PersonAccess::class)->basis($f['salma'], $f['karimP']->id, Scope::Profile))->toBeNull()
        ->and(shaLive($f['karimP']))->toBe([]);
});

it('reads the page in the same number of queries for one adult, caregiver and hidden item or five (no N+1)', function (): void {
    $f = shaFamily();
    PeopleFixtures::share($f['karimP'], $f['salma'], ['profile']);
    ActingFor::asCaregiver($f['karimP'], ['bookings']);
    PrivacyRule::factory()->create(['person_id' => $f['karimP']->id, 'item_type' => 'consult', 'hidden_from_user_id' => $f['salma']->id]);
    PeopleFixtures::web($f['karim']);
    $url = "/app/people/{$f['karimP']->id}/sharing";
    $count = function () use ($url): int {
        PeopleFixtures::visit($url)->assertOk();
        DB::enableQueryLog();
        DB::flushQueryLog();
        PeopleFixtures::visit($url)->assertOk();

        return count(DB::getQueryLog());
    };
    $few = $count();
    foreach (range(1, 4) as $i) {
        [$adult, $person] = PeopleFixtures::patient("Adult {$i}");
        PeopleFixtures::adult($f['group'], $person, manages: false);
        PeopleFixtures::share($f['karimP'], $adult, ['profile', 'bookings']);
        ActingFor::asCaregiver($f['karimP'], ['bookings']);
        PrivacyRule::factory()->create(['person_id' => $f['karimP']->id, 'item_type' => 'consult', 'hidden_from_user_id' => $adult->id]);
    }

    expect($count())->toBe($few);
});
