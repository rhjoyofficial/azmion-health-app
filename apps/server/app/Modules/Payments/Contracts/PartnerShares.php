<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

/** What part of an order our platform keeps, agreed with one partner (plan-WP-22 decision 20). The Services module binds it; it owns the row. */
interface PartnerShares
{
    /**
     * Holds the row of the partner before the request of the second person, and reads it under the lock.
     *
     * @return array{shareBp: int|null}|null null: no such partner. shareBp null: the share that holds for all
     */
    public function hold(string $partnerId): ?array;

    /**
     * Every login that works or ever worked for this partner: whoever is one of these people has a part in its money.
     *
     * @param  list<string>  $partnerIds
     * @return array<string, list<string>> by partner
     */
    public function loginsOf(array $partnerIds): array;

    /**
     * @param  list<string>  $partnerIds
     * @return array<string, string> by partner
     */
    public function names(array $partnerIds): array;

    /** After two people of ours agreed (PartnerShare), inside the transaction that called hold(). */
    public function put(string $partnerId, ?int $shareBp): void;
}
