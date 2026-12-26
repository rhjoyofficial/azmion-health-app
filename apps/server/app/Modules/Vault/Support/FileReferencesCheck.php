<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Core\Health\HealthCheck;

/** Red while the clean-up of vault files stands still, because the database names files in a way we do not know. */
final class FileReferencesCheck implements HealthCheck
{
    public function name(): string
    {
        return 'file_references';
    }

    public function run(): void
    {
        (new FilesPointedAt)->compare();
    }
}
