<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Models\VaultItemPage;
use App\Modules\Vault\Support\ItemPages;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\ContentFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\VaultFixtures;

/*
 * plan-WP-18 decision 14: the pictures of an item and its kept original PDF. A link is short, signed and names one file; the
 * item's own rule is asked again on every fetch.
 */

beforeEach(function (): void {
    $this->clock = VaultFixtures::boot();
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

/** An uploaded paper of two pages with its original PDF, all three with their bytes. */
function vfItem(string $personId, User $uploader): VaultItem
{
    $keep = fn (string $bytes, string $mime): StoredFile => app(FileStore::class)
        ->storeGenerated(ObjectPath::vaultPage($personId), $bytes, $mime, null, $personId, $uploader->id);
    $files = [$keep('page one', 'image/jpeg'), $keep('page two', 'image/jpeg')];
    $item = VaultItem::factory()->create([
        'person_id' => $personId, 'uploaded_by' => $uploader->id, 'file_id' => $files[0]->id,
        'original_file_id' => $keep('the pdf', 'application/pdf')->id,
    ]);
    foreach (array_reverse($files, true) as $index => $file) {
        VaultItemPage::factory()->create(['upload_session_id' => null, 'vault_item_id' => $item->id, 'page_no' => $index + 1, 'file_id' => $file->id]);
    }

    return $item;
}

/** What this visitor gets for a link of this surface. */
function vfOpen(User $viewer, string $surface, string $url): TestResponse
{
    app()->forgetScopedInstances();
    if ($surface === 'patient app' || $surface === 'doctor app') {
        [$token] = FlowsFixtures::appToken($viewer, $surface === 'doctor app' ? Surface::DoctorApp : Surface::PatientApp);

        return PeopleFixtures::api('GET', $url, [], ['Authorization' => 'Bearer '.$token]);
    }
    app('auth')->forgetGuards();
    $session = FlowsFixtures::webSession($viewer, $surface === 'website' ? Surface::PatientWeb : Surface::Console);

    return test()->actingAs($viewer)->withSession($session)->get($url);
}

it('links the pages in reading order, and the original PDF apart', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $item = vfItem($person->id, $user);
    $pages = app(ItemPages::class);

    $links = $pages->links($item, 'app.vault.files.show');

    expect(array_column($links, 'page'))->toBe([1, 2])
        ->and(array_keys($links[0]))->toBe(['page', 'width', 'height', 'url'])
        ->and(vfOpen($user, 'website', $links[0]['url'])->assertOk()->streamedContent())->toBe('page one')
        ->and(vfOpen($user, 'website', $links[1]['url'])->assertOk()->streamedContent())->toBe('page two')
        ->and(vfOpen($user, 'website', (string) $pages->original($item, 'app.vault.files.show')['url'])->assertOk()->streamedContent())->toBe('the pdf')
        ->and($pages->original(VaultFixtures::item($person), 'app.vault.files.show'))->toBe(['url' => null]);
});

it('leaves out a page whose file is deleted', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $item = vfItem($person->id, $user);
    app(FileStore::class)->delete(StoredFile::query()->findOrFail($item->file_id), 'test');

    expect(array_column(app(ItemPages::class)->links($item, 'app.vault.files.show'), 'page'))->toBe([2]);
});

it('shows a page to every reader, the original PDF to the own side only, on the website and in the app', function (string $kind, int $page, int $original): void {
    [$viewer, $person] = VaultFixtures::visitor($kind);
    $item = vfItem($person->id, $viewer);

    foreach (['website' => 'app.vault.files.show', 'patient app' => 'api.vault.files.show'] as $surface => $route) {
        vfOpen($viewer, $surface, app(ItemPages::class)->links($item, $route)[0]['url'])->assertStatus($page);
        vfOpen($viewer, $surface, (string) app(ItemPages::class)->original($item, $route)['url'])->assertStatus($original);
    }
})->with([
    'own' => ['own', 200, 200],
    'family manager' => ['family manager', 200, 200],
    'caregiver with vault_all' => ['caregiver with vault_all', 200, 404],
    'caregiver with other scopes' => ['caregiver with other scopes', 404, 404],
    'adult with a family share' => ['adult with a family share', 200, 404],
    'stranger' => ['stranger', 404, 404],
]);

it('shows a doctor the pages of a shared item while the share lives, and never the original PDF', function (string $surface, string $route): void {
    [$user, $person] = PeopleFixtures::patient();
    $item = vfItem($person->id, $user);
    [$doctor, $doctorId] = VaultFixtures::doctor();
    $page = fn (): string => app(ItemPages::class)->links($item, $route)[0]['url'];

    vfOpen($doctor, $surface, $page())->assertNotFound();
    $grant = VaultFixtures::shareWithDoctor($item, $doctorId);
    expect(vfOpen($doctor, $surface, $page())->assertOk()->streamedContent())->toBe('page one');
    vfOpen($doctor, $surface, (string) app(ItemPages::class)->original($item, $route)['url'])->assertNotFound();

    // The link that was handed out before the stop is dead too.
    $old = $page();
    DB::table('access_grants')->where('id', $grant)->update(['revoked_at' => CarbonImmutable::now()]);
    vfOpen($doctor, $surface, $old)->assertNotFound();
})->with(['console' => ['console', 'console.vault.files.show'], 'doctor app' => ['doctor app', 'api.vault.files.show']]);

it('asks the rule again: a hidden or deleted item takes its pictures along', function (): void {
    [$caregiver, $person] = VaultFixtures::visitor('caregiver with vault_all');
    $item = vfItem($person->id, $caregiver);
    $url = app(ItemPages::class)->links($item, 'app.vault.files.show')[0]['url'];

    vfOpen($caregiver, 'website', $url)->assertOk();
    VaultFixtures::hide($item);
    vfOpen($caregiver, 'website', $url)->assertNotFound();
    DB::table('privacy_rules')->delete();
    $item->forceFill(['status' => 'deleted', 'deleted_at' => app(Clock::class)->now()])->save();
    vfOpen($caregiver, 'website', $url)->assertNotFound();
});

it('refuses a link that is old, changed or for another file', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    [$one, $two] = app(ItemPages::class)->links(vfItem($person->id, $user), 'app.vault.files.show');
    $path = fn (string $url): string => (string) parse_url($url, PHP_URL_PATH);

    vfOpen($user, 'website', $path($one['url']))->assertForbidden();
    vfOpen($user, 'website', str_replace($path($one['url']), $path($two['url']), $one['url']))->assertForbidden();
    $this->clock->advance('6 minutes');
    vfOpen($user, 'website', $one['url'])->assertForbidden();
});

it('serves no file the vault does not hold: a page of an open upload, another module\'s file', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $loose = app(FileStore::class)->storeGenerated(ObjectPath::vaultPage($person->id), 'loose', 'image/jpeg', null, $person->id, $user->id);
    $url = app(FileStore::class)->link($loose, 'app.vault.files.show');

    vfOpen($user, 'website', $url)->assertNotFound();
    VaultItemPage::factory()->create(['file_id' => $loose->id]);
    vfOpen($user, 'website', $url)->assertNotFound();
});
