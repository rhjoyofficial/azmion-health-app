<?php

declare(strict_types=1);

namespace App\Modules\Support\RuleData;

use App\Core\Areas\AreaNode;
use App\Core\Areas\AreaTree;

/**
 * The district and upazila codes of the area tree, both ways, for the helplines and hospitals cells (a CSV and the
 * table on screen name an area by its code, the entry table holds its id). Read through Core's AreaTree, never from
 * the areas table (plan-WP-09 decision 24). One tree read per instance: the handlers make one per call.
 */
final class AreaCodes
{
    /** @var array<string, array{id: string, level: string}> */
    private array $byCode = [];

    /** @var array<string, string> */
    private array $codeById = [];

    public function __construct(AreaTree $tree)
    {
        foreach ($tree->tree() as $division) {
            $this->add($division);
        }
    }

    /** The id of the area with this code at this level (district or upazila); null when there is none. */
    public function id(mixed $code, string $level): ?string
    {
        if (! is_string($code)) {
            return null;
        }
        $area = $this->byCode[$code] ?? null;

        return $area !== null && $area['level'] === $level ? $area['id'] : null;
    }

    /** The code of the area with this id; null for none. */
    public function code(mixed $id): ?string
    {
        return is_string($id) ? ($this->codeById[strtolower($id)] ?? null) : null;
    }

    private function add(AreaNode $node): void
    {
        $this->byCode[$node->code] = ['id' => strtolower($node->id), 'level' => $node->level];
        $this->codeById[strtolower($node->id)] = $node->code;
        foreach ($node->children as $child) {
            $this->add($child);
        }
    }
}
