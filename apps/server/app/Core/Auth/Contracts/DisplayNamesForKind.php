<?php

declare(strict_types=1);

namespace App\Core\Auth\Contracts;

/**
 * The display names of the accounts of ONE kind (shared base of WP-08 and WP-09; plan-WP-09 decision 49,
 * plan-WP-08 decision 45, review R9). The module that owns a kind's names registers one resolver with the tag:
 *
 *   $this->app->singleton(PatientDisplayNames::class);
 *   $this->app->tag([PatientDisplayNames::class], DisplayNamesForKind::TAG);
 *
 * WP-08 registers `patient`, WP-09 `staff` and `partner`, WP-11 `doctor`. `KindRoutedDisplayName` sends each user
 * to the resolver of the user's `account_kind`. A module never binds `AccountDisplayName` or
 * `Ui\Contracts\AuditActorLabels` itself, as a plain bind or as a decorator: both are bound once, in Core.
 */
interface DisplayNamesForKind
{
    /** The container tag every resolver is registered with. */
    public const string TAG = 'core.display_names_for_kind';

    /** The `users.account_kind` this resolver names: `patient`, `doctor`, `partner` or `staff`. */
    public function kind(): string;

    /**
     * The names of these users, all of this resolver's kind, in ONE query however many there are (a trail page
     * asks once for the whole page). A user with no name is left out; the caller then shows its fallback.
     *
     * @param  list<string>  $userIds  lower-case uuids, each once
     * @return array<string, string> user id => display name
     */
    public function namesFor(array $userIds): array;
}
