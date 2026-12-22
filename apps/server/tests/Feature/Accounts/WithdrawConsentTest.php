<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Actions\Consent\WithdrawConsent;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Support\AuthProblem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\ActingFor;
use Tests\Support\ConsentFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;

/*
 * plan-WP-08 decision 24 (spec/03 9.3, FL-60): withdrawing the two sign-up ticks. Tick 2 (optional) is one tap, any
 * time, and stops offers at once. Tick 1 (required) asks to close and delete the account: a fresh step-up, never during
 * the cool-off, and ONE transaction that writes the withdrawal, sets the re-consent flag of the own login and opens the
 * deletion request. That last step is a contract (`DeletionOnWithdrawal`), filled by the data-rights Action at step 4:
 * these tests stop at it. Accepting tick 1 again cancels that request through the same contract.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->deletions = ConsentFixtures::deletions();
});

/** The whole-text consent of a person on a key, as the database reads it now: 'given', 'withdrawn' or null. */
function wdcState(Person|string $person, string $key): ?string
{
    return DB::table('consent_current')->where('person_id', $person instanceof Person ? $person->id : $person)
        ->where('key', $key)->whereNull('purpose')->value('action');
}

/** A holder with a dependant who has both sign-up consents, given by the holder. @return array{0: User, 1: Person, 2: Person} */
function wdcFamily(): array
{
    [$holder, $own] = PeopleFixtures::patient();
    $child = PeopleFixtures::dependant(PeopleFixtures::group($own));
    FlowsFixtures::consent($holder, $child->id);

    return [$holder->refresh(), $own, $child];
}

/** How many consent rows these people have (other accounts of a test bring their own sign-up rows). */
function wdcRows(Person ...$people): int
{
    return DB::table('consent_records')->whereIn('person_id', array_map(fn (Person $person): string => $person->id, $people))->count();
}

it('withdraws the optional tick in one tap: no step-up, offers stop at once, nothing else changes', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::web($user);
    $before = DB::table('consent_records')->count();
    expect(app(ConsentStatus::class)->allows($person->id, 'offers'))->toBeTrue();

    PeopleFixtures::form('post', "/app/people/{$person->id}/consents/signup_optional/withdraw")->assertStatus(303)->assertSessionHasNoErrors();

    $row = ConsentFixtures::last($person->id);
    expect(DB::table('consent_records')->count())->toBe($before + 1)
        ->and([$row->key, $row->action, $row->purpose, $row->method, $row->context, $row->given_by_user_id])
        ->toBe(['signup_optional', 'withdrawn', null, 'in_app_tick', 'settings', $user->id])
        ->and(app(ConsentStatus::class)->allows($person->id, 'offers'))->toBeFalse()
        ->and(wdcState($person, 'signup_required'))->toBe('given')
        ->and($user->refresh()->consent_check_due)->toBeFalse()
        ->and(app(ConsentStatus::class)->isCurrent($user))->toBeTrue()
        ->and(AccessFixtures::audits('consent.withdrawn'))->toHaveCount(1);
    $this->deletions->shouldNotHaveReceived('open');

    // Withdrawn already: a second tap writes no second row.
    $this->clock->advance('1 minute');
    PeopleFixtures::form('post', "/app/people/{$person->id}/consents/signup_optional/withdraw")->assertStatus(303)->assertSessionHasNoErrors();
    expect(DB::table('consent_records')->count())->toBe($before + 1);
});

it('asks a fresh step-up for the required tick, and refuses it during the cool-off after a PIN reset', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $url = "/app/people/{$person->id}/consents/signup_required/withdraw";
    $before = DB::table('consent_records')->count();

    PeopleFixtures::web($user);
    PeopleFixtures::form('post', $url)->assertStatus(303)->assertSessionHas(AuthProblem::FLASH.'.code', 'step_up_required');

    $user->forceFill(['pin_reset_at' => CarbonImmutable::now()->subHour()])->save();
    PeopleFixtures::web($user->refresh(), stepUp: true);
    PeopleFixtures::form('post', $url)->assertStatus(303)->assertSessionHas(AuthProblem::FLASH.'.code', 'cooloff_active');

    expect(DB::table('consent_records')->count())->toBe($before)
        ->and(wdcState($person, 'signup_required'))->toBe('given')
        ->and($user->refresh()->consent_check_due)->toBeFalse();
    $this->deletions->shouldNotHaveReceived('open');
});

it('withdraws the required tick: the row, the flag of the own login and the deletion request, then the re-consent page', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::web($user, stepUp: true);
    $before = DB::table('consent_records')->count();

    PeopleFixtures::form('post', "/app/people/{$person->id}/consents/signup_required/withdraw")->assertStatus(303)->assertSessionHasNoErrors();

    $row = ConsentFixtures::last($person->id);
    expect(DB::table('consent_records')->count())->toBe($before + 1)
        ->and([$row->key, $row->action, $row->purpose, $row->context, $row->given_by_user_id])->toBe(['signup_required', 'withdrawn', null, 'settings', $user->id])
        ->and($user->refresh()->consent_check_due)->toBeTrue()
        ->and(app(ConsentStatus::class)->isCurrent($user))->toBeFalse();
    $this->deletions->shouldHaveReceived('open')->once()->withArgs(fn (User $actor, string $personId): bool => $actor->id === $user->id && $personId === $person->id);

    // The gate of WP-07 now stops the person on the next page.
    app('auth')->forgetGuards();
    PeopleFixtures::visit('/app/account')->assertRedirect('/app/consent/renew');
});

it('writes nothing when the deletion request cannot be opened: one transaction', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::web($user, stepUp: true);
    $before = DB::table('consent_records')->count();
    $this->deletions->shouldReceive('open')->andThrow(new RuntimeException('the request could not be opened'));

    expect(fn () => app(WithdrawConsent::class)->handle($user, $person->id, 'signup_required'))->toThrow(RuntimeException::class)
        ->and(DB::table('consent_records')->count())->toBe($before)
        ->and(wdcState($person, 'signup_required'))->toBe('given')
        ->and($user->refresh()->consent_check_due)->toBeFalse()
        ->and(AccessFixtures::audits('consent.withdrawn'))->toBe([]);
});

it('cancels the deletion request of a withdrawal when the required tick is accepted again, and clears the flag', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::web($user, stepUp: true);
    PeopleFixtures::form('post', "/app/people/{$person->id}/consents/signup_required/withdraw")->assertStatus(303)->assertSessionHasNoErrors();
    $this->deletions->shouldNotHaveReceived('cancel');
    $this->clock->advance('1 minute');

    app('auth')->forgetGuards();
    PeopleFixtures::form('post', '/app/consent/renew', ['ticks' => ['signup_required' => true], 'versions' => AccountsFlowsFixtures::versions()], '/app/consent/renew')
        ->assertRedirect();

    expect(wdcState($person, 'signup_required'))->toBe('given')
        ->and($user->refresh()->consent_check_due)->toBeFalse()
        ->and(ConsentFixtures::last($person->id)->context)->toBe('reconsent');
    $this->deletions->shouldHaveReceived('cancel')->once()->withArgs(fn (User $actor, string $personId): bool => $actor->id === $user->id && $personId === $person->id);
    app('auth')->forgetGuards();
    PeopleFixtures::visit('/app/account')->assertOk();
});

it('lets a family manager withdraw the required tick of a dependant the same way, without a flag on any login', function (): void {
    [$holder, , $child] = wdcFamily();
    $url = "/app/people/{$child->id}/consents/signup_required/withdraw";

    PeopleFixtures::web($holder);
    PeopleFixtures::form('post', $url)->assertStatus(303)->assertSessionHas(AuthProblem::FLASH.'.code', 'step_up_required');
    expect(wdcState($child, 'signup_required'))->toBe('given');

    PeopleFixtures::web($holder, stepUp: true);
    PeopleFixtures::form('post', $url)->assertStatus(303)->assertSessionHasNoErrors();

    $row = ConsentFixtures::last($child->id);
    expect([$row->key, $row->action, $row->given_by_user_id])->toBe(['signup_required', 'withdrawn', $holder->id])
        // A dependant has no login: no flag, and the manager's own consent stays current.
        ->and(DB::table('users')->where('consent_check_due', true)->count())->toBe(0)
        ->and(app(ConsentStatus::class)->isCurrent($holder->refresh()))->toBeTrue();
    $this->deletions->shouldHaveReceived('open')->once()->withArgs(fn (User $actor, string $personId): bool => $actor->id === $holder->id && $personId === $child->id);
    ActingFor::assertAuditedActingFor($child->id, 'consent.withdrawn');

    // The manager's own pages stay open.
    app('auth')->forgetGuards();
    PeopleFixtures::visit('/app/account')->assertOk();
});

it('withdraws the optional tick of a dependant with no step-up', function (): void {
    [$holder, , $child] = wdcFamily();
    PeopleFixtures::web($holder);

    PeopleFixtures::form('post', "/app/people/{$child->id}/consents/signup_optional/withdraw")->assertStatus(303)->assertSessionHasNoErrors();

    expect(wdcState($child, 'signup_optional'))->toBe('withdrawn')
        ->and(ConsentFixtures::last($child->id)->given_by_user_id)->toBe($holder->id);
    $this->deletions->shouldNotHaveReceived('open');
});

it('takes only the two sign-up keys: a text that is ended elsewhere, or no text at all, is refused on its field', function (string $key): void {
    [$holder, , $child] = wdcFamily();
    PeopleFixtures::web($holder, stepUp: true);
    $before = DB::table('consent_records')->count();

    // A link is ended and a family is left by their own Actions (decisions 16 and 22), never from here.
    $answer = PeopleFixtures::form('post', "/app/people/{$child->id}/consents/{$key}/withdraw")->assertStatus(303);

    expect(array_keys(PeopleFixtures::errors($answer)))->toBe(['key'])
        ->and(DB::table('consent_records')->count())->toBe($before);
    $this->deletions->shouldNotHaveReceived('open');
})->with(['caregiver_link', 'family_membership', 'dependant_permission', 'no_such_text']);

it('answers 404 to anyone who does not manage the person (web)', function (): void {
    [$holder, $own, $child] = wdcFamily();
    $before = wdcRows($own, $child);

    // A stranger, and a caregiver with every scope: a caregiver never withdraws (spec/03 M02).
    PeopleFixtures::web(PeopleFixtures::patient('Stranger')[0], stepUp: true);
    PeopleFixtures::form('post', "/app/people/{$own->id}/consents/signup_optional/withdraw")->assertNotFound();
    PeopleFixtures::web(ActingFor::asCaregiver($own, ['bookings', 'consults', 'consult_on_behalf', 'prescriptions', 'act_for']), stepUp: true);
    PeopleFixtures::form('post', "/app/people/{$own->id}/consents/signup_optional/withdraw")->assertNotFound();
    PeopleFixtures::form('post', "/app/people/{$own->id}/consents/signup_required/withdraw")->assertNotFound();

    // A staff account has no place on the patient website.
    AccessFixtures::actor(['OPS']);
    expect(PeopleFixtures::form('post', "/app/people/{$own->id}/consents/signup_optional/withdraw")->getStatusCode())->toBeIn([302, 403, 404]);

    expect(wdcRows($own, $child))->toBe($before);
    $this->deletions->shouldNotHaveReceived('open');
});

it('withdraws by the consent row on the API: own and a dependant, the required tick behind the step-up', function (): void {
    [$holder, $own, $child] = wdcFamily();
    $optional = fn (Person $person): string => (string) DB::table('consent_current')->where('person_id', $person->id)->where('key', 'signup_optional')->value('consent_record_id');
    $required = fn (Person $person): string => (string) DB::table('consent_current')->where('person_id', $person->id)->where('key', 'signup_required')->value('consent_record_id');

    $answer = PeopleFixtures::api('POST', "/api/v1/me/consents/{$optional($own)}/withdraw", [], PeopleFixtures::app($holder))->assertOk();
    expect($answer->json('document_key'))->toBe('signup_optional')
        ->and($answer->json('action'))->toBe('withdrawn')
        ->and($answer->json('id'))->toBe(ConsentFixtures::last($own->id)->id)
        ->and(wdcState($own, 'signup_optional'))->toBe('withdrawn');

    PeopleFixtures::api('POST', "/api/v1/profiles/{$child->id}/consents/{$required($child)}/withdraw", [], PeopleFixtures::app($holder))
        ->assertForbidden()->assertJsonPath('code', 'step_up_required');
    expect(wdcState($child, 'signup_required'))->toBe('given');
    PeopleFixtures::api('POST', "/api/v1/profiles/{$child->id}/consents/{$required($child)}/withdraw", [], PeopleFixtures::app($holder, stepUp: true))->assertOk();
    expect(wdcState($child, 'signup_required'))->toBe('withdrawn');
    $this->deletions->shouldHaveReceived('open')->once();

    PeopleFixtures::api('POST', "/api/v1/me/consents/{$required($own)}/withdraw", [], PeopleFixtures::app($holder, stepUp: true))->assertOk();
    expect(wdcState($own, 'signup_required'))->toBe('withdrawn')->and($holder->refresh()->consent_check_due)->toBeTrue();
});

it('answers 404 on the API for a row of another person, a stranger, a caregiver and a row that is not a sign-up tick', function (): void {
    [$holder, $own, $child] = wdcFamily();
    $row = fn (Person $person, string $key = 'signup_optional'): string => (string) DB::table('consent_current')->where('person_id', $person->id)->where('key', $key)->value('consent_record_id');
    // A consent of another kind: a link is ended by its own route, never from here.
    ConsentRecord::factory()->create([
        'person_id' => $own->id, 'given_by_user_id' => $holder->id, 'consent_document_id' => ConsentFixtures::document('caregiver_link')->id,
        'context' => 'caregiver_link', 'recorded_at' => CarbonImmutable::now()->subMinute(),
    ]);
    $before = wdcRows($own, $child);
    $headers = PeopleFixtures::app($holder, stepUp: true);
    PeopleFixtures::api('POST', "/api/v1/me/consents/{$row($own, 'caregiver_link')}/withdraw", [], $headers)->assertNotFound();

    // The child's row under the own person, the own row under the child, and an id that is no row.
    PeopleFixtures::api('POST', "/api/v1/me/consents/{$row($child)}/withdraw", [], $headers)->assertNotFound();
    PeopleFixtures::api('POST', "/api/v1/profiles/{$child->id}/consents/{$row($own)}/withdraw", [], $headers)->assertNotFound();
    PeopleFixtures::api('POST', '/api/v1/me/consents/'.Str::uuid7().'/withdraw', [], $headers)->assertNotFound();

    $stranger = PeopleFixtures::app(PeopleFixtures::patient('Stranger')[0], stepUp: true);
    PeopleFixtures::api('POST', "/api/v1/profiles/{$child->id}/consents/{$row($child)}/withdraw", [], $stranger)->assertNotFound();
    PeopleFixtures::api('POST', "/api/v1/profiles/{$own->id}/consents/{$row($own)}/withdraw", [], $stranger)->assertNotFound();
    $caregiver = PeopleFixtures::app(ActingFor::asCaregiver($own, ['consults', 'consult_on_behalf', 'act_for']), stepUp: true);
    PeopleFixtures::api('POST', "/api/v1/profiles/{$own->id}/consents/{$row($own)}/withdraw", [], $caregiver)->assertNotFound();

    // A doctor's app is another account kind: its token never reaches a patient route.
    PeopleFixtures::api('POST', "/api/v1/me/consents/{$row($own)}/withdraw", [], ConsentFixtures::doctorApp())->assertForbidden();

    expect(wdcRows($own, $child))->toBe($before);
    $this->deletions->shouldNotHaveReceived('open');
});

/*
 * CORRECTED CASES (group C, 22 Dec 2026). Four cases above were committed red with a wrong fixture and are left as they
 * were written (the wave rule: a wrong red test is not edited, the correct case is added beside it):
 * - three of them call `app('auth')->forgetGuards()` after PeopleFixtures::web(): that drops the actingAs() sign-in, so
 *   the next request is a guest's and answers a redirect to the sign-in page. The correct step is a new
 *   PeopleFixtures::web($user->refresh()), which also reads the user's flag again;
 * - one expects 303 for a refused field of a POST form: Laravel answers a failed Form Request with 302 (Inertia turns
 *   it into 303 only for PUT, PATCH and DELETE).
 * Each corrected case has the name of its wrong twin with "(corrected)".
 */

it('withdraws the required tick: the row, the flag of the own login and the deletion request, then the re-consent page (corrected)', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::web($user, stepUp: true);
    $before = wdcRows($person);

    PeopleFixtures::form('post', "/app/people/{$person->id}/consents/signup_required/withdraw")->assertStatus(303)->assertSessionHasNoErrors()
        ->assertRedirect('/app/consent/renew');

    $row = ConsentFixtures::last($person->id);
    expect(wdcRows($person))->toBe($before + 1)
        ->and([$row->key, $row->action, $row->purpose, $row->context, $row->given_by_user_id])->toBe(['signup_required', 'withdrawn', null, 'settings', $user->id])
        ->and($user->refresh()->consent_check_due)->toBeTrue()
        ->and(app(ConsentStatus::class)->isCurrent($user))->toBeFalse();
    $this->deletions->shouldHaveReceived('open')->once()->withArgs(fn (User $actor, string $personId): bool => $actor->id === $user->id && $personId === $person->id);

    // The gate of WP-07 now stops the person on the next page.
    PeopleFixtures::web($user->refresh());
    PeopleFixtures::visit('/app/account')->assertRedirect('/app/consent/renew');
    PeopleFixtures::visit('/app/consent/renew')->assertOk();
});

it('cancels the deletion request of a withdrawal when the required tick is accepted again, and clears the flag (corrected)', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::web($user, stepUp: true);
    PeopleFixtures::form('post', "/app/people/{$person->id}/consents/signup_required/withdraw")->assertStatus(303)->assertSessionHasNoErrors();
    $this->deletions->shouldNotHaveReceived('cancel');
    $this->clock->advance('1 minute');

    PeopleFixtures::web($user->refresh());
    PeopleFixtures::form('post', '/app/consent/renew', ['ticks' => ['signup_required' => true], 'versions' => AccountsFlowsFixtures::versions()], '/app/consent/renew')
        ->assertRedirect();

    expect(wdcState($person, 'signup_required'))->toBe('given')
        ->and($user->refresh()->consent_check_due)->toBeFalse()
        ->and(ConsentFixtures::last($person->id)->context)->toBe('reconsent');
    $this->deletions->shouldHaveReceived('cancel')->once()->withArgs(fn (User $actor, string $personId): bool => $actor->id === $user->id && $personId === $person->id);
    PeopleFixtures::web($user->refresh());
    PeopleFixtures::visit('/app/account')->assertOk();
});

it('takes no deletion request back when the required tick was never withdrawn: a plain re-consent cancels nothing', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $this->clock->advance('1 minute');
    $version = AccountsFlowsFixtures::publishNewVersion('signup_required');
    $user->forceFill(['consent_check_due' => true])->save();
    $this->clock->advance('1 minute');

    PeopleFixtures::web($user->refresh());
    PeopleFixtures::form('post', '/app/consent/renew', ['ticks' => ['signup_required' => true], 'versions' => ['signup_required' => $version]], '/app/consent/renew')
        ->assertRedirect();

    expect(wdcState($person, 'signup_required'))->toBe('given')->and($user->refresh()->consent_check_due)->toBeFalse();
    $this->deletions->shouldNotHaveReceived('cancel');
});

it('lets a family manager withdraw the required tick of a dependant the same way, without a flag on any login (corrected)', function (): void {
    [$holder, , $child] = wdcFamily();
    $url = "/app/people/{$child->id}/consents/signup_required/withdraw";

    PeopleFixtures::web($holder);
    PeopleFixtures::form('post', $url)->assertStatus(303)->assertSessionHas(AuthProblem::FLASH.'.code', 'step_up_required');
    expect(wdcState($child, 'signup_required'))->toBe('given');

    PeopleFixtures::web($holder, stepUp: true);
    PeopleFixtures::form('post', $url)->assertStatus(303)->assertSessionHasNoErrors();

    $row = ConsentFixtures::last($child->id);
    expect([$row->key, $row->action, $row->given_by_user_id])->toBe(['signup_required', 'withdrawn', $holder->id])
        // A dependant has no login: no flag, and the manager's own consent stays current.
        ->and(DB::table('users')->where('consent_check_due', true)->count())->toBe(0)
        ->and(app(ConsentStatus::class)->isCurrent($holder->refresh()))->toBeTrue();
    $this->deletions->shouldHaveReceived('open')->once()->withArgs(fn (User $actor, string $personId): bool => $actor->id === $holder->id && $personId === $child->id);
    ActingFor::assertAuditedActingFor($child->id, 'consent.withdrawn');

    // The manager's own pages stay open.
    PeopleFixtures::web($holder->refresh());
    PeopleFixtures::visit('/app/account')->assertOk();
});

it('takes only the two sign-up keys: a text that is ended elsewhere, or no text at all, is refused on its field (corrected)', function (string $key): void {
    [$holder, , $child] = wdcFamily();
    PeopleFixtures::web($holder, stepUp: true);
    $before = wdcRows($child);

    // A link is ended and a family is left by their own Actions (decisions 16 and 22), never from here.
    $answer = PeopleFixtures::form('post', "/app/people/{$child->id}/consents/{$key}/withdraw");

    expect($answer->isRedirect())->toBeTrue()
        ->and(array_keys(PeopleFixtures::errors($answer)))->toBe(['key'])
        ->and(wdcRows($child))->toBe($before);
    $this->deletions->shouldNotHaveReceived('open');
})->with(['caregiver_link', 'family_membership', 'dependant_permission', 'no_such_text']);

it('never reads the row of one purpose as the whole tick: withdrawing by an AI listening row answers 404 and closes nothing', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    // The switch alone (decision 24): a row on the required text with its purpose. Its id must not ask to delete the account.
    $purposeRow = ConsentRecord::factory()->create([
        'person_id' => $person->id, 'given_by_user_id' => $user->id, 'consent_document_id' => ConsentFixtures::document('signup_required')->id,
        'action' => 'withdrawn', 'purpose' => 'ai_listening', 'context' => 'settings', 'recorded_at' => CarbonImmutable::now(),
    ]);
    $before = wdcRows($person);

    PeopleFixtures::api('POST', "/api/v1/me/consents/{$purposeRow->id}/withdraw", [], PeopleFixtures::app($user, stepUp: true))->assertNotFound();

    expect(wdcRows($person))->toBe($before)
        ->and(wdcState($person, 'signup_required'))->toBe('given')
        ->and($user->refresh()->consent_check_due)->toBeFalse();
    $this->deletions->shouldNotHaveReceived('open');
});
