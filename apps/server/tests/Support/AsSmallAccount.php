<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * `uses(AsSmallAccount::class)`: every test of the file works as the app does on a server, with an account that owns nothing. Only the seeders
 * run as the owner, as they do there.
 */
trait AsSmallAccount
{
    /** Called by the framework after the transaction of the test has begun. */
    protected function setUpAsSmallAccount(): void
    {
        SmallAccount::stepIn(SmallAccount::make());
    }

    public function seed($class = 'Database\\Seeders\\DatabaseSeeder')
    {
        SmallAccount::asOwner(fn () => parent::seed($class));

        return $this;
    }
}
