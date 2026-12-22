<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Actions\Consent\RecordConsent;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\ConsentDocument;
use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\ConsentPages;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\AccountsPagesContract;
use Tests\Support\ActingFor;
use Tests\Support\ConsentFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;

/*
 * plan-WP-08 decisions 24, 25 and 28 (FR-ACC-08, FR-ACC-15, PA-96, spec/03 9.3, FL-43 step 4): what a person can still
 * reach while their required consent is not current (the consent history, "read the text", withdrawing, the devices),
 * what the consent history shows and to whom, how the re-consent flag is cleared once the person is current, and that a
 * new text for doctors asks no patient again.
 * The data-rights routes of the same list (the page, a new request, cancel, the export download) belong to the
 * data-rights group and are proven there.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->deletions = ConsentFixtures::deletions();
});

/** A holder with a dependant who has both sign-up consents. @return array{0: User, 1: Person, 2: Person} */
function crhFamily(): array
{
    [$holder, $own] = PeopleFixtures::patient();
    $child = PeopleFixtures::dependant(PeopleFixtures::group($own));
    FlowsFixtures::consent($holder, $child->id);

    return [$holder->refresh(), $own, $child];
}

/** A new required text is published and the account is flagged, as PublishConsentVersionJob does. */
function crhMakeDue(User $user): int
{
    test()->clock->advance('1 minute');
    $version = AccountsFlowsFixtures::publishNewVersion('signup_required');
    $user->forceFill(['consent_check_due' => true])->save();
    test()->clock->advance('1 minute');
    expect(app(ConsentStatus::class)->isCurrent($user->refresh()))->toBeFalse();

    return $version;
}

it('keeps the consent history, the texts, withdrawing and the devices reachable on the website while the required consent is not current', function (): void {
    [$holder, $own, $child] = crhFamily();
    crhMakeDue($holder);
    PeopleFixtures::web($holder);
    $text = ConsentFixtures::document('signup_required');

    PeopleFixtures::visit("/app/people/{$own->id}/consents")->assertOk();
    PeopleFixtures::visit("/app/people/{$child->id}/consents")->assertOk();
    PeopleFixtures::visit("/app/consent-texts/{$text->id}")->assertOk();
    PeopleFixtures::visit('/app/settings/devices')->assertOk();
    PeopleFixtures::visit('/app/consent/renew')->assertOk();
    PeopleFixtures::form('post', "/app/people/{$own->id}/consents/signup_optional/withdraw")->assertStatus(303)->assertSessionHasNoErrors();
    expect(app(ConsentStatus::class)->stateOf($own->id, 'signup_optional'))->toBe('withdrawn');

    // Everything else waits behind the re-consent page.
    foreach (['/app/account', '/app/family', '/app/caregivers', "/app/people/{$child->id}", '/app/account/preferences'] as $url) {
        PeopleFixtures::visit($url)->assertRedirect('/app/consent/renew');
    }
    PeopleFixtures::form('put', "/app/people/{$own->id}/profile", ['display_name' => 'Other'])->assertRedirect('/app/consent/renew');
    expect($own->refresh()->display_name)->not->toBe('Other')->and($holder->refresh()->consent_check_due)->toBeTrue();
});

it('keeps the same routes reachable in the app, and answers 403 consent_required on the rest', function (): void {
    [$holder, $own, $child] = crhFamily();
    $headers = PeopleFixtures::app($holder);
    crhMakeDue($holder);
    $optional = (string) DB::table('consent_current')->where('person_id', $own->id)->where('key', 'signup_optional')->value('consent_record_id');

    PeopleFixtures::api('GET', '/api/v1/me/consents', [], $headers)->assertOk();
    PeopleFixtures::api('GET', "/api/v1/profiles/{$child->id}/consents", [], $headers)->assertOk();
    PeopleFixtures::api('GET', '/api/v1/me/devices', [], $headers)->assertOk();
    PeopleFixtures::api('POST', "/api/v1/me/consents/{$optional}/withdraw", [], $headers)->assertOk();

    foreach ([['GET', '/api/v1/me'], ['GET', '/api/v1/profiles'], ['GET', "/api/v1/profiles/{$child->id}"], ['GET', '/api/v1/families/mine']] as [$method, $url]) {
        PeopleFixtures::api($method, $url, [], $headers)->assertForbidden()->assertJsonPath('code', 'consent_required');
    }
});

it('leaves the same reach after the required tick is withdrawn, until it is accepted again', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::web($user, stepUp: true);
    PeopleFixtures::form('post', "/app/people/{$person->id}/consents/signup_required/withdraw")->assertStatus(303)->assertSessionHasNoErrors();
    $this->clock->advance('1 minute');
    // A new sign-in of the test: the signed-in user object is read again, with the flag the withdrawal set.
    PeopleFixtures::web($user->refresh());

    PeopleFixtures::visit('/app/account')->assertRedirect('/app/consent/renew');
    PeopleFixtures::visit('/app/consent/renew')->assertOk();
    [$component, $props] = PeopleFixtures::page("/app/people/{$person->id}/consents");
    expect($component)->toBe('patient/account/consents')
        ->and($props['requiredGiven'])->toBeFalse()
        ->and($props['actions']['withdrawRequired'])->toBeNull()
        ->and($props['records']['data'][0]['action'])->toBe('withdrawn');

    PeopleFixtures::form('post', '/app/consent/renew', ['ticks' => ['signup_required' => true], 'versions' => ['signup_required' => 1], 'shownLocale' => 'bn'], '/app/consent/renew')->assertRedirect();
    PeopleFixtures::web($user->refresh());
    PeopleFixtures::visit('/app/account')->assertOk();
});

it('clears the flag on the next request of a person who is already current, and keeps it for one who is not', function (): void {
    [$current] = PeopleFixtures::patient();
    [$due] = PeopleFixtures::patient('Other');
    crhMakeDue($due);
    // This person accepted version 2 already (the fixture gives the texts that are current now), and was flagged all the
    // same: by the publish job a moment later, or by the daily repair.
    FlowsFixtures::consent($current, (string) app(ConsentStatus::class)->personId($current));
    $current->forceFill(['consent_check_due' => true])->save();
    expect(app(ConsentStatus::class)->isCurrent($current->refresh()))->toBeTrue();

    PeopleFixtures::web($current);
    PeopleFixtures::visit('/app/account')->assertOk();
    expect($current->refresh()->consent_check_due)->toBeFalse();

    PeopleFixtures::web($due->refresh());
    PeopleFixtures::visit('/app/account')->assertRedirect('/app/consent/renew');
    expect($due->refresh()->consent_check_due)->toBeTrue();

    // The app side clears it the same way.
    $current->forceFill(['consent_check_due' => true])->save();
    PeopleFixtures::api('GET', '/api/v1/me', [], PeopleFixtures::app($current->refresh()))->assertOk();
    expect($current->refresh()->consent_check_due)->toBeFalse();
});

it('asks no patient again when a new text for doctors is published', function (): void {
    [$holder, $own, $child] = crhFamily();
    // WP-11 seeds this text later: the case makes its own, version 1 retired and version 2 published now.
    ConsentDocument::factory()->published()->create(['key' => 'doctor_onboarding', 'audience' => 'doctor', 'signup_tick' => null, 'purposes' => ['recording'], 'version' => 1])
        ->forceFill(['status' => 'retired'])->save();
    $this->clock->advance('1 minute');
    $doctors = ConsentDocument::factory()->published()->create(['key' => 'doctor_onboarding', 'audience' => 'doctor', 'signup_tick' => null,
        'purposes' => ['recording'], 'version' => 2]);
    // Even with the flag set by mistake, nothing is due for a patient or a dependant.
    $holder->forceFill(['consent_check_due' => true])->save();

    $status = app(ConsentStatus::class);
    expect($status->isCurrent($holder->refresh()))->toBeTrue()
        ->and($status->due($holder, 'bn')->all())->toBe([])
        ->and($status->current('bn')->keys()->sort()->values()->all())->toBe(['signup_optional', 'signup_required']);

    PeopleFixtures::web($holder);
    PeopleFixtures::visit('/app/account')->assertOk();
    expect($holder->refresh()->consent_check_due)->toBeFalse();
    // A patient route never shows a text written for doctors.
    PeopleFixtures::visit("/app/consent-texts/{$doctors->id}")->assertNotFound();
    [, $props] = PeopleFixtures::page("/app/people/{$child->id}/consents");
    expect(array_column($props['records']['data'], 'documentKey'))->not->toContain('doctor_onboarding');
});

it('shows the consent history of the own person, newest first, in the shape the page takes', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::web($user);
    $this->clock->advance('5 minutes');
    PeopleFixtures::form('put', "/app/people/{$person->id}/ai-listening", ['enabled' => false])->assertStatus(303)->assertSessionHasNoErrors();
    $this->clock->advance('5 minutes');
    PeopleFixtures::form('post', "/app/people/{$person->id}/consents/signup_optional/withdraw")->assertStatus(303)->assertSessionHasNoErrors();
    $before = DB::table('access_logs')->count();

    [$component, $props] = PeopleFixtures::page("/app/people/{$person->id}/consents");

    $rows = $props['records']['data'];
    $required = ConsentFixtures::document('signup_required', 'bn');
    expect($component)->toBe('patient/account/consents')
        ->and(AccountsPagesContract::mismatches($component, $props))->toBe([])
        ->and($props['person'])->toBe(['personId' => $person->id, 'name' => 'Rahima Begum'])
        ->and($props['people'])->toBe([['personId' => $person->id, 'name' => 'Rahima Begum', 'url' => "/app/people/{$person->id}/consents"]])
        ->and(array_map(fn (array $row): array => [$row['documentKey'], $row['purpose'], $row['action']], array_slice($rows, 0, 2)))->toBe([
            ['signup_optional', null, 'withdrawn'],
            ['signup_required', 'ai_listening', 'withdrawn'],
        ])
        // The two sign-up rows were written at one instant: both are there, in either order.
        ->and(array_map(fn (array $row): array => [$row['documentKey'], $row['purpose'], $row['action']], array_slice($rows, 2)))->toEqualCanonicalizing([
            ['signup_optional', null, 'given'],
            ['signup_required', null, 'given'],
        ])
        ->and($rows[1])->toMatchArray([
            'version' => 1, 'locale' => 'bn', 'purposes' => ['terms', 'privacy', 'recording', 'ai_listening'], 'method' => 'in_app_tick',
            'context' => 'settings', 'givenBy' => ['kind' => 'self', 'name' => 'Rahima Begum'], 'textUrl' => "/app/consent-texts/{$required->id}",
        ])
        ->and($rows[1]['recordedAt'])->toBe('2027-01-15T06:05:00Z')
        ->and($rows[3]['context'])->toBe('signup')
        ->and([$props['aiListening'], $props['requiredGiven'], $props['optionalGiven']])->toBe([false, true, false])
        ->and($props['actions'])->toBe([
            'aiListening' => "/app/people/{$person->id}/ai-listening",
            'withdrawOptional' => null,
            'withdrawRequired' => "/app/people/{$person->id}/consents/signup_required/withdraw",
            'agree' => null,
            // The optional tick is withdrawn here: its way back (review of group C, L2).
            'agreeOptional' => "/app/people/{$person->id}/consents/optional",
            'dataRights' => '/app/account/data-rights',
        ])
        ->and($props['records']['meta']['total'])->toBe(4)
        // Reading one's own history is no entry in "who opened my record".
        ->and(DB::table('access_logs')->count())->toBe($before);
    // No proof, device or consult on the page.
    expect(json_encode($props))->not->toContain('proof')->not->toContain('device');
});

it('shows a dependant\'s history to a family manager, names the guardian, and writes the read into the access log', function (): void {
    [$holder, $own, $child] = crhFamily();
    PeopleFixtures::web($holder);
    $before = DB::table('access_logs')->count();

    [$component, $props] = PeopleFixtures::page("/app/people/{$child->id}/consents");

    expect(AccountsPagesContract::mismatches($component, $props))->toBe([])
        ->and($props['person'])->toBe(['personId' => $child->id, 'name' => 'Tuni'])
        ->and(array_column($props['people'], 'personId'))->toBe([$own->id, $child->id])
        ->and($props['people'][1]['url'])->toBe("/app/people/{$child->id}/consents")
        ->and($props['records']['data'])->toHaveCount(2)
        ->and($props['records']['data'][0]['givenBy'])->toBe(['kind' => 'guardian', 'name' => 'Rahima Begum'])
        ->and($props['tabs'][5])->toBe(['key' => 'consents', 'href' => "/app/people/{$own->id}/consents"]);

    $read = DB::table('access_logs')->orderByDesc('id')->first();
    expect(DB::table('access_logs')->count())->toBe($before + 1)
        ->and($read->person_id)->toBe($child->id)
        ->and($read->basis)->toBe('acting_for');
});

it('names a caregiver who gave their own link up as the caregiver, not as a guardian', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $caregiver = ActingFor::asCaregiver($person, ['bookings']);
    $link = CaregiverLink::query()->where('caregiver_user_id', $caregiver->id)->sole();
    DB::table('persons')->where('user_id', $caregiver->id)->update(['display_name' => 'Karim Ali']);
    $this->clock->advance('5 minutes');
    ConsentFixtures::actor($caregiver);
    app(RecordConsent::class)->endOfLink($caregiver, $link, ConsentFixtures::document('caregiver_link'));

    PeopleFixtures::web($user);
    [, $props] = PeopleFixtures::page("/app/people/{$person->id}/consents");

    expect($props['records']['data'][0])->toMatchArray(['documentKey' => 'caregiver_link', 'action' => 'withdrawn', 'context' => 'caregiver_link',
        'givenBy' => ['kind' => 'caregiver', 'name' => 'Karim Ali']]);
});

it('reads the history in the same number of queries for one row and for many', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::web($user);
    $url = "/app/people/{$person->id}/consents";
    PeopleFixtures::page($url);   // fills the caches of the settings and the permissions
    $count = function () use ($url): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        PeopleFixtures::page($url);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $add = function (string ...$keys) use ($person): void {
        foreach ($keys as $key) {
            $giver = PeopleFixtures::patient("Giver {$key}")[0];
            ConsentRecord::factory()->create(['person_id' => $person->id, 'given_by_user_id' => $giver->id,
                'consent_document_id' => ConsentFixtures::document($key)->id, 'context' => 'settings', 'recorded_at' => $this->clock->now(),
                ...($key === 'caregiver_link' ? ['target_type' => 'caregiver_link', 'target_id' => (string) Str::uuid7()] : [])]);
        }
    };
    // A row of each kind before both counts: rows of caregiver links need one query of their own however many there are,
    // and making an account empties the cache of the permissions.
    $add('caregiver_link', 'signup_optional');
    $few = $count();
    $add('caregiver_link', 'caregiver_link', 'family_membership', 'dependant_permission', 'signup_optional');

    expect($count())->toBe($few);
});

it('gives the history one page at a time', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::web($user);

    [, $props] = PeopleFixtures::page("/app/people/{$person->id}/consents?limit=1&page=2");

    expect($props['records']['data'])->toHaveCount(1)
        ->and($props['records']['meta'])->toMatchArray(['page' => 2, 'limit' => 1, 'total' => 2, 'last_page' => 2])
        ->and($props['records']['links']['prev'])->toContain('page=1');
});

it('answers 404 for the history of a person the viewer does not manage, and lets no staff account in (web)', function (): void {
    [, $own, $child] = crhFamily();

    PeopleFixtures::web(PeopleFixtures::patient('Stranger')[0]);
    PeopleFixtures::visit("/app/people/{$own->id}/consents")->assertNotFound();
    PeopleFixtures::visit("/app/people/{$child->id}/consents")->assertNotFound();
    PeopleFixtures::visit('/app/people/'.Str::uuid7().'/consents')->assertNotFound();
    // A caregiver reads their own history, never the history of the person they care for.
    $caregiver = ActingFor::asCaregiver($own, ['bookings', 'consults', 'consult_on_behalf', 'prescriptions', 'vault_all', 'act_for']);
    PeopleFixtures::web($caregiver);
    PeopleFixtures::visit("/app/people/{$own->id}/consents")->assertNotFound();
    $caregiverPerson = Person::query()->where('user_id', $caregiver->id)->sole();
    PeopleFixtures::visit("/app/people/{$caregiverPerson->id}/consents")->assertOk();

    AccessFixtures::actor(['OPS']);
    expect(PeopleFixtures::visit("/app/people/{$own->id}/consents")->getStatusCode())->toBeIn([302, 403, 404]);
    // Signed out.
    app('auth')->forgetGuards();
    expect(PeopleFixtures::visit("/app/people/{$own->id}/consents")->getStatusCode())->toBeIn([302, 401]);
});

it('gives the history to the app: the own person and a dependant, newest first, a page at a time', function (): void {
    [$holder, $own, $child] = crhFamily();
    $headers = PeopleFixtures::app($holder);
    $this->clock->advance('5 minutes');
    PeopleFixtures::api('PUT', "/api/v1/profiles/{$own->id}/ai-listening", ['enabled' => false], $headers)->assertOk();
    $before = DB::table('access_logs')->count();

    $answer = PeopleFixtures::api('GET', '/api/v1/me/consents?limit=2', [], $headers)->assertOk();
    // The app speaks English here (Accept-Language): a switch shows no text, so its row names the text of that language.
    $required = ConsentFixtures::document('signup_required', 'en');
    expect($answer->json('data'))->toHaveCount(2)
        ->and($answer->json('data.0'))->toBe([
            'id' => ConsentFixtures::last($own->id)->id, 'document_key' => 'signup_required', 'version' => 1, 'locale' => 'en',
            'purposes' => ['terms', 'privacy', 'recording', 'ai_listening'], 'purpose' => 'ai_listening', 'action' => 'withdrawn',
            'method' => 'in_app_tick', 'context' => 'settings', 'given_by' => ['kind' => 'self', 'name' => 'Rahima Begum'],
            'recorded_at' => '2027-01-15T06:05:00Z', 'document_id' => $required->id,
        ])
        ->and($answer->json('meta.has_more'))->toBeTrue()
        ->and($answer->json('meta.limit'))->toBe(2)
        ->and(DB::table('access_logs')->count())->toBe($before);
    $next = PeopleFixtures::api('GET', '/api/v1/me/consents?limit=2&cursor='.urlencode((string) $answer->json('meta.next_cursor')), [], $headers)->assertOk();
    expect($next->json('data'))->toHaveCount(1)->and($next->json('meta.has_more'))->toBeFalse();

    $forChild = PeopleFixtures::api('GET', "/api/v1/profiles/{$child->id}/consents", [], $headers)->assertOk();
    expect($forChild->json('data'))->toHaveCount(2)
        ->and($forChild->json('data.0.given_by'))->toBe(['kind' => 'guardian', 'name' => 'Rahima Begum'])
        ->and(DB::table('access_logs')->where('person_id', $child->id)->count())->toBe(1);
});

it('answers 404 on the API for the history of a person the caller does not manage, and refuses a doctor app', function (): void {
    [, $own, $child] = crhFamily();

    $stranger = PeopleFixtures::app(PeopleFixtures::patient('Stranger')[0]);
    PeopleFixtures::api('GET', "/api/v1/profiles/{$own->id}/consents", [], $stranger)->assertNotFound();
    PeopleFixtures::api('GET', "/api/v1/profiles/{$child->id}/consents", [], $stranger)->assertNotFound();
    $caregiver = PeopleFixtures::app(ActingFor::asCaregiver($own, ['consults', 'consult_on_behalf', 'vault_all', 'act_for']));
    PeopleFixtures::api('GET', "/api/v1/profiles/{$own->id}/consents", [], $caregiver)->assertNotFound();
    PeopleFixtures::api('GET', '/api/v1/me/consents', [], ConsentFixtures::doctorApp())->assertForbidden();
    PeopleFixtures::api('GET', '/api/v1/me/consents')->assertUnauthorized();
    expect(DB::table('access_logs')->count())->toBe(0);
});

it('gives the frozen text of a row as JSON: published and retired patient texts only', function (): void {
    [$user] = PeopleFixtures::patient();
    PeopleFixtures::web($user);
    $published = ConsentFixtures::document('signup_required', 'en');
    $this->clock->advance('1 minute');
    AccountsFlowsFixtures::publishNewVersion('signup_required');
    $draft = ConsentDocument::factory()->create(['key' => 'family_membership', 'version' => 2, 'signup_tick' => null, 'purposes' => ['sharing']]);
    $partner = ConsentDocument::factory()->published()->create(['key' => 'partner_terms', 'audience' => 'partner', 'signup_tick' => null, 'purposes' => ['terms']]);

    // The version the person accepted is retired now and still readable: it is what they agreed to.
    expect($published->refresh()->status)->toBe('retired');
    $answer = PeopleFixtures::visit("/app/consent-texts/{$published->id}")->assertOk();
    // In paragraphs, split as the page that asked for the consent split it.
    expect($answer->json())->toBe(['title' => $published->title, 'body' => ConsentPages::documents(collect([$published]))[0]['body']])
        ->and($answer->headers->get('content-type'))->toContain('application/json');
    PeopleFixtures::visit('/app/consent-texts/'.ConsentFixtures::document('signup_required', 'bn')->id)->assertOk();

    PeopleFixtures::visit("/app/consent-texts/{$draft->id}")->assertNotFound();
    PeopleFixtures::visit("/app/consent-texts/{$partner->id}")->assertNotFound();
    PeopleFixtures::visit('/app/consent-texts/'.Str::uuid7())->assertNotFound();
    PeopleFixtures::visit('/app/consent-texts/not-an-id')->assertNotFound();
});

it('gives the text as a list of paragraphs: empty lines cut it, one line break does not, no blank paragraph', function (): void {
    [$user] = PeopleFixtures::patient();
    PeopleFixtures::web($user);
    $text = ConsentDocument::factory()->published()->create(['key' => 'three_paragraphs', 'version' => 1, 'signup_tick' => null, 'purposes' => ['sharing'],
        'title' => 'Three', 'body' => "First part.\n\n\n  Second part,\nstill the second. \r\n\r\nThird part.\n\n"]);

    PeopleFixtures::visit("/app/consent-texts/{$text->id}")->assertOk()
        ->assertExactJson(['title' => 'Three', 'body' => ['First part.', "Second part,\nstill the second.", 'Third part.']]);
});

it('leads to the page to agree again while the required consent is not given: the own one, or the one of the dependant', function (): void {
    [$holder, $own, $child] = crhFamily();
    PeopleFixtures::web($holder);
    $agree = fn (Person $person): ?string => PeopleFixtures::page("/app/people/{$person->id}/consents")[1]['actions']['agree'];
    expect([$agree($own), $agree($child)])->toBe([null, null]);

    $this->clock->advance('5 minutes');
    FlowsFixtures::consent($holder, $child->id, 'withdrawn');
    expect([$agree($own), $agree($child)])->toBe([null, "/app/people/{$child->id}/consents/renew"]);

    FlowsFixtures::consent($holder, $own->id, 'withdrawn');
    expect($agree($own))->toBe('/app/consent/renew');
    // Both lead somewhere: the page behind each asks for the required text.
    PeopleFixtures::visit('/app/consent/renew')->assertOk();
    PeopleFixtures::visit("/app/people/{$child->id}/consents/renew")->assertOk();
});

it('reads a text as any signed-in patient-side account, and as nobody else', function (): void {
    [, $own] = PeopleFixtures::patient();
    $text = ConsentFixtures::document('caregiver_link');

    // A caregiver account.
    PeopleFixtures::web(ActingFor::asCaregiver($own, ['bookings']));
    PeopleFixtures::visit("/app/consent-texts/{$text->id}")->assertOk();

    AccessFixtures::actor(['OPS']);
    expect(PeopleFixtures::visit("/app/consent-texts/{$text->id}")->getStatusCode())->toBeIn([302, 403, 404]);
    // Signed out.
    app('auth')->forgetGuards();
    expect(PeopleFixtures::visit("/app/consent-texts/{$text->id}")->getStatusCode())->toBeIn([302, 401]);
});
