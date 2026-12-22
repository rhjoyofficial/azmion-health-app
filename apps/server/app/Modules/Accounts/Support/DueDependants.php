<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Models\User;
use App\Modules\Accounts\Actions\ConsentStatus;

/**
 * The dependants a family manager is asked to consent for again (plan-WP-08 decision 50): after the manager's own
 * re-consent, and after each dependant's, the next one whose consent is due is offered. It may be left for later: a
 * dependant's due consent never locks the adult out.
 */
final class DueDependants
{
    /** How many managed people are looked at (the member limit of a family is far below). */
    private const int LOOKED_AT = 50;

    public function __construct(
        private readonly PeopleLists $people,
        private readonly ConsentStatus $status,
    ) {}

    /** The consent page of the first dependant the viewer manages whose consent is due (by name), or null. */
    public function nextUrl(User $viewer): ?string
    {
        return $this->all($viewer)[0]['consentUrl'] ?? null;
    }

    /**
     * Every dependant the viewer manages whose consent is due, by name, each with its own consent page.
     *
     * @return list<array{personId: string, name: string, consentUrl: string}>
     */
    public function all(User $viewer): array
    {
        $own = $this->status->personId($viewer);
        $names = array_column($this->people->managed($viewer, self::LOOKED_AT), 'name', 'personId');
        unset($names[(string) $own]);

        return array_map(fn (string $id): array => ['personId' => $id, 'name' => $names[$id], 'consentUrl' => "/app/people/{$id}/consents/renew"],
            $this->status->dueAmong(array_map(strval(...), array_keys($names))));
    }
}
