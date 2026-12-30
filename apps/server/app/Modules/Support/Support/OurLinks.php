<?php

declare(strict_types=1);

namespace App\Modules\Support\Support;

/**
 * What staff write is read by a person outside (plan-WP-15 decision 21): the only address that may stand in it is one of ours. A
 * wrong link in a message "from us" is how people are robbed of their account.
 */
final class OurLinks
{
    /** @throws SupportProblem 422 */
    public static function check(string $text, string $field = 'body'): void
    {
        if (WebAddresses::foreign($text)) {
            throw new SupportProblem('foreign_link', 422, $field);
        }
    }
}
