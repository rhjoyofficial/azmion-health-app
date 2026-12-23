<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tests\Support\ContentFixtures;

/*
 * files.width_px and files.height_px (WP-10, the size of a picture): whole pixels of a website picture as it is stored, so
 * that a page keeps the place of it while it loads. Both NULL (no picture, or a size nobody read yet) or both above 0.
 */

const FILES_PICTURE_SIZE_MIGRATION = 'migrations/2026_12_23_010010_add_picture_size_to_files.php';

/** @return list<string> "name type nullable" of the two columns */
function filesPictureSizeColumns(): array
{
    return array_map(
        fn (object $column): string => "{$column->column_name} {$column->udt_name} {$column->is_nullable}",
        DB::select("SELECT column_name, udt_name, is_nullable FROM information_schema.columns
            WHERE table_schema = 'public' AND table_name = 'files' AND column_name IN ('width_px', 'height_px') ORDER BY column_name"),
    );
}

function filesPictureSizeSet(string $id, ?int $width, ?int $height): void
{
    DB::update('UPDATE files SET width_px = ?, height_px = ? WHERE id = ?', [$width, $height, $id]);
}

it('has both columns as integers that may be empty', function (): void {
    expect(filesPictureSizeColumns())->toBe(['height_px int4 YES', 'width_px int4 YES']);
});

it('takes no size and a size of both sides', function (?int $width, ?int $height): void {
    $id = ContentFixtures::fileRow('cms/images/{id}');

    schemaAccepts(fn () => filesPictureSizeSet($id, $width, $height));
})->with(['none' => [null, null], 'the smallest' => [1, 1], 'a photo' => [4096, 2731]]);

it('refuses one side alone, zero and less', function (?int $width, ?int $height): void {
    $id = ContentFixtures::fileRow('cms/images/{id}');

    schemaRefuses(fn () => filesPictureSizeSet($id, $width, $height), 'files_picture_size_check');
})->with([
    'width alone' => [640, null], 'height alone' => [null, 480], 'width 0' => [0, 480], 'height 0' => [640, 0], 'width below 0' => [-1, 480],
    'height below 0' => [640, -1], 'zero beside nothing' => [0, null],
]);

it('goes down and up again and keeps the rows', function (): void {
    $id = ContentFixtures::fileRow('cms/images/{id}');
    $migration = require database_path(FILES_PICTURE_SIZE_MIGRATION);

    $migration->down();
    expect(filesPictureSizeColumns())->toBe([])
        ->and(DB::scalar("SELECT count(*) FROM pg_constraint WHERE conname = 'files_picture_size_check'"))->toBe(0);

    $migration->up();
    expect(filesPictureSizeColumns())->toHaveCount(2)
        ->and(DB::table('files')->where('id', $id)->whereNull('width_px')->whereNull('height_px')->count())->toBe(1);
    schemaRefuses(fn () => filesPictureSizeSet($id, 640, null), 'files_picture_size_check');
});
