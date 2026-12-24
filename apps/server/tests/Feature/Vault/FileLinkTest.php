<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Actions\Access\HideItem;
use App\Modules\Accounts\Actions\Access\RevokeAccess;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Support\ItemPages;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\ActingFor;
use Tests\Support\ContentFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\VaultFixtures;
use Tests\Support\VaultPapers;

/*
 * plan-WP-18 decisions 14 and 43: a link to a picture dies with its reason. The links here are the ones a page or the app really
 * gave the reader, and each is opened once while the reason stands, so a later no is about the reason.
 */

beforeEach(function (): void {
    $this->withoutVite(); // the page files come with the page group: here the props are what counts
    $this->clock = VaultFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient();
    $this->item = VaultPapers::paper($this->person, 1, ['original_file_id' => VaultPapers::file($this->person->id, 'the pdf', 'application/pdf')->id], withBytes: true);
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

/** The picture link on the page this reader sees now. */
function flkLink(User $reader, VaultItem $item): string
{
    PeopleFixtures::web($reader);

    return (string) PeopleFixtures::page("/app/people/{$item->person_id}/vault/items/{$item->id}")[1]['pages'][0]['url'];
}

function flkOpen(User $reader, string $url): TestResponse
{
    PeopleFixtures::web($reader);

    return PeopleFixtures::visit($url);
}

it('opens the picture and the original PDF from the page', function (): void {
    $link = flkLink($this->user, $this->item);
    $original = (string) PeopleFixtures::page("/app/people/{$this->person->id}/vault/items/{$this->item->id}")[1]['own']['original']['url'];

    expect(flkOpen($this->user, $link)->assertOk()->streamedContent())->toStartWith('page 1')
        ->and(flkOpen($this->user, $original)->assertOk()->streamedContent())->toBe('the pdf')
        ->and((string) flkOpen($this->user, $link)->headers->get('Cache-Control'))->toContain('no-store');
});

it('is a 403 once its minutes are over, when it was changed, or when it names another file', function (): void {
    $link = flkLink($this->user, $this->item);
    $second = VaultPapers::paper($this->person, 1, withBytes: true);

    flkOpen($this->user, $link.'0')->assertForbidden();
    flkOpen($this->user, str_replace($this->item->file_id, $second->file_id, $link))->assertForbidden();
    $this->clock->advance('6 minutes');
    flkOpen($this->user, $link)->assertForbidden();
});

it('opens for nobody who is signed out', function (): void {
    $link = flkLink($this->user, $this->item);
    app('auth')->forgetGuards();
    $this->flushSession();
    app()->forgetScopedInstances();

    expect($this->get($link)->status())->toBe(302);
});

it('says nothing to another signed-in person who got hold of it', function (): void {
    $link = flkLink($this->user, $this->item);

    flkOpen(PeopleFixtures::patient('Kamal Hossain')[0], $link)->assertNotFound();
});

it('ends for a caregiver and a family adult with the right to the vault, and with the paper', function (string $kind, Closure $end): void {
    [$reader, $person] = VaultFixtures::visitor($kind);
    $item = VaultPapers::paper($person, 1, withBytes: true);
    $link = flkLink($reader, $item);
    flkOpen($reader, $link)->assertOk();

    $end($person, $item, $reader);

    flkOpen($reader, $link)->assertNotFound();
})->with(['caregiver with vault_all', 'adult with a family share'])->with([
    'the right was taken back' => [function (Person $person, VaultItem $item, User $reader): void {
        AccessGrant::query()->where('person_id', $person->id)->where('grantee_id', $reader->id)->where('scope', 'vault_all')->get()
            ->each(fn (AccessGrant $grant) => app(RevokeAccess::class)->handle(null, $grant, 'Test'));
    }],
    'the paper was hidden from everyone' => [fn (Person $person, VaultItem $item) => app(HideItem::class)->handle(User::query()->findOrFail($person->user_id), $person->id, 'vault_item', $item->id)],
    'the paper was hidden from this reader' => [fn (Person $person, VaultItem $item, User $reader) => VaultFixtures::hide($item, $reader)],
    'the paper was deleted' => [fn (Person $person, VaultItem $item) => $item->update(['status' => 'deleted', 'deleted_at' => now()])],
    'the account was switched off' => [fn (Person $person) => DeletionFixtures::off($person)],
    'the person was erased' => [fn (Person $person) => DB::table('persons')->where('id', $person->id)->update(['erased_at' => now()])],
]);

it('ends for a parent when the child leaves their records', function (): void {
    [$parent, $child] = VaultFixtures::visitor('family manager');
    $item = VaultPapers::paper($child, 1, withBytes: true);
    $link = flkLink($parent, $item);
    flkOpen($parent, $link)->assertOk();

    DB::table('persons')->where('id', $child->id)->update(['deleted_at' => now()]);

    flkOpen($parent, $link)->assertNotFound();
});

it('gives the original PDF to nobody but the own side, also with a link of the own side', function (): void {
    $caregiver = ActingFor::asCaregiver($this->person, ['vault_all']);
    $original = (string) app(ItemPages::class)->originalLink($this->item, 'app.vault.files.show');

    flkOpen($caregiver, $original)->assertNotFound();
});

it('ends for the doctor with the share: stopped, over, hidden, deleted', function (Closure $end): void {
    [$doctor, $doctorId] = VaultFixtures::doctor();
    $grant = VaultFixtures::shareWithDoctor($this->item, $doctorId, $this->clock->now()->addMinutes(2));
    $link = app(ItemPages::class)->links($this->item, 'console.vault.files.show')[0]['url'];
    $open = function () use ($doctor, $link): TestResponse {
        app('auth')->forgetGuards();
        $session = FlowsFixtures::webSession($doctor, Surface::Console);
        app()->forgetScopedInstances();

        return $this->actingAs($doctor)->withSession($session)->get($link);
    };
    $open()->assertOk();

    $end->call($this, $grant);

    $open()->assertNotFound();
})->with([
    'stopped' => [fn (string $grant) => app(RevokeAccess::class)->handle(null, AccessGrant::query()->findOrFail($grant), 'Test')],
    // The link itself lives for minutes more.
    'over' => [fn () => $this->clock->advance('2 minutes')],
    'hidden' => [fn () => VaultFixtures::hide($this->item)],
    'deleted' => [fn () => $this->item->update(['status' => 'deleted', 'deleted_at' => now()])],
]);

it('works the same way in the app', function (): void {
    $caregiver = ActingFor::asCaregiver($this->person, ['vault_all']);
    $headers = PeopleFixtures::app($caregiver);
    $link = (string) PeopleFixtures::api('GET', "/api/v1/profiles/{$this->person->id}/vault-items/{$this->item->id}/pages", [], $headers)->assertOk()->json('data.0.url');
    expect($link)->toContain('/api/v1/vault/files/');
    PeopleFixtures::api('GET', $link, [], $headers)->assertOk();

    VaultFixtures::hide($this->item);

    PeopleFixtures::api('GET', $link, [], $headers)->assertNotFound();
});
