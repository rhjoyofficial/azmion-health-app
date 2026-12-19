<?php

declare(strict_types=1);

use App\Modules\Admin\Actions\LiveCmsImage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * The one rule for "a live CMS original" (plan-WP-09 decision 44, handed over by plan-WP-10 R13): a live `files`
 * row in public-media whose object key is EXACTLY `cms/images/{its own id}`. `/media/{file}`, the image block check
 * and WP-10's copy route all ask it. Rows only: the rule never reads the object.
 */

/** A `files` row; $key may name {id} for the row's own id. Returns the id. */
function liveCmsImageRow(string $key, string $bucket = 'public-media', bool $deleted = false): string
{
    $id = (string) Str::uuid7();
    DB::table('files')->insert([
        'id' => $id, 'bucket' => $bucket, 'object_key' => str_replace('{id}', $id, $key), 'mime' => 'image/png',
        'size_bytes' => 10, 'sha256' => DB::raw("decode(repeat('ab', 32), 'hex')"),
        'encryption' => $bucket === 'public-media' ? 'none' : 'bucket',
        'deleted_at' => $deleted ? DB::raw('now()') : null,
    ]);

    return $id;
}

it('finds a live original under cms/images/{its own id}', function (): void {
    $id = liveCmsImageRow('cms/images/{id}');

    expect(LiveCmsImage::find($id)?->id)->toBe($id)
        ->and(LiveCmsImage::find(strtoupper($id))?->id)->toBe($id);
});

it('finds nothing for an unknown id, a non-uuid, a deleted row, another bucket or any other key', function (string $case): void {
    $id = match ($case) {
        'unknown' => (string) Str::uuid7(),
        'not a uuid' => '../cms/images/x',
        'deleted' => liveCmsImageRow('cms/images/{id}', deleted: true),
        'another bucket' => liveCmsImageRow('cms/images/{id}', bucket: 'staging'),
        'another cms key' => liveCmsImageRow('cms/other/{id}'),
        'a WP-10 copy' => liveCmsImageRow('cms-variants/{id}/w480'),
        'an entry image of ObjectPath::cms()' => liveCmsImageRow('cms/'.Str::uuid7().'/{id}'),
        'the key of another file' => liveCmsImageRow('cms/images/'.Str::uuid7()),
        'the logo' => liveCmsImageRow('brand/{id}'),
    };

    expect(LiveCmsImage::find($id))->toBeNull();
})->with([
    'unknown', 'not a uuid', 'deleted', 'another bucket', 'another cms key', 'a WP-10 copy',
    'an entry image of ObjectPath::cms()', 'the key of another file', 'the logo',
]);
