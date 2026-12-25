<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\Person;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\DeletionFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\VaultFixtures;

/*
 * The menu entry "Health records" of the patient website (plan-WP-18: "a parent picks a child in the person picker and sees the
 * child's vault"). It follows the picked person, and it is not there when that vault would be a 404. The address and the key are
 * read from the JS source, so the menu and the server cannot drift apart.
 */

beforeEach(function (): void {
    VaultFixtures::boot();
});

/** The address and the key of the entry, as the menu has them. @return array{href: string, permission: string} */
function vmeEntry(): array
{
    $source = (string) file_get_contents(resource_path('js/kit/auth/session-timeout-dialog.tsx'));
    expect(preg_match("/\{[^{}]*key: 'vault',[^{}]*\}/", $source, $entry))->toBe(1, 'the patient menu has no entry vault');
    preg_match("/href: '([^']+)'/", $entry[0], $href);
    preg_match("/permission: '([^']+)'/", $entry[0], $permission);

    return ['href' => $href[1] ?? '', 'permission' => $permission[1] ?? ''];
}

/** What the home page tells the menu. @return array{0: list<string>, 1: array<string, mixed>|null} the keys, the picked person */
function vmeShown(): array
{
    app()->forgetScopedInstances();
    $props = PeopleFixtures::visit('/app')->assertOk()->viewData('page')['props'];

    return [$props['auth']['permissions'], $props['pickedPerson']];
}

function vmePick(User $viewer, Person $person): TestResponse
{
    PeopleFixtures::web($viewer);

    return PeopleFixtures::form('post', "/app/people/{$person->id}/pick", [], '/app');
}

/** The answer of the door: may this viewer open the records of this person? */
function vmeOpens(Person $person): bool
{
    app()->forgetScopedInstances();
    $answer = PeopleFixtures::visit("/app/people/{$person->id}/vault");

    return $answer->status() === 200 && $answer->viewData('page')['props']['personName'] === $person->display_name;
}

it('opens the own records of a patient who picked nobody', function (): void {
    [$user, $person] = VaultFixtures::visitor('own');
    PeopleFixtures::web($user);
    ['href' => $href, 'permission' => $key] = vmeEntry();

    [$keys, $picked] = vmeShown();

    expect($keys)->toContain($key)->and($picked)->toBeNull()
        ->and(PeopleFixtures::page($href)[1]['personName'])->toBe($person->display_name);
});

it('says about the picked person what the door of the vault says', function (string $kind, bool $isPicked, bool $opens): void {
    [$viewer, $person] = VaultFixtures::visitor($kind);
    vmePick($viewer, $person)->assertStatus($isPicked || $kind === 'own' ? 303 : 404);

    [$keys, $picked] = vmeShown();

    expect($keys)->toContain(vmeEntry()['permission'])
        ->and($picked['personId'] ?? null)->toBe($isPicked ? $person->id : null)
        ->and($picked['mayReadVault'] ?? null)->toBe($isPicked ? $opens : null)
        ->and(vmeOpens($person))->toBe($opens);
})->with([
    // Nobody is picked while one looks at oneself: the entry leads to the own records.
    'own' => ['own', false, true],
    'family manager' => ['family manager', true, true],
    'caregiver with the right' => ['caregiver with vault_all', true, true],
    'caregiver without it' => ['caregiver with other scopes', true, false],
    // Who only shares with me cannot be picked; their records open from the page of the family.
    'adult who shares' => ['adult with a family share', false, true],
]);

it('leads to a page that is not there when the right ends while the page is open, and is gone on the next page', function (string $how): void {
    [$viewer, $person] = VaultFixtures::visitor($how === 'the right' ? 'caregiver with vault_all' : 'family manager');
    vmePick($viewer, $person)->assertStatus(303);
    expect(vmeShown()[1]['mayReadVault'])->toBeTrue()->and(vmeOpens($person))->toBeTrue();

    $how === 'the right'
        ? AccessGrant::query()->where('person_id', $person->id)->where('scope', 'vault_all')->update(['revoked_at' => CarbonImmutable::now()])
        : DeletionFixtures::off($person, $viewer);

    expect(vmeOpens($person))->toBeFalse()
        ->and(vmeShown()[1]['mayReadVault'] ?? null)->toBe($how === 'the right' ? false : null);
})->with(['the right', 'the whole person: switched off']);

it('asks the database nothing more for it', function (): void {
    [$viewer, $person] = VaultFixtures::visitor('family manager');
    vmePick($viewer, $person)->assertStatus(303);
    app()->forgetScopedInstances();
    $asked = 0;
    DB::listen(function (QueryExecuted $query) use (&$asked, $person): void {
        $asked += (int) (str_contains($query->sql, 'manages_removed') && in_array($person->id, $query->bindings, true));
    });

    PeopleFixtures::visit('/app/caregivers')->assertOk();

    // One question names the bar and the menu entry together.
    expect($asked)->toBe(1);
});
