<?php

declare(strict_types=1);

use App\Core\People\Contracts\WayBack;
use App\Modules\Accounts\Actions\Consent\DeletionOfWithdrawal;
use App\Modules\Accounts\Actions\Consent\DeletionOnWithdrawal;
use App\Modules\Accounts\Jobs\EraseDuePersonJob;
use App\Modules\Accounts\Jobs\OwnAccountAgeJob;
use App\Modules\Accounts\Jobs\RunDueDeletionsJob;
use App\Modules\Accounts\Jobs\SendDeletionNoticeJob;
use App\Modules\Accounts\Models\Person;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use League\OpenAPIValidation\PSR7\OperationAddress;
use League\OpenAPIValidation\PSR7\ValidatorBuilder;
use Nyholm\Psr7\Factory\Psr17Factory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsPagesContract;
use Tests\Support\DeletionFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * plan-WP-08 group F, part F0: every route, schedule line and binding of the deletion wait (decision 51) and the
 * own-account move (decision 38) as data: who may call it, its limiter, its step-up. No route leads to the erasure.
 */

const DELR_ROUTES = [
    'GET app/sign-in/gates/keep-account' => ['guest-surface:app', 'auth-page', 'throttle:public'],
    'POST app/sign-in/gates/keep-account' => ['guest-surface:app', 'auth-page', 'throttle:second_step'],
    'POST app/data-requests/{req}/keep' => ['auth', 'device-session', 'surface:app', 'idle', 'auth-page', 'can:accounts.data_rights.request_own', 'throttle:api'],
    'GET app/people/{person}/own-account' => ['auth', 'device-session', 'surface:app', 'idle', 'consent-current', 'auth-page', 'can:accounts.dependants.manage', 'throttle:api', 'person:manage'],
    'POST app/people/{person}/own-account' => ['auth', 'device-session', 'surface:app', 'idle', 'consent-current', 'auth-page', 'can:accounts.dependants.manage', 'throttle:api', 'person:manage', 'step_up'],
    'DELETE app/people/{person}/own-account/{invitation}' => ['auth', 'device-session', 'surface:app', 'idle', 'consent-current', 'auth-page', 'can:accounts.dependants.manage', 'throttle:api', 'person:manage'],
    'GET app/family/stay' => ['auth', 'device-session', 'surface:app', 'idle', 'consent-current', 'auth-page', 'can:accounts.profile.edit_own', 'throttle:api'],
    'POST app/family/stay' => ['auth', 'device-session', 'surface:app', 'idle', 'consent-current', 'auth-page', 'can:accounts.profile.edit_own', 'throttle:api'],
    'POST admin/data-requests/{req}/accept-deletion' => ['auth', 'device-session', 'surface:admin', 'idle', 'can:accounts.deletion.accept', 'throttle:api', 'step_up'],
    'POST admin/data-requests/{req}/notice-again' => ['auth', 'device-session', 'surface:admin', 'idle', 'can:accounts.deletion.accept', 'throttle:api', 'step_up'],
    'POST admin/data-requests/{req}/undo-accept' => ['auth', 'device-session', 'surface:admin', 'idle', 'can:accounts.deletion.accept', 'throttle:api', 'step_up'],
    'POST api/v1/auth/gates/keep-account' => ['throttle:second_step'],
    'POST api/v1/data-requests/{req}/keep' => ['auth:sanctum', 'token-fresh', 'can:accounts.data_rights.request_own', 'throttle:api'],
    'POST api/v1/profiles/{person}/move-to-own-account' => ['auth:sanctum', 'token-fresh', 'consent-current', 'can:accounts.dependants.manage', 'throttle:api', 'person:manage', 'step_up'],
];

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

function delrMatchesOpenApi(string $path, TestResponse $response): void
{
    $factory = new Psr17Factory;
    (new ValidatorBuilder)->fromYamlFile(base_path('openapi/openapi.yaml'))->getResponseValidator()
        ->validate(new OperationAddress($path, 'post'), (new PsrHttpFactory($factory, $factory, $factory, $factory))->createResponse($response->baseResponse));
}

/** The one schedule line of this job. @param class-string $job */
function delrLine(string $job): Event
{
    $lines = array_values(array_filter(app(Schedule::class)->events(), fn (Event $event): bool => $event->description === $job));
    expect($lines)->toHaveCount(1);

    return $lines[0];
}

it('guards each route of the wait and of the own-account move as the route table says', function (string $route, array $guards): void {
    [$method, $uri] = explode(' ', $route, 2);
    $found = collect(Route::getRoutes()->getRoutes())->filter(fn ($candidate): bool => $candidate->uri() === $uri && in_array($method, $candidate->methods(), true))->values();

    expect($found)->toHaveCount(1);
    $middleware = array_values(array_filter($found[0]->gatherMiddleware(), fn (string $guard): bool => ! in_array($guard, ['web', 'api'], true) && ! str_contains($guard, '\\')));
    expect($middleware)->toBe($guards);
})->with(array_map(fn (string $route): array => [$route, DELR_ROUTES[$route]], array_combine(array_keys(DELR_ROUTES), array_keys(DELR_ROUTES))));

it('has no route that could start the end of a deletion', function (): void {
    $uris = collect(Route::getRoutes()->getRoutes())->map(fn ($route): string => $route->uri().' '.$route->getName());

    expect($uris->filter(fn (string $uri): bool => preg_match('/run-deletion|erase|due-deletion/', $uri) === 1)->values()->all())->toBe([]);
});

it('runs the due deletions every hour from 10:00 to 17:00 Dhaka, the run of 17:00 included', function (): void {
    $line = delrLine(RunDueDeletionsJob::class);
    $runs = [];
    foreach (range(0, 23) as $hour) {
        // A scheduler starts a few seconds after the minute.
        $this->travelTo(CarbonImmutable::parse(sprintf('2027-01-05 %02d:00:07', $hour), 'Asia/Dhaka'));
        if ($line->isDue(app()) && $line->filtersPass(app())) {
            $runs[] = $hour;
        }
    }
    $this->travelTo(CarbonImmutable::parse('2027-01-05 11:30:00', 'Asia/Dhaka'));

    expect($runs)->toBe([10, 11, 12, 13, 14, 15, 16, 17])
        ->and($line->isDue(app()))->toBeFalse()
        ->and($line->withoutOverlapping)->toBeTrue();
});

it('looks for people at the own-account age daily at 06:00 Dhaka', function (): void {
    $line = delrLine(OwnAccountAgeJob::class);

    expect($line->expression)->toBe('0 6 * * *')->and((string) $line->timezone)->toBe('Asia/Dhaka')->and($line->withoutOverlapping)->toBeTrue();
});

it('gives one job a request, three tries, on the maintenance queue', function (string $job): void {
    $made = new $job('0198c0de-0000-7000-8000-000000000001');

    expect($made)->toBeInstanceOf(ShouldBeUnique::class)
        ->and($made->uniqueId())->toBe('0198c0de-0000-7000-8000-000000000001')
        ->and($made->tries)->toBe(3)
        ->and($made->queue)->toBe('maintenance');
})->with([SendDeletionNoticeJob::class, EraseDuePersonJob::class]);

it('opens the deletion request of a withdrawn required consent itself', function (): void {
    expect(app(DeletionOnWithdrawal::class))->toBeInstanceOf(DeletionOfWithdrawal::class);
});

it('tells the app at the gate the last day to come back and whether the required tick is due', function (bool $given): void {
    $user = FlowsFixtures::patient(true, true);
    $person = Person::query()->where('user_id', $user->id)->firstOrFail();
    if (! $given) {
        $this->clock->advance('1 minute');
        FlowsFixtures::consent($user, $person->id, 'withdrawn');
    }
    $request = DeletionFixtures::off($person);

    $answer = FlowsFixtures::apiSignIn($user->refresh())->assertOk();

    delrMatchesOpenApi('/auth/pin/verify', $answer);
    expect($answer->json('gate'))->toBe('switched_off')
        ->and($answer->json('erase_after'))->toBe(CarbonImmutable::parse($request->erase_after)->utc()->toIso8601ZuluString())
        ->and($answer->json('consent_needed'))->toBe(! $given);
})->with(['the consent stands' => [true], 'it was withdrawn' => [false]]);

it('says nothing about a date before the PIN, and nothing about an account in use', function (): void {
    $user = FlowsFixtures::patient();
    expect(app(WayBack::class)->of($user->id))->toBeNull();
    DeletionFixtures::off(Person::query()->where('user_id', $user->id)->firstOrFail());

    $beforePin = FlowsFixtures::apiSignIn($user->refresh(), pin: null)->assertOk();

    expect($beforePin->json())->not->toHaveKey('erase_after')->not->toHaveKey('consent_needed')
        ->and($beforePin->json('next_step'))->toBe('second_step');
});

it('gives each managing adult the way to keep a switched-off child on the family page, and nobody else', function (): void {
    [$holder, , $group, $child] = RightsFixtures::family();
    [$manager, $second] = PeopleFixtures::patient('Second');
    [$other, $third] = PeopleFixtures::patient('Third');
    PeopleFixtures::adult($group, $second, true);
    PeopleFixtures::adult($group, $third, false);
    $row = function ($viewer) use ($child): array {
        PeopleFixtures::web($viewer);
        [$component, $props] = PeopleFixtures::page('/app/family');
        expect(AccountsPagesContract::mismatches($component, $props))->toBe([]);

        return collect($props['groups'])->flatMap(fn (array $group): array => $group['members'])->firstWhere('personId', $child->id);
    };
    expect($row($holder)['keep'])->toBeNull();

    $request = DeletionFixtures::off($child, $holder);
    $keep = ['url' => "/app/data-requests/{$request->id}/keep", 'until' => CarbonImmutable::parse($request->erase_after)->utc()->toIso8601ZuluString()];

    expect($row($holder)['keep'])->toBe($keep)
        ->and($row($manager)['keep'])->toBe($keep)
        ->and($row($other)['keep'])->toBeNull();
});

it('offers no "keep" for a switched-off adult: they keep the own account when they sign in', function (): void {
    [$holder, , $group] = RightsFixtures::family();
    [, $adult] = PeopleFixtures::patient('Adult');
    PeopleFixtures::adult($group, $adult, true);
    DeletionFixtures::off($adult);
    PeopleFixtures::web($holder);

    [, $props] = PeopleFixtures::page('/app/family');
    $row = collect($props['groups'])->flatMap(fn (array $group): array => $group['members'])->firstWhere('personId', $adult->id);

    expect($row['notInUse'])->toBeTrue()->and($row['keep'])->toBeNull();
});
