<?php

declare(strict_types=1);

use App\Modules\Accounts\Support\ConsentPages;
use Database\Seeders\Accounts\ConsentDocumentSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;

/*
 * plan-WP-08 decision 26: three new consent documents seeded as reference data (idempotent, bn and en, version 1, the
 * draft mark), beside WP-07's two sign-up documents. Publishing a new version through AD-36 (decision 25) is added
 * here by its group.
 */

beforeEach(function (): void {
    AccessFixtures::boot(); // seeds ConsentDocumentSeeder
});

it('seeds family_membership, caregiver_link and dependant_permission, published, version 1, in Bangla and English', function (string $key): void {
    $rows = DB::table('consent_documents')->where('key', $key)->orderBy('locale')->get();

    expect($rows->pluck('locale')->all())->toBe(['bn', 'en']);
    foreach ($rows as $row) {
        expect($row->status)->toBe('published')
            ->and((int) $row->version)->toBe(1)
            ->and($row->audience)->toBe('patient')
            ->and($row->purposes)->toBe('{sharing}')
            ->and($row->signup_tick)->toBeNull()
            ->and($row->title)->not->toBe('')
            ->and(str_contains((string) $row->body, ConsentPages::DRAFT_MARK))->toBeTrue();
    }
})->with(['family_membership', 'caregiver_link', 'dependant_permission']);

it('seeds again without a second row, and leaves the two sign-up documents as they were', function (): void {
    $before = DB::table('consent_documents')->orderBy('key')->orderBy('locale')->get(['id', 'key', 'locale'])->all();

    $this->seed(ConsentDocumentSeeder::class);

    expect(DB::table('consent_documents')->orderBy('key')->orderBy('locale')->get(['id', 'key', 'locale'])->all())->toEqual($before)
        ->and(DB::table('consent_documents')->whereNotNull('signup_tick')->distinct()->pluck('key')->sort()->values()->all())->toBe(['signup_optional', 'signup_required'])
        ->and(DB::table('consent_documents')->count())->toBe(10);
});
