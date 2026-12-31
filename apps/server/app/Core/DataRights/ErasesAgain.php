<?php

declare(strict_types=1);

namespace App\Core\DataRights;

/** Erases a person a second time, because the database came back from a copy in which they still stand (plan-WP-25 decision 14). */
interface ErasesAgain
{
    /** @return bool false: a legal hold stands in the way, nothing was erased */
    public function eraseAgain(string $personId): bool;
}
