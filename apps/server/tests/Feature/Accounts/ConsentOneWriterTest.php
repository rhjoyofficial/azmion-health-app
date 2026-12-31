<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Actions\Consent\RecordConsent;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\Person;
use Illuminate\Support\Facades\DB;
use Tests\Architecture\Support\SourceScan;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\ActingFor;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;

/*
 * plan-WP-08 decision 23, the lead's join of step 4: the consents of families, invitations and caregiver links go through
 * the ONE writer, RecordConsent, like those of the sign-up. So each audit row says `consent.given` or `consent.withdrawn`,
 * the consent names the words that were READ (`shownLocale`, as at the sign-up), and no text can be published between
 * the check of its version and the row.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

/** The dependant form of the page, for an adult dependant: all three texts. */
function cowDependant(array $change = []): array
{
    return array_replace([
        'name' => 'Farid', 'birth_date' => '01/02/1950', 'sex' => 'male', 'upazila_id' => AccountsFlowsFixtures::upazila(),
        'preferred_language' => 'bn', 'relationship' => 'father', 'declaration' => true, 'shownLocale' => 'bn',
        'ticks' => ['signup_required' => true, 'signup_optional' => false],
        'versions' => ['signup_required' => 1, 'signup_optional' => 1, 'dependant_permission' => 1],
    ], $change);
}

/** The caregiver form of the page. */
function cowCaregiver(User $caregiver, array $change = []): array
{
    return array_replace(['phone' => (string) $caregiver->phone_enc, 'confirmed' => true, 'scopes' => ['bookings'], 'end_preset_days' => 30,
        'versions' => ['caregiver_link' => 2], 'shownLocale' => 'bn'], $change);
}

/** @return list<array{0: string, 1: string, 2: string}> key, action and language of the consent rows of a person, oldest first */
function cowRows(string $personId): array
{
    return DB::table('consent_records as r')->join('consent_documents as d', 'd.id', '=', 'r.consent_document_id')
        ->where('r.context', '<>', 'signup')
        ->where('r.person_id', $personId)->orderBy('r.recorded_at')->orderBy('d.key')->get(['d.key', 'r.action', 'd.locale'])
        ->map(fn (object $row): array => [(string) $row->key, (string) $row->action, (string) $row->locale])->all();
}

/** The new invitation of $kind and the code its sender sees. @return array{0: AccountInvitation, 1: string} */
function cowIssued(string $kind, string $page): array
{
    [, $props] = PeopleFixtures::page($page);

    return [AccountInvitation::query()->where('kind', $kind)->orderByDesc('created_at')->orderByDesc('id')->firstOrFail(), (string) $props['issuedCode']];
}

/** Rahima invites Nasrin as her caregiver. @return array{0: User, 1: Person, 2: User, 3: AccountInvitation, 4: string} */
function cowInvited(string $shown = 'bn'): array
{
    [$patient, $rahima] = PeopleFixtures::patient('Rahima Begum');
    [$caregiver] = PeopleFixtures::patient('Nasrin');
    PeopleFixtures::web($patient, stepUp: true);
    PeopleFixtures::form('post', "/app/people/{$rahima->id}/caregivers", cowCaregiver($caregiver, ['shownLocale' => $shown]))->assertSessionHasNoErrors();

    return [$patient, $rahima, $caregiver, ...cowIssued('caregiver', "/app/people/{$rahima->id}/caregivers/new")];
}

/** The same, accepted. @return array{0: User, 1: Person, 2: User, 3: CaregiverLink} */
function cowLinked(): array
{
    [$patient, $rahima, $caregiver, $invitation, $code] = cowInvited();
    PeopleFixtures::web($caregiver);
    PeopleFixtures::form('post', "/app/invitations/{$invitation->id}/accept", ['code' => $code])->assertSessionHasNoErrors();

    return [$patient, $rahima, $caregiver, CaregiverLink::query()->sole()];
}

/** Karim invites Salma into the family. @return array{0: User, 1: Person, 2: AccountInvitation, 3: string} Salma, her person, the invitation, the code */
function cowAdultInvited(): array
{
    [$holder, $karim] = PeopleFixtures::patient('Karim Ali');
    [$adult, $salma] = PeopleFixtures::patient('Salma Ali');
    $group = PeopleFixtures::group($karim);
    PeopleFixtures::web($holder, stepUp: true);
    PeopleFixtures::form('post', "/app/family/{$group->id}/invitations", ['phone' => (string) $adult->phone_enc, 'confirmed' => true, 'relationship' => 'spouse'])
        ->assertSessionHasNoErrors();

    return [$adult, $salma, ...cowIssued('family_adult', '/app/family/invite')];
}

it('has one class that writes a consent row', function (): void {
    $writers = [];
    foreach (SourceScan::serverFiles(['app'], []) as $file) {
        $code = (string) file_get_contents($file);
        if (preg_match("/new ConsentRecord\\b|\\bConsentRecord::(?:query\\(\\)->)?(?:create|insert|forceCreate)|table\\('consent_records'\\)\\s*->insert/", $code) === 1) {
            $writers[] = basename($file, '.php');
        }
    }

    expect($writers)->toBe([class_basename(RecordConsent::class)]);
});

it('writes the ticks and the declaration of a new dependant through it, the words that were read', function (string $shown): void {
    [$user] = PeopleFixtures::patient('Karim Ali');
    PeopleFixtures::web($user);

    PeopleFixtures::form('post', '/app/family/dependants', cowDependant(['shownLocale' => $shown]))->assertSessionHasNoErrors();

    $farid = Person::query()->where('display_name', 'Farid')->sole();
    expect(cowRows($farid->id))->toBe([
        ['dependant_permission', 'given', $shown], ['signup_optional', 'withdrawn', $shown], ['signup_required', 'given', $shown],
    ])
        ->and(AccessFixtures::audits('consent.recorded'))->toBe([])
        ->and(AccessFixtures::audits('consent.given'))->toHaveCount(2)
        ->and(AccessFixtures::audits('consent.withdrawn'))->toHaveCount(1);
    ActingFor::assertAuditedActingFor($farid->id, 'consent.given');
})->with(['bn', 'en']);

it('writes the consent of a caregiver invitation and of its link through it, the same words both times', function (): void {
    [, $rahima, $caregiver, $invitation, $code] = cowInvited('en');
    expect(cowRows($rahima->id))->toBe([['caregiver_link', 'given', 'en']]);
    $this->clock->advance('1 minute');
    PeopleFixtures::web($caregiver);

    PeopleFixtures::form('post', "/app/invitations/{$invitation->id}/accept", ['code' => $code])->assertSessionHasNoErrors();

    $link = CaregiverLink::query()->sole();
    $rows = DB::table('consent_records')->where('person_id', $rahima->id)->where('context', '<>', 'signup')->orderBy('recorded_at')->orderBy('id')->get(['target_type', 'target_id'])
        ->map(fn (object $row): array => [(string) $row->target_type, (string) $row->target_id])->all();
    expect($rows)->toBe([['account_invitation', $invitation->id], ['caregiver_link', $link->id]])
        ->and(cowRows($rahima->id)[1])->toBe(['caregiver_link', 'given', 'en'])
        ->and(AccessFixtures::audits('consent.recorded'))->toBe([])
        ->and(AccessFixtures::audits('consent.given'))->toHaveCount(2);
});

it('writes the end of a link through it, whoever ends it', function (string $who): void {
    [$patient, $rahima, $caregiver, $link] = cowLinked();
    $this->clock->advance('1 minute');
    $ender = $who === 'the caregiver' ? $caregiver : $patient;
    PeopleFixtures::web($ender);

    PeopleFixtures::form('delete', "/app/caregiver-links/{$link->id}")->assertSessionHasNoErrors();

    $row = DB::table('consent_records')->where('person_id', $rahima->id)->where('action', 'withdrawn')->sole();
    expect([$row->given_by_user_id, $row->target_type, $row->target_id])->toBe([$ender->id, 'caregiver_link', $link->id])
        ->and(AccessFixtures::audits('consent.recorded'))->toBe([])
        ->and(AccessFixtures::audits('consent.withdrawn'))->toHaveCount(1);
})->with(['the caregiver', 'the patient']);

it('writes the consent of an adult who joins a family through it, the words that were read', function (string $shown): void {
    [$adult, $salma, $invitation, $code] = cowAdultInvited();
    PeopleFixtures::web($adult);

    PeopleFixtures::form('post', "/app/invitations/{$invitation->id}/accept",
        ['code' => $code, 'ticks' => ['family_membership' => true], 'versions' => ['family_membership' => 1], 'shownLocale' => $shown])->assertSessionHasNoErrors();

    expect(cowRows($salma->id))->toBe([['family_membership', 'given', $shown]])
        ->and(AccessFixtures::audits('consent.recorded'))->toBe([])
        ->and(AccessFixtures::audits('consent.given'))->toHaveCount(1);
})->with(['bn', 'en']);

it('writes the declaration of a changed birth date through it, the words that were read', function (string $shown): void {
    [$user, $karim] = PeopleFixtures::patient('Karim Ali');
    $child = PeopleFixtures::dependant(PeopleFixtures::group($karim));
    PeopleFixtures::web($user);

    PeopleFixtures::form('put', "/app/people/{$child->id}/profile", ['birth_date' => '01/02/1960', 'version' => PeopleFixtures::version($child),
        'declaration' => true, 'versions' => ['dependant_permission' => 1], 'shownLocale' => $shown])->assertSessionHasNoErrors();

    expect(cowRows($child->id))->toBe([['dependant_permission', 'given', $shown]])
        ->and(AccessFixtures::audits('consent.recorded'))->toBe([]);
    ActingFor::assertAuditedActingFor($child->id, 'consent.given');
})->with(['bn', 'en']);

it('refuses a consent that does not say in which language its text was read, and writes nothing', function (string $form, mixed $shown): void {
    [$user, $karim] = PeopleFixtures::patient('Karim Ali');
    $child = PeopleFixtures::dependant(PeopleFixtures::group($karim));
    [$other] = PeopleFixtures::patient('Nasrin');
    PeopleFixtures::web($user, stepUp: true);
    [$method, $url, $body] = match ($form) {
        'a new dependant' => ['post', '/app/family/dependants', cowDependant()],
        'a caregiver' => ['post', "/app/people/{$child->id}/caregivers", cowCaregiver($other)],
        default => ['put', "/app/people/{$child->id}/profile", ['birth_date' => '01/02/1960', 'version' => PeopleFixtures::version($child),
            'declaration' => true, 'versions' => ['dependant_permission' => 1]]],
    };

    $answer = PeopleFixtures::form($method, $url, ['shownLocale' => $shown] + $body);

    expect(array_keys(PeopleFixtures::errors($answer)))->toBe(['shownLocale'])
        ->and(DB::table('consent_records')->where('person_id', $child->id)->count())->toBe(0)
        ->and(AccountInvitation::query()->count())->toBe(0)
        ->and(Person::query()->where('display_name', 'Farid')->exists())->toBeFalse();
})->with(['a new dependant', 'a caregiver', 'a changed birth date'])->with(['none' => null, 'no language of the app' => 'fr']);

it('refuses an answer to a family invitation that does not say the language, and the code is not counted', function (): void {
    [$adult, , $invitation, $code] = cowAdultInvited();
    PeopleFixtures::web($adult);

    $answer = PeopleFixtures::form('post', "/app/invitations/{$invitation->id}/accept",
        ['code' => $code, 'ticks' => ['family_membership' => true], 'versions' => ['family_membership' => 1], 'shownLocale' => null]);

    expect(array_keys(PeopleFixtures::errors($answer)))->toBe(['shownLocale'])
        ->and($invitation->refresh()->only(['status', 'code_attempts']))->toBe(['status' => 'pending', 'code_attempts' => 0]);
});

it('keeps the texts from being published while a consent on them is written', function (string $step): void {
    [$patient, $rahima, $caregiver, $link] = cowLinked();
    [$adult, , $invitation, $code] = cowAdultInvited();
    $family = PeopleFixtures::group($rahima);
    $child = PeopleFixtures::dependant($family);
    [$other] = PeopleFixtures::patient('Jui');
    [$who, $method, $url, $body, $key] = match ($step) {
        'a dependant' => [$patient, 'post', "/app/family/{$family->id}/dependants", cowDependant(), 'dependant_permission'],
        'an invitation' => [$patient, 'post', "/app/people/{$rahima->id}/caregivers", cowCaregiver($other), 'caregiver_link'],
        'a link' => [$patient, 'delete', "/app/caregiver-links/{$link->id}", [], 'caregiver_link'],
        'a member' => [$adult, 'post', "/app/invitations/{$invitation->id}/accept",
            ['code' => $code, 'ticks' => ['family_membership' => true], 'versions' => ['family_membership' => 1], 'shownLocale' => 'bn'], 'family_membership'],
        default => [$patient, 'put', "/app/people/{$child->id}/profile", ['birth_date' => '01/02/1960', 'version' => PeopleFixtures::version($child),
            'declaration' => true, 'versions' => ['dependant_permission' => 1], 'shownLocale' => 'bn'], 'dependant_permission'],
    };
    PeopleFixtures::web($who, stepUp: true);
    $held = [];
    $written = false;
    DB::listen(function ($query) use (&$held, &$written): void {
        $written = $written || str_contains($query->sql, 'insert into "consent_records"');
        if (! $written && str_contains($query->sql, '"consent_documents"') && str_contains($query->sql, 'for share')) {
            $held = [...$held, ...$query->bindings];
        }
    });

    PeopleFixtures::form($method, $url, $body)->assertSessionHasNoErrors();

    expect($written)->toBeTrue()->and($held)->toContain($key);
})->with(['a dependant', 'an invitation', 'a link', 'a member', 'a changed birth date']);

it('tells a manager on the family page whose consent is due, with the link to give it, and nobody else (decision 50)', function (): void {
    [$holder, $karim] = PeopleFixtures::patient('Karim Ali');
    [$helper, $salma] = PeopleFixtures::patient('Salma Ali');
    $group = PeopleFixtures::group($karim);
    PeopleFixtures::adult($group, $salma, manages: false);
    $due = PeopleFixtures::dependant($group, 'Rafi');
    $current = PeopleFixtures::dependant($group, 'Tuni');
    FlowsFixtures::consent($holder, $current->id);
    $marks = function (User $viewer): array {
        PeopleFixtures::web($viewer);
        [, $props] = PeopleFixtures::page('/app/family');

        return array_map(fn (array $member): array => [$member['consentNeeded'], $member['consentUrl']], array_column($props['groups'][0]['members'], null, 'name'));
    };

    $url = "/app/people/{$due->id}/consents/renew";
    expect($marks($holder))->toBe(['Karim Ali' => [false, null], 'Salma Ali' => [false, null], 'Rafi' => [true, $url], 'Tuni' => [false, null]])
        ->and($marks($helper))->toBe(['Karim Ali' => [false, null], 'Salma Ali' => [false, null], 'Rafi' => [false, null], 'Tuni' => [false, null]]);
    PeopleFixtures::web($holder);
    PeopleFixtures::visit($url)->assertOk();
});

it('asks for the consents of a family once, however many dependants it has', function (): void {
    [$holder, $karim] = PeopleFixtures::patient('Karim Ali');
    $group = PeopleFixtures::group($karim);
    PeopleFixtures::dependant($group, 'Rafi');
    PeopleFixtures::web($holder);
    $count = function (): int {
        $asked = 0;
        DB::listen(function ($query) use (&$asked): void {
            $asked += str_contains($query->sql, '"consent_current"') ? 1 : 0;
        });
        PeopleFixtures::visit('/app/family')->assertOk();

        return $asked;
    };
    $one = $count();
    PeopleFixtures::dependant($group, 'Tuni');
    PeopleFixtures::dependant($group, 'Mitu');
    PeopleFixtures::web($holder);

    // The first listener still counts into its own number: only the new one is read.
    expect($count())->toBe($one);
});
