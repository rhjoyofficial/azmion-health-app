<?php

declare(strict_types=1);

namespace App\Core\Ui\Contracts;

/**
 * Turns the actors of one audit trail page into the words the panel shows (plan-WP-06 decision 27).
 * Called ONCE per page with every actor of that page, so the names load in one query per account kind (no N+1).
 *
 * Bound once, in CoreServiceProvider, to `Auth\KindRoutedDisplayName` (shared base of WP-08 and WP-09): a module
 * adds real names for its account kind with the `DisplayNamesForKind::TAG` tag and never binds this contract.
 * An actor nobody names gets the short form: the last 8 hex digits of the user id (the random part of a UUIDv7;
 * the first digits are only a timestamp).
 */
interface AuditActorLabels
{
    /**
     * @param  list<array{user_id: string, role: string|null}>  $actors  signed-in users only (the system is labelled by the panel)
     * @return list<string|null> one label per actor, same order; null = the panel shows the short id
     */
    public function labels(array $actors): array;
}
