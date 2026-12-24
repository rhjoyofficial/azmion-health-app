<?php

declare(strict_types=1);

use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Vault\Models\VaultItemPage;
use App\Modules\Vault\Support\ItemTombstone;
use App\Modules\Vault\Support\VaultPages;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\PeopleFixtures;
use Tests\Support\VaultFixtures;

/* What stays of an upload that is gone (plan-WP-18 decisions 19 and 52), and which buttons a reader sees (decision 4). */

beforeEach(function (): void {
    VaultFixtures::boot();
    $this->item = VaultFixtures::item(PeopleFixtures::patient()[1], ['title' => 'Blood test of March']);
    $this->page = VaultItemPage::factory()->create(['upload_session_id' => null, 'vault_item_id' => $this->item->id]);
});

it('keeps the row and its pages for the purge, without the title', function (): void {
    ItemTombstone::bury($this->item, $at = CarbonImmutable::parse('2027-01-15 07:00:00'));

    $item = $this->item->refresh();
    expect([$item->status, $item->title])->toBe(['deleted', 'Deleted item'])
        ->and($item->deleted_at?->equalTo($at))->toBeTrue()
        ->and($item->purged_at)->toBeNull()
        ->and($item->pages()->count())->toBe(1);
});

it('finishes an item the patient deleted days ago: no page row, and the day of the delete stays', function (): void {
    $this->item->forceFill(['status' => 'deleted', 'deleted_at' => $deleted = CarbonImmutable::parse('2027-01-10 07:00:00')])->save();

    ItemTombstone::finish($this->item, $at = CarbonImmutable::parse('2027-01-15 07:00:00'));

    $item = $this->item->refresh();
    expect($item->title)->toBe('Deleted item')
        ->and($item->deleted_at?->equalTo($deleted))->toBeTrue()
        ->and($item->purged_at?->equalTo($at))->toBeTrue()
        ->and(VaultItemPage::query()->count())->toBe(0);
});

it('leaves the old title in no column of the row', function (): void {
    ItemTombstone::bury($this->item, CarbonImmutable::now());

    expect(json_encode(DB::table('vault_items')->where('id', $this->item->id)->first(Schema::getColumnListing('vault_items'))))->not->toContain('Blood test');
});

it('shows each reader the buttons that would work', function (PersonBasis $basis, array $on): void {
    expect(array_keys(array_filter(VaultPages::rights($basis))))->toBe($on);
})->with([
    'own' => [PersonBasis::Own, ['upload', 'change', 'share', 'original', 'download']],
    'family manager' => [PersonBasis::FamilyManager, ['upload', 'change', 'share', 'original', 'download']],
    'caregiver' => [PersonBasis::Caregiver, ['upload', 'download']],
    'adult with a share' => [PersonBasis::Shared, []],
]);
