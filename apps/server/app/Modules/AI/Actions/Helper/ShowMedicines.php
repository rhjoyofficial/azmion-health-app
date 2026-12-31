<?php

declare(strict_types=1);

namespace App\Modules\AI\Actions\Helper;

use App\Models\User;
use App\Modules\AI\Support\Helper\MedicineTexts;
use App\Modules\Prescriptions\Reads\OwnMedicines;

/** The buttons "my medicines" of the helper: names alone. Nothing to press is an empty list, whatever the reason. */
final readonly class ShowMedicines
{
    public function __construct(private OwnMedicines $medicines, private MedicineTexts $texts) {}

    /** @return list<array{id: string, name: string}> */
    public function handle(User $user, string $personId): array
    {
        return $this->texts->isOn()
            ? array_map(static fn (array $one): array => ['id' => $one['id'], 'name' => $one['name']], $this->medicines->all($user, $personId)) : [];
    }
}
