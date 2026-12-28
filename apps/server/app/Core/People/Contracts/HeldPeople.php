<?php

declare(strict_types=1);

namespace App\Core\People\Contracts;

/**
 * Whose rows stay because somebody ordered it (a legal hold, plan-WP-15 decision 40), for a clean-up in Core that deletes many rows at
 * once. Accounts answers. There is no "nobody is held" to fall back on: a clean-up that finds nobody bound deletes nothing that leads
 * to a person.
 */
interface HeldPeople
{
    /**
     * An SQL condition over one row: the person it is about is held, or the person whose login got it. Never NULL.
     *
     * @param  literal-string  $person  the column with the person id and its table, written in the code, never input
     * @param  literal-string  $login  the column with the user id and its table
     * @return literal-string
     */
    public function sql(string $person, string $login): string;
}
