<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

/**
 * Why a dependant is removed (plan-WP-08 decision 13). A fixed list, never typed text: the reason stays in the audit log,
 * which nothing can clean up later (review RW8A-SEC, L10). Words: `accounts.removal_reason.*`.
 */
enum RemovalReason: string
{
    case AddedByMistake = 'added_by_mistake';
    case NoLongerManaged = 'no_longer_managed';
    case Other = 'other';
}
