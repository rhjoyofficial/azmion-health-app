<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Booking\Models\AssistSession;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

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

    /** What the page of the worker sends, as the browser does. @param  array<string, mixed>  $data  @return TestResponse<Response> */
    public static function send(string $path, array $data = []): TestResponse
    {
        $response = test()->withHeaders(SettingsFixtures::inertia('http://localhost/hw'))->post('/hw/'.$path, $data);
        test()->flushHeaders();

        return $response;
    }

    /** @return array<string, mixed> the props of the page of the worker */
    public static function page(): array
    {
        $response = test()->withHeaders(SettingsFixtures::inertia())->get('/hw');
        test()->flushHeaders();

        return $response->assertOk()->json('props');
    }

    /** Looks the number up, asks for the code and reads it as the patient would. */
    public static function code(string $phone): string
    {
        self::send('lookup', ['phone' => $phone])->assertStatus(303);
        self::send('sessions')->assertStatus(303)->assertSessionMissing('auth_problem');

        return (string) FlowsFixtures::code($phone);
    }

    /** What a health worker types about somebody new, with a line of $change in its place. @param  array<string, mixed>  $change  @return array<string, mixed> */
    public static function typed(array $change = []): array
    {
        return [...['name' => 'Rahima Begum', 'birth_date' => '12/04/1990', 'sex' => 'female', 'upazila_id' => AccountsFlowsFixtures::upazila(), 'preferred_language' => 'bn'], ...$change];
    }

    /** What the patient ticks on the screen of the worker, and the code they read out. @param  array<string, mixed>  $change  @return array<string, mixed> */
    public static function agreed(string $code, array $change = []): array
    {
        return [...['code' => $code, 'ticks' => ['signup_required' => true, 'signup_optional' => false], 'versions' => AccountsFlowsFixtures::versions(), 'shownLocale' => 'bn'], ...$change];
    }

    /** Looks the number up, types who it is and reads the code as the patient would. @param  array<string, mixed>  $change */
    public static function registerCode(string $phone, array $change = []): string
    {
        self::send('lookup', ['phone' => $phone])->assertStatus(303);
        self::send('patients', self::typed($change))->assertStatus(303)->assertSessionHasNoErrors()->assertSessionMissing('auth_problem');

        return (string) FlowsFixtures::code($phone);
    }

    /** The answer of a new request. */
    public static function basis(User $worker, Person $person, Scope $scope = Scope::Bookings): ?PersonBasis
    {
        app()->forgetScopedInstances();

        return app(PersonAccess::class)->basis($worker->fresh() ?? $worker, $person->id, $scope);
    }
}
