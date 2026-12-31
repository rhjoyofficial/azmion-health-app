<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Files\Models\StoredFile;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Modules\Admin\Models\Area;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Fixtures of the WP-09 content tests (group D: areas, brand, public pictures, app configuration). A class, not Pest
 * helper functions, so every test file can use them without two files declaring the same global function (CLAUDE.md
 * trap). Rows on the guarded `areas` table are inserted with their times and never given an `updated_at` by an UPDATE
 * (plan-WP-09 Risks, test traps on the guarded tables).
 */
final class ContentFixtures
{
    /**
     * A small tree: one division with two districts; the first district has three upazilas, the second one. Every
     * upazila starts as $covered says; a district or the division is covered when an upazila below it is (decision 22).
     *
     * @return array{division: Area, districts: list<Area>, upazilas: list<Area>, other: Area}
     */
    public static function tree(bool $covered = true, string $prefix = 'T'): array
    {
        $country = Area::factory()->level('country')->create(['code' => "{$prefix}-BD", 'name_en' => 'Country', 'name_bn' => 'দেশ']);
        $division = Area::factory()->level('division')->create([
            'parent_id' => $country->id, 'code' => "{$prefix}-10", 'name_en' => 'Barishal', 'name_bn' => 'বরিশাল', 'in_coverage' => $covered, 'sort' => 1,
        ]);
        $first = Area::factory()->level('district')->create([
            'parent_id' => $division->id, 'code' => "{$prefix}-1004", 'name_en' => 'Barguna', 'name_bn' => 'বরগুনা', 'in_coverage' => $covered, 'sort' => 1,
        ]);
        $second = Area::factory()->level('district')->create([
            'parent_id' => $division->id, 'code' => "{$prefix}-1006", 'name_en' => 'Barishal District', 'name_bn' => 'বরিশাল জেলা', 'in_coverage' => $covered, 'sort' => 2,
        ]);
        $upazilas = [];
        foreach ([['100409', 'Amtali', 'আমতলী'], ['100428', 'Barguna Sadar', 'বরগুনা সদর'], ['100447', 'Betagi', 'বেতাগী']] as $i => [$code, $en, $bn]) {
            $upazilas[] = Area::factory()->level('upazila')->create([
                'parent_id' => $first->id, 'code' => "{$prefix}-{$code}", 'name_en' => $en, 'name_bn' => $bn, 'in_coverage' => $covered, 'sort' => $i + 1,
            ]);
        }
        $other = Area::factory()->level('upazila')->create([
            'parent_id' => $second->id, 'code' => "{$prefix}-100602", 'name_en' => 'Agailjhara', 'name_bn' => 'আগৈলঝাড়া', 'in_coverage' => $covered, 'sort' => 1,
        ]);

        return ['division' => $division, 'districts' => [$first, $second], 'upazilas' => $upazilas, 'other' => $other];
    }

    /** The stored coverage flag of an area, read from the table (not through any cache). */
    public static function covered(Area|string $area): bool
    {
        return (bool) DB::table('areas')->where('id', $area instanceof Area ? $area->id : $area)->value('in_coverage');
    }

    /** A real PNG made by GD: $width x $height, one colour. */
    public static function png(int $width = 256, int $height = 256, int $colour = 0x0E7C74): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, $colour);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    /** A PNG chunk with its length and CRC. */
    public static function chunk(string $type, string $data = ''): string
    {
        return pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
    }

    /**
     * A PNG written by hand: RGBA zeros of $width x $height. $extraPixels bytes more inside the pixel stream (pixel data
     * that goes on after the picture), $afterStream bytes after the end of the stream inside the same chunk.
     */
    public static function handPng(int $width, int $height, string $extraPixels = '', string $afterStream = '', string $beforePixels = ''): string
    {
        $raw = str_repeat("\0", $height * (1 + $width * 4)).$extraPixels;
        $ihdr = self::chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 6, 0, 0, 0));

        return "\x89PNG\r\n\x1A\n".$ihdr.$beforePixels.self::chunk('IDAT', (string) gzcompress($raw, 9).$afterStream).self::chunk('IEND');
    }

    /**
     * A `files` row with no object (for the refusals: nothing is read before the rule says no). $key may name {id} for
     * the row's own id. Returns the id. A file that is served is made with FileStore::storeGenerated() instead.
     */
    public static function fileRow(string $key, string $mime = 'image/png', string $bucket = 'public-media', bool $deleted = false): string
    {
        $id = (string) Str::uuid7();
        DB::table('files')->insert([
            'id' => $id, 'bucket' => $bucket, 'object_key' => str_replace('{id}', $id, $key), 'mime' => $mime,
            'size_bytes' => 10, 'sha256' => DB::raw("decode(repeat('ab', 32), 'hex')"),
            'encryption' => $bucket === 'public-media' ? 'none' : 'bucket',
            'deleted_at' => $deleted ? DB::raw('now()') : null,
        ]);

        return $id;
    }

    /** Removes the object of every `files` row (real Garage S3, test buckets; the ServePublicTest pattern). */
    public static function removeObjects(): void
    {
        $base = config('filesystems.disks.'.config('core.files.disks.public-media'));
        foreach (StoredFile::query()->get() as $file) {
            Storage::build(['bucket' => $file->bucket->s3Name(), 'throw' => false] + (is_array($base) ? $base : []))->delete($file->object_key);
        }
    }

    /** A logo a brand save named: the brand.logo_file change written as the system actor. */
    public static function nameLogo(string $fileId): void
    {
        app(SettingsService::class)->asSystem()->set('brand.logo_file', $fileId, SettingScope::global(), 'Logo for the test');
    }
}
