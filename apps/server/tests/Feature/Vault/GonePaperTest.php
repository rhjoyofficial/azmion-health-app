<?php

declare(strict_types=1);

use App\Core\Ui\Words;
use App\Modules\Accounts\Models\PrivacyRule;
use App\Modules\Vault\Models\VaultItem;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\PeopleFixtures;
use Tests\Support\VaultFixtures;

/*
 * Walk of 26 Dec, L2: a button of an old page on a paper that is deleted meanwhile (Back, a second tab) ended on the bare page
 * "ERROR 404" or on an empty form without a word. It leads to the list of the papers, with one sentence.
 */

beforeEach(function (): void {
    $this->clock = VaultFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient();
    $this->vault = "/app/people/{$this->person->id}/vault";
    $this->item = VaultFixtures::item($this->person, ['title' => 'Blood test']);
    $this->page = "{$this->vault}/items/{$this->item->id}";
    $this->gone = fn (): int => VaultItem::query()->whereKey($this->item->id)->update(['status' => 'deleted', 'deleted_at' => $this->clock->now()]);
    PeopleFixtures::web($this->user, stepUp: true);
});

function gopToTheList(TestResponse $answer): void
{
    $answer->assertStatus(303)->assertRedirect(test()->vault);
    expect(PeopleFixtures::errors($answer))->toBe(['form' => Words::get('vault_errors.paper_gone')]);
}

it('leads to the list with one sentence when a button is pressed on a paper that is gone', function (string $button): void {
    ($this->gone)();
    $hidden = "/app/people/{$this->person->id}/hidden-items";
    $hide = ['item_type' => 'vault_item', 'item_id' => $this->item->id];

    gopToTheList(match ($button) {
        'hide' => PeopleFixtures::form('post', $hidden, $hide, $this->page),
        'change' => PeopleFixtures::form('patch', $this->page, ['title' => 'New', 'kind' => 'report', 'occurred_on' => '2027-01-10', 'version' => 'v'], $this->page),
        'delete' => PeopleFixtures::form('delete', $this->page, ['version' => 'v'], $this->page),
        'open' => $this->get($this->page, ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest']),
        'share' => $this->get("{$this->vault}/shares/new?item={$this->item->id}", ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest']),
    });
    expect(PrivacyRule::query()->count())->toBe(0);
})->with(['hide', 'change', 'delete', 'open', 'share']);

it('says the same of a paper that is hidden from the reader, of a stranger and of nobody', function (): void {
    [$adult, $person] = VaultFixtures::visitor('adult with a family share');
    $hidden = VaultFixtures::item($person);
    VaultFixtures::hide($hidden, $adult);
    PeopleFixtures::web($adult);
    $list = "/app/people/{$person->id}/vault";

    foreach ([$hidden->id, $this->item->id, (string) Str::uuid7()] as $id) {
        app()->forgetScopedInstances();
        $answer = $this->get("{$list}/items/{$id}", ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest']);
        $answer->assertStatus(303)->assertRedirect($list);
        expect(PeopleFixtures::errors($answer))->toBe(['form' => Words::get('vault_errors.paper_gone')]);
    }
});

it('keeps the 404 for the page that asks for fresh links, for an address that is typed and for somebody else\'s records', function (): void {
    ($this->gone)();
    $inertia = ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest'];

    // The page itself says then that the paper is no longer open.
    $this->get($this->page, $inertia + ['X-Inertia-Partial-Component' => 'patient/vault/item', 'X-Inertia-Partial-Data' => 'pages'])->assertNotFound();
    PeopleFixtures::visit($this->page)->assertNotFound();
    PeopleFixtures::web(PeopleFixtures::patient('Kamal Hossain')[0]);
    app()->forgetScopedInstances();
    $this->get($this->page, $inertia)->assertNotFound();
});

it('answers the app with the code', function (): void {
    ($this->gone)();

    PeopleFixtures::api('post', "/api/v1/profiles/{$this->person->id}/hidden-items", ['item_type' => 'vault_item', 'item_id' => $this->item->id], PeopleFixtures::app($this->user))
        ->assertNotFound()->assertJsonPath('code', 'paper_gone');
    expect(PrivacyRule::query()->count())->toBe(0);
});

it('makes the browser forget the page of a paper that was just deleted', function (): void {
    $version = PeopleFixtures::page($this->page)[1]['own']['change']['version'];
    PeopleFixtures::form('delete', $this->page, ['version' => $version], $this->page)->assertRedirect($this->vault);

    expect(PeopleFixtures::visit($this->vault)->viewData('page')['clearHistory'] ?? false)->toBeTrue()
        ->and(PeopleFixtures::visit($this->vault)->viewData('page')['clearHistory'] ?? false)->toBeFalse();
});

it('leads "Show again" on a hiding that is gone back to Privacy and sharing', function (): void {
    PeopleFixtures::form('delete', "/app/people/{$this->person->id}/hidden-items/".Str::uuid7(), [], $this->page)
        ->assertStatus(303)->assertRedirect("/app/people/{$this->person->id}/sharing")->assertSessionHasErrors('form');
});
