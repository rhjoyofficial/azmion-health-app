<?php

declare(strict_types=1);

namespace App\Core\Areas;

use InvalidArgumentException;

/**
 * One upazila with the district and the division above it: what a page needs to show where a person lives, and
 * what a form needs to check that a posted id really is an upazila. Each node comes without children.
 */
final readonly class UpazilaPlace
{
    public function __construct(
        public AreaNode $upazila,
        public AreaNode $district,
        public AreaNode $division,
    ) {}

    /** @return array{upazila: array<string, mixed>, district: array<string, mixed>, division: array<string, mixed>} */
    public function toArray(): array
    {
        return [
            'upazila' => $this->upazila->toArray(),
            'district' => $this->district->toArray(),
            'division' => $this->division->toArray(),
        ];
    }

    /** @param array<array-key, mixed> $data what `toArray()` gave; anything else is refused */
    public static function fromArray(array $data): self
    {
        $upazila = $data['upazila'] ?? null;
        $district = $data['district'] ?? null;
        $division = $data['division'] ?? null;

        if (! is_array($upazila) || ! is_array($district) || ! is_array($division)) {
            throw new InvalidArgumentException('Not a place as UpazilaPlace::toArray() writes it.');
        }

        return new self(AreaNode::fromArray($upazila), AreaNode::fromArray($district), AreaNode::fromArray($division));
    }
}
