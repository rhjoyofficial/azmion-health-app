<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PersonIdentity;
use App\Modules\Accounts\Support\NidNumber;
use App\Modules\Foundation\Support\AuthProblem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\ActingFor;
use Tests\Support\PeopleFixtures;

/*
 * plan-WP-08 decision 7: the NID and the address live only in person_identities, encrypted; own and family manager only;
 * saving needs a fresh step-up and no PIN-reset cool-off; each try of a NID is counted; a number held by another person
 * is refused in words that name nobody; the whole number leaves the server only for "show".
 */

const IDT_NID = '1990123456789';

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

function idtIdentity(Person $person): ?PersonIdentity
{
    return PersonIdentity::query()->where('person_id', $person->id)->first();
}

/** A holder and their dependant. @return array{0: User, 1: Person, 2: Person} */
function idtFamily(): array
{
    [$user, $holder] = PeopleFixtures::patient('Karim Ali');

    return [$user, $holder, PeopleFixtures::dependant(PeopleFixtures::group($holder))];
}

it('reads a NID as typed: Latin or Bangla digits, 10, 13 or 17 long', function (string $typed, ?string $digits): void {
    expect(NidNumber::tryParse($typed))->toBe($digits);
})->with([
    'smart card' => ['1234567890', '1234567890'],
    '13 digits' => ['1234567890123', '1234567890123'],
    '17 digits' => ['19901234567890123', '19901234567890123'],
    'Bangla digits' => ['১২৩৪৫৬৭৮৯০', '1234567890'],
    'typed in groups' => ['123 456-7890', '1234567890'],
    '9 digits' => ['123456789', null],
    '12 digits' => ['123456789012', null],
    'a letter' => ['12345678A0', null],
    'empty' => ['', null],
]);

it('saves the NID and the address encrypted, with the blind index, and clears an earlier verification', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    PersonIdentity::factory()->create(['person_id' => $person->id, 'verified_at' => CarbonImmutable::now()->subDay(), 'verified_by' => $user->id]);
    PeopleFixtures::web($user, stepUp: true);

    PeopleFixtures::form('put', "/app/people/{$person->id}/identity", ['nid' => '১৯৯০ ১২৩৪ ৫৬৭৮৯', 'address' => ' House 7, Barguna '])
        ->assertStatus(303)->assertSessionHasNoErrors();

    $row = idtIdentity($person);
    $raw = DB::table('person_identities')->where('person_id', $person->id)->first();
    expect($row->nid_number_enc)->toBe(IDT_NID)
        ->and($row->nid_hash)->toBe(BlindIndex::of(BlindIndex::NID, IDT_NID))
        ->and($row->address_enc)->toBe('House 7, Barguna')
        ->and($row->verified_at)->toBeNull()
        ->and($row->verified_by)->toBeNull()
        ->and((string) $raw->nid_number_enc)->not->toContain(IDT_NID)
        ->and((string) $raw->address_enc)->not->toContain('Barguna');

    $audit = AccessFixtures::audits('identity.saved');
    expect($audit)->toHaveCount(1)
        ->and($audit[0]->after)->not->toContain(IDT_NID)->not->toContain('Barguna');
});

it('leaves the NID alone when none is typed, and clears an address sent empty', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    PersonIdentity::factory()->nid(IDT_NID)->create(['person_id' => $person->id]);
    PeopleFixtures::web($user, stepUp: true);

    PeopleFixtures::form('put', "/app/people/{$person->id}/identity", ['nid' => '', 'address' => ''])->assertSessionHasNoErrors();

    expect(idtIdentity($person)->nid_number_enc)->toBe(IDT_NID)->and(idtIdentity($person)->address_enc)->toBeNull();
});

it('refuses a wrong NID or a long address on its field', function (array $data, string $field): void {
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::web($user, stepUp: true);

    $answer = PeopleFixtures::form('put', "/app/people/{$person->id}/identity", $data);

    expect(array_keys(PeopleFixtures::errors($answer)))->toBe([$field])->and(idtIdentity($person))->toBeNull();
})->with([
    'short NID' => [['nid' => '12345'], 'nid'],
    'a list as NID' => [['nid' => ['1234567890']], 'nid'],
    'long address' => [['address' => str_repeat('a', 301)], 'address'],
]);

it('needs a fresh step-up and no PIN-reset cool-off', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::web($user);
    PeopleFixtures::form('put', "/app/people/{$person->id}/identity", ['nid' => IDT_NID])
        ->assertStatus(303)->assertSessionHas(AuthProblem::FLASH.'.code', 'step_up_required');

    $user->forceFill(['pin_reset_at' => CarbonImmutable::now()->subHour()])->save();
    PeopleFixtures::web($user, stepUp: true);
    PeopleFixtures::form('put', "/app/people/{$person->id}/identity", ['nid' => IDT_NID])
        ->assertStatus(303)->assertSessionHas(AuthProblem::FLASH.'.code', 'cooloff_active');

    expect(idtIdentity($person))->toBeNull();
});

it('refuses a NID another person holds with one generic message, and never a 500', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    [, $other] = PeopleFixtures::patient('Other Person');
    PersonIdentity::factory()->nid(IDT_NID)->create(['person_id' => $other->id]);
    PeopleFixtures::web($user, stepUp: true);

    $answer = PeopleFixtures::form('put', "/app/people/{$person->id}/identity", ['nid' => IDT_NID, 'address' => 'House 9']);

    expect(PeopleFixtures::errors($answer))->toBe(['nid' => __('accounts_errors.nid_unavailable')])
        ->and(idtIdentity($person))->toBeNull()
        ->and(AccessFixtures::audits('identity.saved'))->toBe([]);
});

it('counts every try of a NID, taken or refused, and at the limit refuses, audits and flags the account once', function (): void {
    app(SettingsService::class)->asSystem()->set('rate_limits.nid_save', [2, 60], SettingScope::global(), 'Test');
    [$user, $person] = PeopleFixtures::patient();
    [, $other] = PeopleFixtures::patient('Other Person');
    PersonIdentity::factory()->nid('1111111111')->create(['person_id' => $other->id]);
    PeopleFixtures::web($user, stepUp: true);
    $save = fn (array $data) => PeopleFixtures::form('put', "/app/people/{$person->id}/identity", $data);

    $save(['nid' => '1111111111']);
    $save(['address' => 'An address alone is no try']);
    $save(['nid' => IDT_NID])->assertSessionHasNoErrors();
    expect(idtIdentity($person)->nid_number_enc)->toBe(IDT_NID);

    foreach ([1, 2] as $again) {
        $refused = $save(['nid' => '2222222222']);
        expect(array_keys(PeopleFixtures::errors($refused)))->toBe(['nid']);
    }

    $signals = DB::table('fraud_signals')->get();
    expect(idtIdentity($person)->nid_number_enc)->toBe(IDT_NID)
        ->and(AccessFixtures::audits('identity.nid_limit_hit'))->toHaveCount(1)
        ->and($signals)->toHaveCount(1)
        ->and($signals[0]->signal)->toBe('other')
        ->and($signals[0]->subject_type)->toBe('users')
        ->and($signals[0]->subject_id)->toBe($user->id)
        ->and(json_decode($signals[0]->details, true))->toBe(['kind' => 'nid_tries'])
        ->and($signals[0]->amount)->toBe(3)
        ->and($signals[0]->score)->toBe(50)
        ->and($signals[0]->status)->toBe('open');

    // The count is per account and ends with its window.
    $this->travel(61)->minutes();
    $this->clock->advance('61 minutes');
    PeopleFixtures::web($user, stepUp: true);
    $save(['nid' => '2222222222'])->assertSessionHasNoErrors();
    expect(idtIdentity($person)->nid_number_enc)->toBe('2222222222');
});

it('counts the tries of thirty days, so that one decision does not silence a login that goes on', function (): void {
    app(SettingsService::class)->asSystem()->set('rate_limits.nid_save', [2, 60], SettingScope::global(), 'Test');
    [$user, $person] = PeopleFixtures::patient();
    $day = function (int $tries) use ($user, $person): void {
        PeopleFixtures::web($user, stepUp: true);
        for ($i = 0; $i < $tries; $i++) {
            PeopleFixtures::form('put', "/app/people/{$person->id}/identity", ['nid' => '2222222222']);
        }
        $this->travel(2)->hours();
        $this->clock->advance('2 hours');
    };
    $lines = fn (): array => DB::table('fraud_signals')->orderBy('created_at')->orderBy('id')->get(['status', 'amount', 'times'])->map(static fn (object $line): array => array_values((array) $line))->all();

    $day(4);
    expect($lines())->toBe([['open', 3, 1]]);
    DB::table('fraud_signals')->update(['status' => 'dismissed', 'reviewed_at' => $this->clock->now(), 'decided_note' => 'A new card, typed wrong', 'quiet_until' => $this->clock->now()->addDays(90)]);
    $day(3);
    expect($lines())->toBe([['dismissed', 3, 1], ['open', 7, 1]]);

    // In one go a hundred tries are more than one line says at the first of them, and less than a write for each.
    $day(9);
    expect($lines()[1])->toBe(['open', 16, 5]);

    $this->travel(31)->days();
    $this->clock->advance('31 days');
    $day(3);
    expect($lines()[1][1])->toBe(3);
});

it('answers a JSON call over the limit with 429 and the code', function (): void {
    app(SettingsService::class)->asSystem()->set('rate_limits.nid_save', [1, 60], SettingScope::global(), 'Test');
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::web($user, stepUp: true);
    $this->putJson("/app/people/{$person->id}/identity", ['nid' => IDT_NID]);
    app()->forgetScopedInstances();

    $this->putJson("/app/people/{$person->id}/identity", ['nid' => IDT_NID])->assertStatus(429)->assertJsonPath('code', 'nid_limit');
});

it('shows the whole NID once on "show", never cached, and logs the read only for another person', function (): void {
    [$user, $holder, $child] = idtFamily();
    PersonIdentity::factory()->nid('1234567890')->create(['person_id' => $holder->id]);
    PersonIdentity::factory()->nid(IDT_NID)->create(['person_id' => $child->id]);
    PeopleFixtures::web($user);

    $own = PeopleFixtures::visit("/app/people/{$holder->id}/identity")->assertOk()->assertExactJson(['nid' => '1234567890']);
    expect($own->headers->get('Cache-Control'))->toContain('no-store')
        ->and(DB::table('access_logs')->count())->toBe(0);

    PeopleFixtures::visit("/app/people/{$child->id}/identity")->assertOk()->assertExactJson(['nid' => IDT_NID]);
    $read = DB::table('access_logs')->sole();
    expect($read->person_id)->toBe($child->id)->and($read->subject_type)->toBe('person_identities')->and($read->basis)->toBe('acting_for');

    // On the pages the number stays masked.
    [, $props] = PeopleFixtures::page("/app/people/{$child->id}");
    expect($props['person']['nidMasked'])->toBe('*********6789')
        ->and($props['actions']['showNid'])->toBe("/app/people/{$child->id}/identity")
        ->and((string) json_encode($props))->not->toContain(IDT_NID);
});

it('answers null when no NID is saved', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::web($user);

    PeopleFixtures::visit("/app/people/{$person->id}/identity")->assertOk()->assertExactJson(['nid' => null]);
});

it('lets a family manager save for a dependant, and audits who was acted for', function (): void {
    [$user, , $child] = idtFamily();
    PeopleFixtures::web($user, stepUp: true);

    PeopleFixtures::form('put', "/app/people/{$child->id}/identity", ['nid' => IDT_NID])->assertSessionHasNoErrors();

    expect(idtIdentity($child)->nid_number_enc)->toBe(IDT_NID);
    ActingFor::assertAuditedActingFor($child->id, 'identity.saved');
});

it('is closed to every caregiver, whatever the scopes', function (string $method): void {
    [, $person] = PeopleFixtures::patient();
    PersonIdentity::factory()->nid(IDT_NID)->create(['person_id' => $person->id]);
    $caregiver = ActingFor::asCaregiver($person, ['act_for', 'prescriptions', 'consults', 'vault_all']);
    PeopleFixtures::web($caregiver, stepUp: true);
    $url = "/app/people/{$person->id}/identity";

    ($method === 'get' ? PeopleFixtures::visit($url) : PeopleFixtures::form('put', $url, ['nid' => '2222222222']))->assertNotFound();
    expect(idtIdentity($person)->nid_number_enc)->toBe(IDT_NID);
})->with(['get', 'put']);
