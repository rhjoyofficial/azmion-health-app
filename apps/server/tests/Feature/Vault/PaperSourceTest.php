<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\ObjectPath;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Models\VaultItemPage;
use App\Modules\Vault\Support\ItemPages;
use App\Modules\Vault\Support\VaultAccess;
use App\Modules\Vault\Support\VaultRight;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\ContentFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\VaultFixtures;

/*
 * Which papers of a vault a reader sees, one by one and as a list (props review 18a, L9). A caregiver and a family adult see
 * uploads only: the timeline asks more scopes than `vault_all` for what a doctor or the system wrote (plan-WP-18 decision 24),
 * and the list must not show what the timeline holds back. WP-16 and WP-17 bring the rule by scope.
 */

/** Every source the database allows. */
const PST_SOURCES = ['upload', 'consult', 'partner_lab', 'ocr', 'system'];

/** What each kind of visitor sees of them; a kind that is not named sees nothing. */
const PST_SEES = [
    'own' => PST_SOURCES,
    'family manager' => PST_SOURCES,
    'caregiver with vault_all' => ['upload'],
    'adult with a family share' => ['upload'],
];

function pstAccess(): VaultAccess
{
    app()->forgetScopedInstances();

    return app(VaultAccess::class);
}

beforeEach(function (): void {
    VaultFixtures::boot();
});

it('shows each visitor the same papers one by one and as a list', function (string $kind): void {
    [$viewer, $person] = VaultFixtures::visitor($kind);
    $items = [];
    foreach (PST_SOURCES as $source) {
        $items[$source] = VaultFixtures::item($person, ['source' => $source]);
    }
    $sees = PST_SEES[$kind] ?? [];

    $single = array_keys(array_filter($items, fn (VaultItem $item): bool => pstAccess()->itemBasis($viewer, $item, VaultRight::Read) !== null));
    $listed = pstAccess()->items($viewer, $person->id)->pluck('source')->all();

    expect($single)->toBe($sees)
        ->and($listed)->toEqualCanonicalizing($sees);
    foreach (array_diff(PST_SOURCES, $sees) as $source) {
        expect(fn () => pstAccess()->authorizeItem($viewer, $items[$source], VaultRight::Read))->toThrow(NotFoundHttpException::class);
    }
})->with(VaultFixtures::VISITORS);

it('lists no deleted paper, none of another person, and a hidden one to the own side only', function (string $kind, int $count): void {
    [$viewer, $person] = VaultFixtures::visitor($kind);
    $shown = VaultFixtures::item($person);
    VaultFixtures::hide($hidden = VaultFixtures::item($person));
    VaultFixtures::item($person, ['status' => 'deleted', 'deleted_at' => CarbonImmutable::now()]);
    VaultFixtures::item(PeopleFixtures::patient('Jamal Uddin')[1]);

    expect(pstAccess()->items($viewer, $person->id)->pluck('id')->all())->toEqualCanonicalizing(array_slice([$shown->id, $hidden->id], 0, $count));
})->with([
    'own' => ['own', 2],
    'family manager' => ['family manager', 2],
    'caregiver' => ['caregiver with vault_all', 1],
    'adult with a share' => ['adult with a family share', 1],
]);

it('gives a caregiver no picture of a paper that was not uploaded, and the doctor it is shared with still sees that paper', function (): void {
    [$caregiver, $person] = VaultFixtures::visitor('caregiver with vault_all');
    $file = app(FileStore::class)->storeGenerated(ObjectPath::vaultPage($person->id), 'a page', 'image/jpeg', null, $person->id);
    $item = VaultFixtures::item($person, ['source' => 'system', 'file_id' => $file->id]);
    VaultItemPage::factory()->create(['upload_session_id' => null, 'vault_item_id' => $item->id, 'file_id' => $file->id]);
    [$doctor, $doctorId] = VaultFixtures::doctor();
    VaultFixtures::shareWithDoctor($item, $doctorId);

    PeopleFixtures::web($caregiver);
    $this->get(app(ItemPages::class)->links($item, 'app.vault.files.show')[0]['url'])->assertNotFound();
    expect(Gate::forUser($doctor)->allows('viewAsDoctor', $item))->toBeTrue();

    ContentFixtures::removeObjects();
});
