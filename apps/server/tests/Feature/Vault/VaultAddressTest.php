<?php

declare(strict_types=1);

use App\Modules\Vault\Models\UploadSession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\Support\PeopleFixtures;
use Tests\Support\VaultFixtures;
use Tests\Support\VaultPapers;

/*
 * The pages of the vault write their addresses as plain paths (App\Modules\Vault\Support\VaultAddress). Each must lead to the route
 * it is meant for.
 */

beforeEach(function (): void {
    $this->withoutVite(); // the page files come with the page group
    VaultFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient();
    $this->item = VaultPapers::paper($this->person);
    $this->vault = "/app/people/{$this->person->id}/vault";
    PeopleFixtures::web($this->user);
});

/** The name of the route behind an address. */
function vadRoute(string $method, mixed $url): ?string
{
    expect($url)->toBeString()->toStartWith('/app/people/');

    return Route::getRoutes()->match(Request::create((string) $url, $method))->getName();
}

it('leads from every page to the right place', function (string $page, array $addresses): void {
    $props = PeopleFixtures::page($this->vault.str_replace('{item}', $this->item->id, $page))[1];

    $found = array_map(fn (string $prop, string $method): ?string => vadRoute($method, data_get($props, $prop)), array_column($addresses, 0), array_column($addresses, 1));

    expect($found)->toBe(array_column($addresses, 2));
})->with([
    'the list' => ['', [
        ['addUrl', 'GET', 'app.people.vault.add'], ['timelineUrl', 'GET', 'app.people.vault.timeline'],
        ['own.sharesUrl', 'GET', 'app.people.vault.shares.index'], ['items.data.0.url', 'GET', 'app.people.vault.items.show'],
    ]],
    'a paper' => ['/items/{item}', [
        ['backUrl', 'GET', 'app.people.vault.index'], ['own.change.updateUrl', 'PATCH', 'app.people.vault.items.update'],
        ['own.change.deleteUrl', 'DELETE', 'app.people.vault.items.destroy'], ['own.shareUrl', 'GET', 'app.people.vault.shares.new'],
        ['own.hide.hideUrl', 'POST', 'app.people.hidden-items.store'],
    ]],
    'the add page' => ['/add', [
        ['openUrl', 'POST', 'app.people.vault.uploads.store'], ['saveUrl', 'POST', 'app.people.vault.items.store'], ['backUrl', 'GET', 'app.people.vault.index'],
    ]],
    'the timeline' => ['/timeline', [
        ['backUrl', 'GET', 'app.people.vault.index'], ['entries.data.0.url', 'GET', 'app.people.vault.items.show'],
    ]],
]);

it('tells an opened upload where its pages, its PDF and its end are', function (): void {
    $opened = $this->postJson("{$this->vault}/uploads", ['page_count' => 1, 'from_pdf' => true, 'original_bytes' => 1000])->assertCreated();

    expect(vadRoute('POST', $opened->json('pagesUrl')))->toBe('app.people.vault.uploads.pages.store')
        ->and(vadRoute('POST', $opened->json('originalUrl')))->toBe('app.people.vault.uploads.original.store')
        ->and(vadRoute('DELETE', $opened->json('abandonUrl')))->toBe('app.people.vault.uploads.destroy')
        ->and($opened->json('pagesUrl'))->toContain(UploadSession::query()->sole()->id);
});
