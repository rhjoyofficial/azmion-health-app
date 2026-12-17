<?php

declare(strict_types=1);

namespace App\Core\Areas;

use InvalidArgumentException;

/**
 * One area of the tree: a division, a district or an upazila. `inCoverage` is the stored flag of the row. On an
 * upazila it is the truth booking checks; on a district or a division it is what WP-09 keeps there ("an upazila
 * below is covered", plan-WP-09 decision 22), given as stored and not worked out here.
 */
final readonly class AreaNode
{
    /** @param list<AreaNode> $children the next level down, in the order of `sort`; empty on an upazila */
    public function __construct(
        public string $id,
        public string $level,
        public string $code,
        public string $nameEn,
        public string $nameBn,
        public int $sort,
        public bool $inCoverage,
        public array $children = [],
    ) {}

    /** The name in the language of the page: Bangla for `bn`, English for anything else. */
    public function name(string $locale): string
    {
        return $locale === 'bn' ? $this->nameBn : $this->nameEn;
    }

    /**
     * Plain values only, so a cache can hold the tree (a cache here never holds objects).
     *
     * @return array{id: string, level: string, code: string, name_en: string, name_bn: string, sort: int, in_coverage: bool, children: list<array<string, mixed>>}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'level' => $this->level,
            'code' => $this->code,
            'name_en' => $this->nameEn,
            'name_bn' => $this->nameBn,
            'sort' => $this->sort,
            'in_coverage' => $this->inCoverage,
            'children' => array_map(fn (AreaNode $child): array => $child->toArray(), $this->children),
        ];
    }

    /**
     * The other way: what `toArray()` gave. Anything of another shape is refused, so a cache entry written by older
     * code is a loud miss and never a half-read area.
     *
     * @param  array<array-key, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $children = $data['children'] ?? null;

        if (
            ! is_string($data['id'] ?? null) || ! is_string($data['level'] ?? null) || ! is_string($data['code'] ?? null)
            || ! is_string($data['name_en'] ?? null) || ! is_string($data['name_bn'] ?? null)
            || ! is_int($data['sort'] ?? null) || ! is_bool($data['in_coverage'] ?? null) || ! is_array($children)
        ) {
            throw new InvalidArgumentException('Not an area as AreaNode::toArray() writes it.');
        }

        $nodes = [];
        foreach ($children as $child) {
            if (! is_array($child)) {
                throw new InvalidArgumentException('Not an area as AreaNode::toArray() writes it.');
            }
            $nodes[] = self::fromArray($child);
        }

        return new self($data['id'], $data['level'], $data['code'], $data['name_en'], $data['name_bn'], $data['sort'], $data['in_coverage'], $nodes);
    }
}
