<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

/**
 * What the family page says is waiting for a dependant, in ONE place (plan-WP-08 decisions 38 and 50; lead, 22 Dec 2026).
 * The caller asks ConsentStatus::dueAmong once for the whole page. STAND-IN: the own-account offer is group F's; until it
 * is joined here nothing is offered. A viewer who does not manage the dependant always gets the empty answer, and so does
 * everybody while the dependant is switched off (the caller asks with false).
 */
final class DependantOffers
{
    /** @return array{consentNeeded: bool, ownAccountOffered: bool, consentUrl: string|null} */
    public static function of(string $personId, bool $viewerManages, bool $consentDue): array
    {
        $due = $viewerManages && $consentDue;

        return ['consentNeeded' => $due, 'ownAccountOffered' => false, 'consentUrl' => $due ? "/app/people/{$personId}/consents/renew" : null];
    }
}
