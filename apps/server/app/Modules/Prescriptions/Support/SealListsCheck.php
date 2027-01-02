<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Core\Health\HealthCheck;
use App\Core\Time\Clock;
use Illuminate\Contracts\Foundation\Application;
use RuntimeException;

/**
 * Red when somebody could change or take away the nightly lists of seals: then a deleted prescription, or one sealed anew with a stolen key, would
 * not be found any more (plan-WP-17 decision 23). It asks the store, not our settings.
 */
final readonly class SealListsCheck implements HealthCheck
{
    public function __construct(private SealLists $lists, private SealListStore $store, private Clock $clock, private Application $app) {}

    public function name(): string
    {
        return 'seal_lists';
    }

    public function run(): void
    {
        $problem = $this->store->problem($this->lists->last(), $this->clock->now(), mustLock: $this->app->isProduction());
        if ($problem !== null) {
            throw new RuntimeException("seal_lists: {$problem}");
        }
    }
}
