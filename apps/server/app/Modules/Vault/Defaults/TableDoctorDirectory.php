<?php

declare(strict_types=1);

namespace App\Modules\Vault\Defaults;

use App\Modules\Vault\Contracts\ShareableDoctor;
use App\Modules\Vault\Contracts\ShareableDoctors;

/** The default answer of ShareableDoctors. It knows nobody until the shares group fills it from the table `doctors`. */
final class TableDoctorDirectory implements ShareableDoctors
{
    public function search(string $q, int $limit): array
    {
        return [];
    }

    public function find(string $doctorId): ?ShareableDoctor
    {
        return null;
    }
}
