<?php

declare(strict_types=1);

use App\Core\Files\Bucket;
use App\Core\Files\ObjectPath;
use Carbon\CarbonImmutable;

/*
 * Where a small copy of a website picture lives (plan-WP-10 decision 31 (a) and (c)): cms-variants/{id of the original}/w{width}
 * in public-media. The key is built from the original's id and the width only, so one picture has one copy per width; the
 * prefix is not cms/images/, so a copy is never taken for an original.
 */

const CMS_COPY_ORIGINAL = '0193f2a0-0000-4000-8000-000000000001';

it('puts a copy under the id of its original and its width, whatever its own id and the day are', function (string $ownId, string $day): void {
    $path = ObjectPath::cmsImageVariant(strtoupper(CMS_COPY_ORIGINAL), 480);

    expect($path->bucket)->toBe(Bucket::PublicMedia)
        ->and($path->ownerPersonId)->toBeNull()
        ->and($path->key($ownId, CarbonImmutable::parse($day, 'UTC')))->toBe('cms-variants/'.CMS_COPY_ORIGINAL.'/w480');
})->with([
    ['0193f2a0-0000-7000-8000-0000000000ff', '2027-01-31'],
    ['0193f2a0-0000-7000-8000-0000000000aa', '2028-02-01'],
]);

it('refuses an id that is no uuid and a width below 1', function (string $fileId, int $width): void {
    expect(fn () => ObjectPath::cmsImageVariant($fileId, $width))->toThrow(InvalidArgumentException::class);
})->with([
    'a path trick' => ['../cms/images', 480],
    'no id' => ['', 480],
    'width zero' => [CMS_COPY_ORIGINAL, 0],
    'a negative width' => [CMS_COPY_ORIGINAL, -480],
]);
