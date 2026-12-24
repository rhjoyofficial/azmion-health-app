<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support\Erasure;

use App\Core\DataRights\ErasureBlocker;
use App\Core\Files\Bucket;
use App\Core\Files\Models\StoredFile;

/**
 * A live file of the person in a bucket that no built part deletes (plan-WP-18, "Step 0: for the lead", point 2). The
 * person-data map speaks for the whole table `files`: once the Vault deletes its own files and that row says so, this is
 * all that keeps a file of another module from being left behind. A module that writes files of a person brings the section
 * that deletes them and adds its bucket here.
 */
final class UnhandledFiles implements ErasureBlocker
{
    /** Deleted by the section of the Vault (until it is built, the map refuses) and by accounts.requests. */
    private const array HANDLED = [Bucket::Vault, Bucket::Exports];

    public function blocks(string $personId): ?string
    {
        return StoredFile::query()->where('owner_person_id', $personId)->whereNull('deleted_at')->whereNotIn('bucket', self::HANDLED)->exists()
            ? 'unhandled_files'
            : null;
    }
}
