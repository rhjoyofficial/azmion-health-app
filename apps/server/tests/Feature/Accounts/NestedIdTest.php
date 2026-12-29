<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PrivacyRule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\PeopleFixtures;

/*
 * plan-WP-08 decision 40: a child is found only through its parent. "My own person's id plus a stranger's child id" is a
 * 404 that changes nothing. Group B's routes: the hidden items, the sharing and the access log of a person.
 */

beforeEach(function (): void {
    AccessFixtures::boot();
});

/** @return array{0: User, 1: Person, 2: Person, 3: Person} the caller, their person, their dependant, a stranger's person */
function nidPeople(): array
{
    [$user, $own] = PeopleFixtures::patient('Karim Ali');
    $dependant = PeopleFixtures::dependant(PeopleFixtures::group($own));
    [, $stranger] = PeopleFixtures::patient('Stranger');

    return [$user, $own, $dependant, $stranger];
}

it('finds a hidden item only through its own person', function (string $owner, string $side): void {
    [$caller, $own, $dependant, $stranger] = nidPeople();
    // Also a person the caller manages: the id in the path and the rule must belong together.
    $rule = PrivacyRule::factory()->create(['person_id' => ($owner === 'a stranger' ? $stranger : $dependant)->id, 'item_type' => 'consult']);

    if ($side === 'web') {
        PeopleFixtures::web($caller, stepUp: true);
        // Their own page: back to its list with one sentence, the same for a stranger's id and for one that nobody has (BackToList).
        foreach ([$rule->id, strtolower((string) Str::uuid7())] as $id) {
            PeopleFixtures::form('delete', "/app/people/{$own->id}/hidden-items/{$id}")->assertStatus(303)->assertRedirect("/app/people/{$own->id}/sharing")->assertSessionHasErrors('form');
        }
        PeopleFixtures::form('delete', "/app/people/{$stranger->id}/hidden-items/{$rule->id}")->assertNotFound();
    } else {
        $headers = PeopleFixtures::app($caller, stepUp: true);
        PeopleFixtures::api('DELETE', "/api/v1/profiles/{$own->id}/hidden-items/{$rule->id}", headers: $headers)->assertNotFound();
        PeopleFixtures::api('DELETE', "/api/v1/profiles/{$stranger->id}/hidden-items/{$rule->id}", headers: $headers)->assertNotFound();
    }

    expect(PrivacyRule::query()->whereKey($rule->id)->exists())->toBeTrue()
        ->and(DB::table('audit_logs')->where('subject_id', $rule->id)->count())->toBe(0);
})->with(['a stranger', 'their own dependant'])->with(['web', 'app']);

it('answers the same 404 for a stranger, for nobody and for an id that is none', function (string $method, string $path): void {
    [$caller, , , $stranger] = nidPeople();
    $rule = strtolower((string) Str::uuid7());
    $nobody = strtolower((string) Str::uuid7());
    $form = ['grants' => [], 'item_type' => 'consult', 'item_id' => $rule];
    $grants = AccessGrant::query()->count();

    foreach ([$stranger->id, $nobody, 'karim'] as $id) {
        PeopleFixtures::api($method, '/api/v1/profiles/'.$id.str_replace('RULE', $rule, $path), $form, PeopleFixtures::app($caller, stepUp: true) + ['If-Match' => 'W/"'.str_repeat('0', 32).'"'])->assertNotFound();
        if ($path !== '/access-log') {
            PeopleFixtures::web($caller, stepUp: true);
            $url = '/app/people/'.$id.str_replace('RULE', $rule, $path);
            ($method === 'GET' ? PeopleFixtures::visit($url) : PeopleFixtures::form(strtolower($method), $url, $form))->assertNotFound();
        }
    }

    expect(PrivacyRule::query()->count())->toBe(0)->and(AccessGrant::query()->count())->toBe($grants);
})->with([
    'GET sharing' => ['GET', '/sharing'],
    'PUT sharing' => ['PUT', '/sharing'],
    'POST hidden item' => ['POST', '/hidden-items'],
    'DELETE hidden item' => ['DELETE', '/hidden-items/RULE'],
    'GET access log' => ['GET', '/access-log'],
]);
