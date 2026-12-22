<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Actions\Profile\AddAllergy;
use App\Modules\Accounts\Actions\Profile\AddCondition;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PersonIdentity;
use App\Modules\Foundation\Support\AuthProblem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\PeopleFixtures;

/*
 * Security review RW8A-SEC, words and records: L7 (why a member cannot take the family), L10 (no typed text in the audit
 * log), L12 (an imported row), L13 (a cap on the health lists), L16 (removing a NID), W8A-8 (the live percentage).
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

/** The words of accounts_errors in a language. */
function srdWords(string $key, string $locale): string
{
    return (string) __("accounts_errors.{$key}", [], $locale);
}

/** One plain row of a health list. @return array<string, mixed> */
function srdRow(string $table, Person $person, User $by, int $n): array
{
    return $table === 'person_allergies'
        ? ['person_id' => $person->id, 'substance' => "S{$n}", 'recorded_by' => $by->id, 'source' => 'patient']
        : ['person_id' => $person->id, 'text_enc' => encrypt("C{$n}", false), 'status' => 'active', 'recorded_by' => $by->id];
}

it('does not say why a member cannot take the family', function (): void {
    expect(srdWords('member_holds_family', 'en'))->toBe('This member cannot take over the family now.')
        ->and(srdWords('member_holds_family', 'bn'))->toBe('এই সদস্য এখন পরিবারের দায়িত্ব নিতে পারবেন না।');
});

it('says medical record, not doctor, for an imported row', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $id = DB::table('person_allergies')->insertGetId(['source' => 'import'] + srdRow('person_allergies', $person, $user, 1), 'id');
    PeopleFixtures::web($user);

    $answer = PeopleFixtures::form('delete', "/app/people/{$person->id}/allergies/{$id}");

    expect(PeopleFixtures::errors($answer))->toBe(['form' => srdWords('record_read_only', 'bn')])
        ->and(srdWords('record_read_only', 'en'))->toContain('medical record')->not->toContain('octor')
        ->and(srdWords('record_read_only', 'bn'))->not->toContain('ডাক্তার');
});

it('stores no typed text in the audit reason', function (string $side): void {
    [$user, $holder] = PeopleFixtures::patient('Karim Ali');
    $group = PeopleFixtures::group($holder);
    $child = PeopleFixtures::dependant($group);
    $remove = function (Person $person, array $data) use ($side, $user, $group) {
        if ($side === 'app') {
            return PeopleFixtures::api('DELETE', "/api/v1/profiles/{$person->id}", $data, PeopleFixtures::app($user, stepUp: true));
        }
        PeopleFixtures::web($user, stepUp: true);

        return PeopleFixtures::form('delete', "/app/family/{$group->id}/dependants/{$person->id}", $data, '/app/family');
    };

    $refused = $remove($child, ['reason' => 'Moved to her aunt in Barguna']);
    $side === 'app' ? expect($refused->json('errors'))->toHaveKey('reason') : expect(array_keys(PeopleFixtures::errors($refused)))->toBe(['reason']);
    expect($child->refresh()->deleted_at)->toBeNull();

    foreach (['added_by_mistake', 'no_longer_managed', 'other', null] as $i => $reason) {
        $person = $i === 0 ? $child : PeopleFixtures::dependant($group, "Child {$i}");
        $remove($person, $reason === null ? [] : ['reason' => $reason]);
        expect($person->refresh()->deleted_at)->not->toBeNull();
    }
    expect(array_column(AccessFixtures::audits('dependant.removed'), 'reason'))->toBe(['added_by_mistake', 'no_longer_managed', 'other', null]);
    foreach (['added_by_mistake', 'no_longer_managed', 'other'] as $reason) {
        foreach (['bn', 'en'] as $locale) {
            expect(trans()->hasForLocale("accounts.removal_reason.{$reason}", $locale))->toBeTrue();
        }
    }
})->with(['web', 'app']);

it('refuses one more allergy than the cap', function (string $path, string $table, array $form): void {
    [$user, $person] = PeopleFixtures::patient();
    [$other, $neighbour] = PeopleFixtures::patient('Neighbour');
    $max = $table === 'person_allergies' ? AddAllergy::MAX_ROWS : AddCondition::MAX_ROWS;
    expect($max)->toBe(200);
    DB::table($table)->insert(array_map(fn (int $n): array => srdRow($table, $person, $user, $n), range(1, $max - 1)));
    DB::table($table)->insert(srdRow($table, $neighbour, $other, 1));
    PeopleFixtures::web($user);
    $url = "/app/people/{$person->id}/{$path}";

    PeopleFixtures::form('post', $url, $form)->assertSessionHasNoErrors();
    $answer = PeopleFixtures::form('post', $url, $form);

    expect(PeopleFixtures::errors($answer))->toBe(['form' => srdWords('health_list_full', 'bn')])
        ->and(srdWords('health_list_full', 'en'))->not->toBe('accounts_errors.health_list_full')
        ->and(DB::table($table)->where('person_id', $person->id)->count())->toBe($max);
})->with([
    'allergies' => ['allergies', 'person_allergies', ['substance' => 'Penicillin', 'generic_name' => null, 'reaction' => null, 'severity' => 'mild']],
    'conditions' => ['conditions', 'person_conditions', ['condition' => 'Asthma', 'onset_date' => null, 'status' => 'active']],
]);

it('removes a saved NID on request', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    PersonIdentity::factory()->nid('1990123456789')->create(['person_id' => $person->id, 'address_enc' => 'House 7', 'verified_at' => CarbonImmutable::now(), 'verified_by' => $user->id]);
    $url = "/app/people/{$person->id}/identity";
    $identity = fn (): PersonIdentity => PersonIdentity::query()->where('person_id', $person->id)->sole();

    PeopleFixtures::web($user);
    PeopleFixtures::form('put', $url, ['remove_nid' => true])->assertSessionHas(AuthProblem::FLASH.'.code', 'step_up_required');
    $user->forceFill(['pin_reset_at' => CarbonImmutable::now()->subHour()])->save();
    PeopleFixtures::web($user, stepUp: true);
    PeopleFixtures::form('put', $url, ['remove_nid' => true])->assertSessionHas(AuthProblem::FLASH.'.code', 'cooloff_active');
    $user->forceFill(['pin_reset_at' => null])->save();
    PeopleFixtures::web($user, stepUp: true);

    // Both at once is no clear wish; an empty box still leaves the number alone.
    expect(array_keys(PeopleFixtures::errors(PeopleFixtures::form('put', $url, ['remove_nid' => true, 'nid' => '1234567890']))))->toBe(['nid']);
    PeopleFixtures::form('put', $url, ['nid' => '', 'remove_nid' => false])->assertSessionHasNoErrors();
    expect($identity()->nid_number_enc)->toBe('1990123456789');

    PeopleFixtures::form('put', $url, ['nid' => '', 'remove_nid' => true])->assertStatus(303)->assertSessionHasNoErrors();

    expect($identity()->only(['nid_number_enc', 'nid_hash', 'address_enc', 'verified_at', 'verified_by']))
        ->toBe(['nid_number_enc' => null, 'nid_hash' => null, 'address_enc' => 'House 7', 'verified_at' => null, 'verified_by' => null]);
    $audits = AccessFixtures::audits('identity.saved');
    expect($audits)->toHaveCount(1)
        ->and(array_keys((array) json_decode((string) $audits[0]->after, true)))->toBe(['nid_number_enc'])
        ->and($audits[0]->before.$audits[0]->after)->not->toContain('1990123456789')->not->toContain('6789');
    [, $props] = PeopleFixtures::page('/app/account');
    expect($props['person']['nidMasked'])->toBeNull()->and($props['actions']['showNid'])->toBeNull();

    // Nothing to remove: nothing written, and no try of a number was counted.
    PeopleFixtures::form('put', $url, ['remove_nid' => true])->assertSessionHasNoErrors();
    expect(AccessFixtures::audits('identity.saved'))->toHaveCount(1);
});

it('shows the live percentage beside the missing fields, on the page and in the app (W8A-8)', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $read = function () use ($user, $person): array {
        PeopleFixtures::web($user);
        [, $page] = PeopleFixtures::page('/app/account');
        $headers = PeopleFixtures::app($user);

        return [
            $page['person']['completenessPct'],
            PeopleFixtures::api('GET', '/api/v1/me', headers: $headers)->assertOk()->json('profile.completeness_pct'),
            PeopleFixtures::api('GET', "/api/v1/profiles/{$person->id}", headers: $headers)->assertOk()->json('completeness_pct'),
        ];
    };
    DB::table('persons')->where('id', $person->id)->update(['upazila_id' => null, 'completeness_pct' => 100]);

    $missing = $read();
    expect($missing[0])->toBeLessThan(100)->and(array_unique($missing))->toHaveCount(1);

    DB::table('persons')->where('id', $person->id)->update(['upazila_id' => AccountsFlowsFixtures::upazila(), 'completeness_pct' => 10]);
    expect($read())->toBe([100, 100, 100]);
});
