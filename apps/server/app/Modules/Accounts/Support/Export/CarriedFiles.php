<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support\Export;

use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataRegistry;
use App\Core\Files\Bucket;
use App\Core\Files\Models\StoredFile;
use RuntimeException;

/**
 * The stored files a copy of the data carries (plan-WP-18 decision 51), all looked at before the first one is read: only
 * live files of the exported person, in the vault or a paper a module names for the copy (PapersOutsideVault). One that is anything
 * else fails the whole export; it is never skipped, because a copy that leaves something out must not call itself complete.
 */
final class CarriedFiles
{
    /**
     * @return list<array{name: string, file: StoredFile}> in the order the sections gave them
     *
     * @throws RuntimeException names the section and what is wrong, never a file name: the message goes into the log
     */
    public static function of(ExportBundle $given, string $personId): array
    {
        $wanted = $given->files();
        ZipWriter::assertFits(count($wanted), 0);
        $known = [];
        foreach (array_chunk(array_values(array_unique(array_column($wanted, 'fileId'))), 1000) as $ids) {
            $known += StoredFile::query()->whereIn('id', $ids)->get()->keyBy('id')->all();
        }

        $papers = self::papers(array_filter($known, static fn (StoredFile $file): bool => $file->bucket !== Bucket::Vault));
        $carried = [];
        foreach ($wanted as ['section' => $section, 'fileId' => $id, 'name' => $name]) {
            $file = $known[strtolower($id)] ?? null;
            $wrong = match (true) {
                $file === null => 'is unknown',
                $file->owner_person_id !== $personId => 'belongs to another person or to nobody',
                $file->bucket !== Bucket::Vault && ! isset($papers[$file->id]) => 'lies in another bucket than the vault',
                $file->isDeleted() => 'is deleted',
                default => null,
            };
            if ($file === null || $wrong !== null) {
                throw new RuntimeException("the export cannot write the stored files of {$section}: one {$wrong}");
            }
            $carried[] = ['name' => $name, 'file' => $file];
        }
        ZipWriter::assertFits(count($carried), array_sum(array_map(fn (array $one): int => $one['file']->size_bytes, $carried)));

        return $carried;
    }

    /**
     * @param  array<string, StoredFile>  $files  that lie outside the vault
     * @return array<string, true> by id, those a module names as a paper of their owner for the copy
     */
    private static function papers(array $files): array
    {
        $papers = [];
        foreach ($files === [] ? [] : app(PersonDataRegistry::class)->papersOutsideVault(onlyForTheCopy: true) as $isPaper) {
            foreach (array_chunk(array_keys($files), 1000) as $ids) {
                $papers += array_fill_keys(StoredFile::query()->whereIn('id', $ids)->whereRaw($isPaper)->pluck('id')->all(), true);
            }
        }

        return $papers;
    }
}
