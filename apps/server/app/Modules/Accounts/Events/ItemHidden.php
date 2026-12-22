<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Events;

/**
 * A person, or who manages them, hid one item (plan-WP-08 decision 18). Told inside the transaction of the write, so what a listener
 * changes stands or falls with it: a listener must not be queued and must not catch its own failure. Ids only, no title.
 */
final readonly class ItemHidden
{
    /**
     * @param  string  $itemType  a HiddenItemType value
     * @param  string|null  $hiddenFromUserId  the one user it was hidden from; null: everyone but the person and the family managers
     */
    public function __construct(
        public string $personId,
        public string $itemType,
        public string $itemId,
        public ?string $hiddenFromUserId,
    ) {}
}
