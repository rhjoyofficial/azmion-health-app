<?php

declare(strict_types=1);

namespace App\Core\Settings;

use App\Core\Settings\Contracts\ScopeTargets;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Str;

/**
 * Sends a scope-picker call to the `ScopeTargets` reader tagged for its type (plan-WP-09 decision 6), the way
 * `KindRoutedDisplayName` routes names. No reader for a type (or the type `global`) means no targets: an empty
 * search, no labels. The tag is read at each call, so a reader registered late (a later provider, a test) is seen;
 * for a type two readers answer, the one registered last wins, so a test can put a fake over a module's reader.
 */
final class ScopeTargetDirectory
{
    /** The most targets one search returns, whatever the caller asks. */
    public const int MAX_LIMIT = 50;

    public function __construct(private readonly Container $container) {}

    /** @return list<array{id: string, label: string}> */
    public function search(ScopeType $type, string $term, int $limit = 20): array
    {
        $reader = $this->readerFor($type);
        if ($reader === null) {
            return [];
        }

        return array_slice($reader->search($type, trim($term), max(1, min($limit, self::MAX_LIMIT))), 0, self::MAX_LIMIT);
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string> lower-case id => label, only for the ids that are targets of $type
     */
    public function labels(ScopeType $type, array $ids): array
    {
        $reader = $this->readerFor($type);
        $ids = array_values(array_unique(array_filter(array_map(strtolower(...), $ids), Str::isUuid(...))));
        if ($reader === null || $ids === []) {
            return [];
        }

        return array_intersect_key($reader->labels($type, $ids), array_flip($ids));
    }

    /** Whether any reader answers $type (the picker hides a scope type nobody answers). */
    public function answers(ScopeType $type): bool
    {
        return $this->readerFor($type) !== null;
    }

    private function readerFor(ScopeType $type): ?ScopeTargets
    {
        if ($type === ScopeType::Global) {
            return null;
        }

        $found = null;
        foreach ($this->container->tagged(ScopeTargets::TAG) as $reader) {
            if ($reader instanceof ScopeTargets && in_array($type, $reader->scopeTypes(), true)) {
                $found = $reader;
            }
        }

        return $found;
    }
}
