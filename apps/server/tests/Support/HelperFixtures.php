<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Booking\Models\AssistSession;

/** A health worker and the patient they help (plan-WP-24, part 24c). A class, so no two files declare the same function. */
final class HelperFixtures
{
    /** One of our staff with the role of a health worker, a phone and a second step. */
    public static function worker(): User
    {
        return AccessFixtures::staff(['HW'], 'Rina Helper');
    }

    /** @param  array<string, mixed>  $values */
    public static function session(User $worker, Person $person, array $values = []): AssistSession
    {
        return AssistSession::factory()->create(['health_worker_user_id' => $worker->id, 'person_id' => $person->id, ...$values]);
    }

    /** The answer of a new request. */
    public static function basis(User $worker, Person $person, Scope $scope = Scope::Bookings): ?PersonBasis
    {
        app()->forgetScopedInstances();

        return app(PersonAccess::class)->basis($worker->fresh() ?? $worker, $person->id, $scope);
    }
}
