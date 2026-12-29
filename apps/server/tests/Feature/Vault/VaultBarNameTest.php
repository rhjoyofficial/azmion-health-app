<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Vault\Support\VaultPages;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Support\PeopleFixtures;
use Tests\Support\VaultFixtures;

/*
 * Whose name stands in the bar "acting for" on the pages of the health records: the person of the PAGE, from the server, and never
 * the one picked on the home page. A page with the papers of one child under a bar that names the other ends in a paper that is
 * saved for the wrong person, and the person of a paper can never be changed (plan-WP-18 decision 18).
 */

beforeEach(function (): void {
    VaultFixtures::boot();
});

/** The pages of one person's records, by the name of their component. @return array<string, string> */
function vbnPages(Person $person): array
{
    $vault = "/app/people/{$person->id}/vault";
    $item = VaultFixtures::item($person);

    return ['index' => $vault, 'item' => "{$vault}/items/{$item->id}", 'add' => "{$vault}/add", 'timeline' => "{$vault}/timeline",
        'shares' => "{$vault}/shares", 'share-new' => "{$vault}/shares/new"];
}

/** What the server sends for the bar and for the page. @return array{0: string, 1: mixed, 2: string} component, bar, person of the page */
function vbnShown(string $url): array
{
    [$component, $props] = PeopleFixtures::page($url);

    return [$component, array_key_exists('barName', $props) ? $props['barName'] : 'no barName', $props['personName']];
}

/** @return array{0: User, 1: Person, 2: Person, 3: Person} the parent, their person, and two children; the second is picked */
function vbnFamily(): array
{
    [$parent, $own] = PeopleFixtures::patient();
    $group = PeopleFixtures::group($own);
    $child = PeopleFixtures::dependant($group, 'Tuni');
    $picked = PeopleFixtures::dependant($group, 'Rafi');
    PeopleFixtures::web($parent);
    PeopleFixtures::form('post', "/app/people/{$picked->id}/pick", [], '/app')->assertStatus(303);
    expect(PeopleFixtures::visit('/app')->viewData('page')['props']['pickedPerson']['name'])->toBe('Rafi');

    return [$parent, $own, $child, $picked];
}

it('names the child of the page while the other child is picked', function (string $page): void {
    [, , $child] = vbnFamily();

    expect(vbnShown(vbnPages($child)[$page]))->toBe(["patient/vault/{$page}", 'Tuni', 'Tuni']);
})->with(['index', 'item', 'add', 'timeline', 'shares', 'share-new']);

it('names nobody on the own records while a child is picked', function (string $page): void {
    [, $own] = vbnFamily();

    expect(vbnShown(vbnPages($own)[$page]))->toBe(["patient/vault/{$page}", null, 'Rahima Begum']);
})->with(['index', 'item', 'add', 'timeline', 'shares', 'share-new']);

it('names nobody on the own records opened without an id', function (): void {
    vbnFamily();

    expect(vbnShown('/app/vault'))->toBe(['patient/vault/index', null, 'Rahima Begum']);
});

it('names the person for a caregiver, picked or not', function (string $page): void {
    [$caregiver, $person] = VaultFixtures::visitor('caregiver with vault_all');
    PeopleFixtures::web($caregiver);

    expect(vbnShown(vbnPages($person)[$page]))->toBe(["patient/vault/{$page}", 'Rahima Begum', 'Rahima Begum']);
})->with(['index', 'item', 'add', 'timeline']);

it('names nobody for an adult who only reads what was shared: they act for nobody', function (string $page): void {
    [$adult, $person] = VaultFixtures::visitor('adult with a family share');
    PeopleFixtures::web($adult);

    expect(vbnShown(vbnPages($person)[$page]))->toBe(["patient/vault/{$page}", null, 'Rahima Begum']);
})->with(['index', 'item', 'timeline']);

it('takes the name from what the door has found and asks the database nothing', function (): void {
    [, , $child] = vbnFamily();
    PeopleFixtures::visit("/app/people/{$child->id}/vault")->assertOk();
    $request = app('request');
    DB::flushQueryLog();
    DB::enableQueryLog();

    expect($request)->toBeInstanceOf(Request::class)
        ->and(VaultPages::barName($request))->toBe('Tuni')
        ->and(DB::getQueryLog())->toBe([]);
});
