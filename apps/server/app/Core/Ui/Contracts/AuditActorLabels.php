<?php

declare(strict_types=1);

namespace App\Core\Ui\Contracts;

use App\Core\Ui\ShortAuditActorLabels;
use Illuminate\Container\Attributes\Bind;

/**
 * Turns the actors of one audit trail page into the words the panel shows (plan-WP-06 decision 27).
 * Called ONCE per page with every actor of that page, so a real resolver loads all names in one
 * query (no N+1). Until WP-09 binds a resolver with real names, the short form is used: the last
 * 8 hex digits of the user id (the random part of a UUIDv7; the first digits are only a timestamp).
 */
#[Bind(ShortAuditActorLabels::class)]
interface AuditActorLabels
{
    /**
     * @param  list<array{user_id: string, role: string|null}>  $actors  signed-in users only (the system is labelled by the panel)
     * @return list<string|null> one label per actor, same order; null = the panel shows the short id
     */
    public function labels(array $actors): array;
}
