<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PrivacyRule;
use App\Modules\Vault\Models\TimelineEntry;
use App\Modules\Vault\Support\TimelineRef;
use Illuminate\Support\Str;
use Tests\Support\ActingFor;
use Tests\Support\PeopleFixtures;
use Tests\Support\VaultFixtures;
use Tests\Support\VaultPapers;

/*
 * plan-WP-18 decision 24: each line of the timeline is asked for by what it points at, not by its kind, and a hidden record is
 * left out without a word. Whatever the timeline does not know is shown to nobody but the own side.
 */

beforeEach(function (): void {
    $this->withoutVite(); // the page files come with the page group: here the props are what counts
    VaultFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient();
    $this->paper = VaultPapers::paper($this->person, 1, ['kind' => 'prescription', 'title' => 'vault_item']);
    $this->refs = ['vault_item' => $this->paper->id];
    foreach (['consult' => 'consult', 'prescription' => 'prescription', 'service_order' => 'lab_order', 'observation' => 'observation'] as $ref => $kind) {
        $this->refs[$ref] = (string) Str::uuid7();
        TimelineEntry::factory()->create(['person_id' => $this->person->id, 'ref_type' => $ref, 'ref_id' => $this->refs[$ref], 'kind' => $kind, 'title' => $ref]);
    }
});

/** What this reader sees: the title of each line is what it points at. @return list<string> */
function tlsSees(User $reader, Person $person): array
{
    PeopleFixtures::web($reader);
    $titles = array_column(PeopleFixtures::page("/app/people/{$person->id}/vault/timeline")[1]['entries']['data'], 'title');
    sort($titles);

    return $titles;
}

it('knows every word a line may point at', function (): void {
    expect(array_keys($this->refs))->toEqualCanonicalizing(array_column(TimelineRef::cases(), 'value'));
});

it('asks for the scope of what the line points at', function (array $scopes, array $sees): void {
    expect(tlsSees(ActingFor::asCaregiver($this->person, $scopes), $this->person))->toBe($sees);
})->with([
    'the vault alone' => [['vault_all'], ['observation', 'vault_item']],
    'and consults' => [['vault_all', 'consults'], ['consult', 'observation', 'vault_item']],
    'and prescriptions' => [['vault_all', 'prescriptions'], ['observation', 'prescription', 'vault_item']],
    'and bookings' => [['vault_all', 'bookings'], ['observation', 'service_order', 'vault_item']],
]);

it('shows the own side everything', function (): void {
    expect(tlsSees($this->user, $this->person))->toBe(['consult', 'observation', 'prescription', 'service_order', 'vault_item']);
});

it('leaves out a paper that was not uploaded, except for the own side', function (): void {
    VaultPapers::paper($this->person, 1, ['source' => 'system', 'title' => 'a system paper']);
    $adult = PeopleFixtures::patient('Salma Akter');
    PeopleFixtures::adult(PeopleFixtures::group($this->person), $adult[1], manages: false);
    PeopleFixtures::share($this->person, $adult[0], ['vault_all']);

    expect(tlsSees($this->user, $this->person))->toContain('a system paper')
        ->and(tlsSees(ActingFor::asCaregiver($this->person, ['vault_all', 'consults', 'prescriptions', 'bookings']), $this->person))->not->toContain('a system paper')
        ->and(tlsSees($adult[0], $this->person))->toBe(['observation', 'vault_item']);
});

it('leaves out what is hidden from the reader', function (string $type, bool $fromAll): void {
    $caregiver = ActingFor::asCaregiver($this->person, ['vault_all', 'consults', 'prescriptions', 'bookings']);
    $before = tlsSees($caregiver, $this->person);
    PrivacyRule::factory()->create(['person_id' => $this->person->id, 'item_type' => $type, 'item_id' => $this->refs[$type], 'hidden_from_user_id' => $fromAll ? null : $caregiver->id]);

    expect($before)->toContain($type)
        ->and(tlsSees($caregiver, $this->person))->toBe(array_values(array_diff($before, [$type])))
        ->and(tlsSees($this->user, $this->person))->toContain($type);
})->with(['vault_item', 'consult', 'prescription', 'observation'])->with(['from everyone' => [true], 'from this reader' => [false]]);

it('still shows what is hidden from another reader only', function (): void {
    $caregiver = ActingFor::asCaregiver($this->person, ['vault_all']);
    VaultFixtures::hide($this->paper, PeopleFixtures::patient('Jamal Uddin')[0]);

    expect(tlsSees($caregiver, $this->person))->toContain('vault_item');
});
