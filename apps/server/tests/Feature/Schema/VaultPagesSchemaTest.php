<?php

declare(strict_types=1);

use App\Modules\Vault\Models\UploadSession;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Models\VaultItemPage;
use Database\Factories\Vault\VaultItemFactory;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * Migration 018000 (plan-WP-18, "Database first"): the pages of an upload, how many pages were announced, the kept
 * original PDF, and the moment a deleted upload lost its files.
 */

function vaultPagesMigration(): Migration
{
    return require database_path('migrations/2026_12_23_018000_create_vault_item_pages.php');
}

/** An item whose upload is confirmed, with its pages. */
function vaultItemWithPages(int $pages): VaultItem
{
    $item = VaultItem::factory()->create();
    $session = UploadSession::factory()->create([
        'person_id' => $item->person_id, 'status' => 'confirmed', 'vault_item_id' => $item->id, 'page_count' => $pages,
    ]);
    foreach (range($pages, 1) as $number) {
        VaultItemPage::factory()->create(['upload_session_id' => $session->id, 'vault_item_id' => $item->id, 'page_no' => $number]);
    }

    return $item;
}

/** ALTER TABLE refuses while a commit-time check of this transaction still waits. */
function vaultPagesReadyToAlter(): void
{
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
}

describe('vault_item_pages', function (): void {
    it('refuses values outside the rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => VaultItemPage::factory()->create($values), $constraint);
    })->with([
        'page zero' => [['page_no' => 0], 'vault_item_pages_page_no_check'],
        'page 51' => [['page_no' => 51], 'vault_item_pages_page_no_check'],
        'no width' => [['width_px' => 0], 'vault_item_pages_width_px_check'],
        'no height' => [['height_px' => 0], 'vault_item_pages_height_px_check'],
        'a page of nothing' => [['upload_session_id' => null, 'vault_item_id' => null], 'vault_item_pages_parent_check'],
        'missing session' => [['upload_session_id' => (string) Str::uuid7()], 'vault_item_pages_upload_session_id_foreign'],
        'missing item' => [['vault_item_id' => (string) Str::uuid7()], 'vault_item_pages_vault_item_id_foreign'],
        'missing file' => [['file_id' => (string) Str::uuid7()], 'vault_item_pages_file_id_foreign'],
    ]);

    it('accepts the first and the last page number', function (): void {
        schemaAccepts(function (): void {
            VaultItemPage::factory()->create(['page_no' => 1]);
            VaultItemPage::factory()->create(['page_no' => 50]);
        });
        expect(VaultItemPage::query()->count())->toBe(2);
    });

    it('keeps one page n in a session, one page n in an item, and one row for a file', function (): void {
        $item = vaultItemWithPages(1);
        $page = VaultItemPage::query()->where('vault_item_id', $item->id)->sole();

        schemaRefuses(fn () => VaultItemPage::factory()->create(['upload_session_id' => $page->upload_session_id, 'page_no' => 1]),
            'vault_item_pages_upload_session_id_page_no_unique');
        schemaRefuses(fn () => VaultItemPage::factory()->create(['upload_session_id' => null, 'vault_item_id' => $item->id, 'page_no' => 1]),
            'vault_item_pages_item_index');
        schemaRefuses(fn () => VaultItemPage::factory()->create(['file_id' => $page->file_id]), 'vault_item_pages_file_id_unique');
    });

    it('leaves an item its pages, in order, when its session is deleted', function (): void {
        $item = vaultItemWithPages(3);

        UploadSession::query()->where('vault_item_id', $item->id)->delete();

        expect($item->pages()->pluck('page_no')->all())->toBe([1, 2, 3])
            ->and($item->pages()->whereNotNull('upload_session_id')->exists())->toBeFalse();
        // The session's own UNIQUE is gone with it, so the one of the item speaks.
        schemaRefuses(fn () => VaultItemPage::factory()->create(['upload_session_id' => null, 'vault_item_id' => $item->id, 'page_no' => 2]),
            'vault_item_pages_item_index');
    });

    it('refuses to delete a session whose pages belong to no item yet', function (): void {
        $page = VaultItemPage::factory()->create();

        schemaRefuses(fn () => UploadSession::query()->whereKey($page->upload_session_id)->delete(), 'vault_item_pages_parent_check');
        schemaAccepts(function () use ($page): void {
            VaultItemPage::query()->whereKey($page->id)->delete();
            UploadSession::query()->whereKey($page->upload_session_id)->delete();
        });
    });

    it('keeps the item and the file while a page points at them (RESTRICT)', function (): void {
        $item = VaultItem::factory()->create();
        $page = VaultItemPage::factory()->create(['upload_session_id' => null, 'vault_item_id' => $item->id]);

        schemaRefuses(fn () => VaultItem::query()->whereKey($item->id)->delete(), 'vault_item_pages_vault_item_id_foreign');
        schemaRefuses(fn () => DB::table('files')->where('id', $page->file_id)->delete(), 'vault_item_pages_file_id_foreign');
    });
});

describe('upload_sessions', function (): void {
    it('refuses values outside the new rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => UploadSession::factory()->create($values), $constraint);
    })->with([
        'no page announced' => [['page_count' => 0], 'upload_sessions_page_count_check'],
        '51 pages announced' => [['page_count' => 51], 'upload_sessions_page_count_check'],
        'an original of a photo' => [
            ['from_pdf' => false, 'original_file_id' => fn (): string => VaultItemFactory::sampleFileId()], 'upload_sessions_original_file_check',
        ],
        'missing original' => [['from_pdf' => true, 'original_file_id' => (string) Str::uuid7()], 'upload_sessions_original_file_id_foreign'],
        'page count left out' => [['page_count' => null], 'null value in column "page_count"'],
        'kind of source left out' => [['from_pdf' => null], 'null value in column "from_pdf"'],
    ]);

    it('takes a PDF with its original or without one, and an original once', function (): void {
        $file = VaultItemFactory::sampleFileId();
        schemaAccepts(function () use ($file): void {
            UploadSession::factory()->create(['from_pdf' => true]);
            UploadSession::factory()->create(['from_pdf' => true, 'original_file_id' => $file]);
        });

        schemaRefuses(fn () => UploadSession::factory()->create(['from_pdf' => true, 'original_file_id' => $file]),
            'upload_sessions_original_file_id_unique');
        schemaRefuses(fn () => DB::table('files')->where('id', $file)->delete(), 'upload_sessions_original_file_id_foreign');
    });
});

describe('vault_items', function (): void {
    it('keeps the purge time for deleted items only', function (): void {
        schemaRefuses(fn () => VaultItem::factory()->create(['purged_at' => now()]), 'vault_items_purged_check');
        schemaRefuses(fn () => VaultItem::factory()->create(['status' => 'hidden', 'purged_at' => now()]), 'vault_items_purged_check');
        schemaAccepts(fn () => VaultItem::factory()->deleted()->create(['purged_at' => now()]));
        schemaAccepts(fn () => VaultItem::factory()->deleted()->create());
    });

    it('names an original PDF once, and keeps its file', function (): void {
        $item = VaultItem::factory()->create(['original_file_id' => VaultItemFactory::sampleFileId()]);

        schemaRefuses(fn () => VaultItem::factory()->create(['original_file_id' => $item->original_file_id]), 'vault_items_original_file_id_unique');
        schemaRefuses(fn () => VaultItem::factory()->create(['original_file_id' => (string) Str::uuid7()]), 'vault_items_original_file_id_foreign');
        schemaRefuses(fn () => DB::table('files')->where('id', $item->original_file_id)->delete(), 'vault_items_original_file_id_foreign');
    });
});

describe('down and up again', function (): void {
    it('refuses to go down while an item has pages or an original PDF, and says what to do', function (Closure $keep): void {
        $keep();
        vaultPagesReadyToAlter();

        expect(fn () => vaultPagesMigration()->down())->toThrow(RuntimeException::class, 'switch the uploads off')
            ->and(Schema::hasTable('vault_item_pages'))->toBeTrue()
            ->and(Schema::hasColumn('vault_items', 'original_file_id'))->toBeTrue();
    })->with([
        'pages' => [fn () => vaultItemWithPages(2)],
        'an original PDF' => [fn () => VaultItem::factory()->create(['original_file_id' => VaultItemFactory::sampleFileId()])],
    ]);

    it('goes down with unfinished uploads and plain items, keeps those rows, and comes back when no session is left', function (): void {
        $item = VaultItem::factory()->create();
        $purged = VaultItem::factory()->deleted()->create(['purged_at' => now()]);
        $page = VaultItemPage::factory()->create();
        vaultPagesReadyToAlter();

        vaultPagesMigration()->down();

        expect(Schema::hasTable('vault_item_pages'))->toBeFalse()
            ->and(Schema::hasColumns('upload_sessions', ['page_count']))->toBeFalse()
            ->and(Schema::hasColumns('upload_sessions', ['from_pdf']))->toBeFalse()
            ->and(Schema::hasColumns('upload_sessions', ['original_file_id']))->toBeFalse()
            ->and(Schema::hasColumns('vault_items', ['original_file_id']))->toBeFalse()
            ->and(Schema::hasColumns('vault_items', ['purged_at']))->toBeFalse()
            ->and(DB::table('vault_items')->whereIn('id', [$item->id, $purged->id])->count())->toBe(2)
            ->and(DB::table('upload_sessions')->where('id', $page->upload_session_id)->exists())->toBeTrue();

        // The two NOT NULL columns have no default: a session that was never told its page count cannot be guessed.
        expect(fn () => vaultPagesMigration()->up())->toThrow(RuntimeException::class, 'upload_sessions holds 1 row');

        DB::table('upload_sessions')->delete();
        vaultPagesMigration()->up();

        expect(Schema::hasTable('vault_item_pages'))->toBeTrue()
            ->and(Schema::hasColumn('upload_sessions', 'page_count'))->toBeTrue()
            ->and(DB::table('pg_indexes')->where('indexname', 'vault_items_purge_index')->exists())->toBeTrue();
    });
});
