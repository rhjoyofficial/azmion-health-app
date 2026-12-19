<?php

declare(strict_types=1);

namespace App\Core\Settings\Contracts;

use App\Core\Settings\ScopeType;

/**
 * The targets of one or more setting scope types, for the editor's scope picker (plan-WP-09 decision 6). The module
 * that owns the target table registers one reader with the tag, and binds nothing else:
 *
 *   $this->app->singleton(AreaScopeTargets::class);
 *   $this->app->tag([AreaScopeTargets::class], ScopeTargets::TAG);
 *
 * Admin answers `area` (division, district, upazila), Foundation `role`, Doctors `speciality` and `doctor` (approved
 * doctors only). `ScopeTargetDirectory` sends each call to the reader of its type; with no reader for a type there
 * are no targets of that type (fail closed). The database checks every scoped write again
 * (`settings_scope_target_guard`), so a reader can only narrow the choice, never widen it.
 */
interface ScopeTargets
{
    /** The container tag every reader is registered with. */
    public const string TAG = 'core.settings.scope_targets';

    /**
     * The scope types this reader answers (never `global`).
     *
     * @return list<ScopeType>
     */
    public function scopeTypes(): array;

    /**
     * Up to $limit targets of $type whose name contains $term (case-insensitive), in ONE query, ordered for a person
     * to choose from. An empty term lists the first $limit.
     *
     * @return list<array{id: string, label: string}>
     */
    public function search(ScopeType $type, string $term, int $limit): array;

    /**
     * The label of each id that is a target of $type, in ONE query; an id that is not a target is left out.
     *
     * @param  list<string>  $ids  lower-case uuids, each once
     * @return array<string, string> id => label
     */
    public function labels(ScopeType $type, array $ids): array;
}
