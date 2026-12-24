<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

/**
 * What the family page says is waiting for a dependant, in ONE place (plan-WP-08 decisions 38 and 50; lead, 22 Dec 2026).
 * The caller asks ConsentStatus::dueAmong once for the whole page, and reads the own-account offer, the mark
 * OwnAccountAgeJob sets, with the row. A viewer who does not manage the dependant always gets the empty answer, and so
 * does everybody while the dependant is switched off (the caller asks with false).
 */
final class DependantOffers
{
    /** @return array{consentNeeded: bool, ownAccountOffered: bool, consentUrl: string|null} */
    public static function of(string $personId, bool $viewerManages, bool $consentDue, bool $ownAccountOffered): array
    {
        $due = $viewerManages && $consentDue;

        return ['consentNeeded' => $due, 'ownAccountOffered' => $viewerManages && $ownAccountOffered, 'consentUrl' => $due ? "/app/people/{$personId}/consents/renew" : null];
    }
}
