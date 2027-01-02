<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Vault\Actions\Timeline\WriteTimelineEntry;
use App\Modules\Vault\Models\UploadSession;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Models\VaultItemPage;
use App\Modules\Vault\Support\TimelineRef;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Uploads and papers with their files, for the tests of WP-18a group A. A paper here looks like one that the real Actions made:
 * pages, a session, a timeline entry. Files with bytes go to the real test bucket: remove them with ContentFixtures::removeObjects().
 */
final class VaultPapers
{
    /** A stored file under the key of vault pages, with its object. */
    public static function file(string $personId, string $bytes = 'a page', string $mime = 'image/jpeg'): StoredFile
    {
        return app(FileStore::class)->storeGenerated(ObjectPath::vaultPage($personId), $bytes, $mime, null, $personId);
    }

    /** A `files` row under that key without an object, made at $madeAt: a page picture as we write it ourselves, so the scanner is not asked. @param array<string, mixed> $values */
    public static function row(string $personId, ?CarbonImmutable $madeAt = null, array $values = []): string
    {
        return self::rows($personId, 1, $madeAt, $values)[0];
    }

    /** @param array<string, mixed> $values @return list<string> the ids, in order */
    public static function rows(string $personId, int $count, ?CarbonImmutable $madeAt = null, array $values = []): array
    {
        $madeAt ??= app(Clock::class)->now();
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $id = strtolower((string) Str::uuid7($madeAt));
            $rows[] = $values + [
                'id' => $id, 'bucket' => 'vault', 'object_key' => "persons/{$personId}/pages/2027/01/{$id}", 'mime' => 'image/jpeg', 'size_bytes' => 10,
                'sha256' => DB::raw("decode(md5('{$id}') || md5('{$id}'), 'hex')"), 'encryption' => 'bucket', 'owner_person_id' => $personId,
                'scan_state' => 'not_needed', 'scan_next_at' => null,
                'created_at' => $madeAt->format('Y-m-d H:i:s.uP'), 'updated_at' => $madeAt->format('Y-m-d H:i:s.uP'),
            ];
        }
        foreach (array_chunk($rows, 500) as $part) {
            DB::table('files')->insert($part);
        }
        $ids = array_column($rows, 'id');
        sort($ids);

        return $ids;
    }

    /**
     * An open upload of $user into the vault of $person, with these pages already stored.
     *
     * @param  list<int>  $pages
     * @param  array<string, mixed>  $values
     */
    public static function upload(User $user, Person $person, array $pages = [1], array $values = [], bool $withBytes = false): UploadSession
    {
        $files = array_map(fn (int $page): string => $withBytes ? self::file($person->id, "page {$page}")->id : self::row($person->id), $pages);
        $upload = UploadSession::factory()->create($values + [
            'person_id' => $person->id, 'user_id' => $user->id, 'page_count' => max([1, ...$pages]), 'status' => $pages === [] ? 'received' : 'reduced',
            'reduced_file_id' => $files[0] ?? null, 'expires_at' => app(Clock::class)->now()->addDay(),
        ]);
        foreach ($pages as $index => $page) {
            VaultItemPage::factory()->create(['upload_session_id' => $upload->id, 'vault_item_id' => null, 'page_no' => $page, 'file_id' => $files[$index]]);
        }

        return $upload->refresh();
    }

    /**
     * An uploaded paper with its pages and its line on the timeline.
     *
     * @param  array<string, mixed>  $values
     */
    public static function paper(Person $person, int $pages = 1, array $values = [], bool $withBytes = false): VaultItem
    {
        $files = array_map(fn (int $page): string => $withBytes ? self::file($person->id, "page {$page} ".Str::random(8))->id : self::row($person->id), $pages < 1 ? [] : range(1, $pages));
        $item = VaultFixtures::item($person, $values + ['file_id' => $files[0] ?? null]);
        foreach ($files as $index => $file) {
            VaultItemPage::factory()->create(['upload_session_id' => null, 'vault_item_id' => $item->id, 'page_no' => $index + 1, 'file_id' => $file]);
        }
        app(WriteTimelineEntry::class)->handle($person->id, 'report', TimelineRef::VaultItem, $item->id, DhakaTime::dayStart($item->occurred_on->format('Y-m-d')), $item->title);

        return $item->refresh();
    }

    /** The files of a paper: its pages, then its original PDF. @return list<StoredFile> */
    public static function filesOf(VaultItem $item): array
    {
        $ids = [...$item->pages()->pluck('file_id')->all(), ...array_filter([$item->original_file_id])];

        return array_map(fn (string $id): StoredFile => StoredFile::query()->findOrFail($id), $ids);
    }

    /** Whether the bytes are in the bucket. */
    public static function hasObject(StoredFile $file): bool
    {
        $base = config('filesystems.disks.'.config('core.files.disks.vault'));

        return Storage::build(['bucket' => $file->bucket->s3Name(), 'throw' => true] + (is_array($base) ? $base : []))->exists($file->object_key);
    }

    /** @param  list<string>  $ids @return list<string> those of them that are not deleted */
    public static function live(array $ids): array
    {
        return array_values(StoredFile::query()->whereIn('id', $ids)->whereNull('deleted_at')->orderBy('id')->pluck('id')->all());
    }
}
