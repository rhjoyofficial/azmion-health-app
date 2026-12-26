<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Foundation\Actions\RevokeRole;
use Illuminate\Support\Facades\DB;
use Tests\Support\DeletionFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;
use Tests\Support\VaultFixtures;

/*
 * Walk of 26 Dec, M3: an adult with a family share of the health records has the right to read them (plan-WP-18 decision 4), so the
 * Family page and the page of that person lead there. The link stands exactly where the door of the records opens.
 */

beforeEach(function (): void {
    VaultFixtures::boot();
    [$this->reader, , $this->group, $this->child] = RightsFixtures::family();
    [, $this->salma] = PeopleFixtures::patient('Salma Khatun');
    $this->member = PeopleFixtures::adult($this->group, $this->salma);
});

/** The link of the Family page to the records of this person. */
function wsrLink(User $reader, Person $person): ?string
{
    PeopleFixtures::web($reader);
    [, $props] = PeopleFixtures::page('/app/family');

    return collect($props['groups'])->flatMap(fn (array $group): array => $group['members'])->firstWhere('personId', $person->id)['vaultUrl'];
}

it('shows the link on the Family page exactly where the records open', function (array $scopes, string $since, bool $opens): void {
    PeopleFixtures::share($this->salma, $this->reader, $scopes);
    match ($since) {
        'nothing' => null,
        'taken back' => AccessGrant::query()->where('scope', 'vault_all')->update(['revoked_at' => now()]),
        'run out' => AccessGrant::query()->where('scope', 'vault_all')->update(['valid_until' => now()->subMinute()]),
        'not begun' => AccessGrant::query()->where('scope', 'vault_all')->update(['valid_from' => now()->addDay()]),
        'switched off' => DeletionFixtures::off($this->salma),
    };
    $vault = "/app/people/{$this->salma->id}/vault";

    expect(wsrLink($this->reader, $this->salma))->toBe($opens ? $vault : null)
        ->and(app(PersonGuard::class)->basisOf($this->reader, $this->salma->id, Scope::VaultAll) !== null)->toBe($opens);
    PeopleFixtures::visit($vault)->assertStatus($opens ? 200 : 404);
})->with([
    'the records alone' => [['vault_all'], 'nothing', true],
    'the records and the profile' => [['vault_all', 'profile'], 'nothing', true],
    'the profile alone' => [['profile'], 'nothing', false],
    'nothing' => [[], 'nothing', false],
    'taken back' => [['vault_all', 'profile'], 'taken back', false],
    'run out' => [['vault_all', 'profile'], 'run out', false],
    'not begun' => [['vault_all', 'profile'], 'not begun', false],
    'a switched-off person' => [['vault_all', 'profile'], 'switched off', false],
]);

it('shows the link for the dependants of a manager and for the own row, and for nobody after the reader has left', function (): void {
    [, $own] = [null, Person::query()->where('user_id', $this->reader->id)->sole()];
    PeopleFixtures::share($this->salma, $this->reader, ['vault_all']);

    expect(wsrLink($this->reader, $this->child))->toBe("/app/people/{$this->child->id}/vault")
        ->and(wsrLink($this->reader, $own))->toBe("/app/people/{$own->id}/vault")
        // An adult who manages no dependant reads no dependant.
        ->and(FamilyMember::query()->whereKey($this->member->id)->update(['can_manage_dependants' => false]))->toBe(1)
        ->and(wsrLink(User::query()->findOrFail($this->salma->user_id), $this->child))->toBeNull();
});

// Second walk, N5: the head of a family without the family role had the links, and the pages behind them said 404.
it('shows no link to somebody else without the permission the pages ask for, and keeps the own ones', function (): void {
    $own = Person::query()->where('user_id', $this->reader->id)->sole();
    PeopleFixtures::share($this->salma, $this->reader, ['vault_all', 'profile']);
    expect(app(RevokeRole::class)->handle($this->reader, 'FAD'))->toBe(1);
    PeopleFixtures::web($this->reader);
    $members = collect(PeopleFixtures::page('/app/family')[1]['groups'])->flatMap(fn (array $group): array => $group['members'])->keyBy('personId');

    foreach ([$this->child, $this->salma] as $person) {
        expect([$members[$person->id]['vaultUrl'], $members[$person->id]['url']])->toBe([null, null]);
        PeopleFixtures::visit("/app/people/{$person->id}/vault")->assertNotFound();
        PeopleFixtures::visit("/app/people/{$person->id}")->assertNotFound();
    }
    expect([$members[$own->id]['vaultUrl'], $members[$own->id]['url']])->toBe(["/app/people/{$own->id}/vault", "/app/people/{$own->id}"]);
    PeopleFixtures::visit("/app/people/{$own->id}/vault")->assertOk();
});

it('asks the database the same number of questions for one member as for many', function (): void {
    PeopleFixtures::web($this->reader);
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        PeopleFixtures::visit('/app/family')->assertOk();

        return count(DB::getQueryLog());
    };
    $count();
    $few = $count();
    foreach (['Rafi', 'Mitu'] as $name) {
        PeopleFixtures::dependant($this->group, $name);
    }

    expect($count())->toBe($few);
});

it('shows the link on the page of that person too', function (array $scopes, bool $opens): void {
    PeopleFixtures::share($this->salma, $this->reader, $scopes);
    PeopleFixtures::web($this->reader);
    [, $props] = PeopleFixtures::page("/app/people/{$this->salma->id}");

    expect($props['actions']['vault'])->toBe($opens ? "/app/people/{$this->salma->id}/vault" : null);
})->with(['with the records' => [['profile', 'vault_all'], true], 'without' => [['profile'], false]]);

it('leads back to the family from the records of a person who only shares them, and from nobody else', function (): void {
    PeopleFixtures::share($this->salma, $this->reader, ['vault_all']);
    PeopleFixtures::web($this->reader);
    $page = fn (string $url): array => PeopleFixtures::page($url)[1];

    expect($page("/app/people/{$this->salma->id}/vault"))->toMatchArray(['familyUrl' => '/app/family', 'personName' => 'Salma Khatun'])
        ->and($page("/app/people/{$this->child->id}/vault")['familyUrl'])->toBeNull()
        ->and($page('/app/vault')['familyUrl'])->toBeNull();
});
