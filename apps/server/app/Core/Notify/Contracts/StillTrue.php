<?php

declare(strict_types=1);

namespace App\Core\Notify\Contracts;

use Carbon\CarbonImmutable;

/**
 * Is what this message says still true (plan-WP-15 decision 13)? Asked like MayStillHear. A "no" ends the message, and its key is
 * free again: when it becomes true once more, it may be told once more.
 *
 * The owner of the thing binds it for its `about_type`: `AskAgain::about('booking', fn () => ...)`. For a thing where there is
 * nothing to ask, the owner says so with NothingToAsk. A type that nobody answers for sends nothing.
 */
interface StillTrue
{
    /**
     * @param  string  $id  the id of the thing
     * @param  string  $templateKey  what is said about it: "moved" is true under other conditions than "confirmed"
     * @param  CarbonImmutable|null  $validUntil  as the sender set it; a reminder puts the start of the consult there
     */
    public function isStillTrue(string $id, string $templateKey, ?CarbonImmutable $validUntil): bool;
}
