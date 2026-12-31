<?php

declare(strict_types=1);

namespace App\Modules\Services\Support;

/** What the office writes about a partner. The kind is chosen once, with the first save; our share is no part of it (PartnerShare). */
final readonly class PartnerForm
{
    /** @param list<string> $areas the upazilas it goes to */
    public function __construct(public string $name, public ?string $upazilaId, public array $areas, public ?string $phone, public ?string $address) {}

    /** @return array<string, mixed> */
    public function values(): array
    {
        return ['name' => $this->name, 'upazila_id' => $this->upazilaId, 'areas_served' => $this->areas, 'phone' => $this->phone, 'address' => $this->address];
    }
}
