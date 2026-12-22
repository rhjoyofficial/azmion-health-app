<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\StepUpGate;
use App\Models\User;
use App\Modules\Accounts\Support\SensitiveAction;
use App\Modules\Foundation\Support\AuthProblem;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Route;
use Tests\Support\AccessFixtures;
use Tests\Support\FactorsFixtures;

/*
 * plan-WP-08 decision 46 (review R10): step-up and the PIN-reset cool-off. Step 1 builds the guard every Action on
 * the list calls, SensitiveAction::check(); the data-driven pass over the routes of decision 46 (web and API, each
 * action refused without a fresh step-up, refused in the cool-off, passing with both, and the narrowing twins passing
 * with neither) is added here by the lead in step 4, once the routes exist.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

function sulFresh(bool $fresh): void
{
    app()->instance(StepUpGate::class, new class($fresh) implements StepUpGate
    {
        public function __construct(private readonly bool $fresh) {}

        public function isFresh(): bool
        {
            return $this->fresh;
        }
    });
}

/** @return array{0: string, 1: int, 2: ?int}|null the problem SensitiveAction::check() threw, or null when it passed */
function sulCheck(User $user): ?array
{
    try {
        app(SensitiveAction::class)->check($user);

        return null;
    } catch (AuthProblem $problem) {
        return [$problem->problem, $problem->status, $problem->minutes];
    }
}

it('refuses with 403 step_up_required when the step-up is not fresh', function (): void {
    sulFresh(false);

    expect(sulCheck(FactorsFixtures::user(['PAT'])))->toBe(['step_up_required', 403, null]);
});

it('refuses with 409 cooloff_active and the minutes left during the cool-off after a PIN reset, even with a fresh step-up', function (): void {
    sulFresh(true);
    $user = FactorsFixtures::user(['PAT']);
    // security.pin_reset_cooloff_hours is 24 by default: reset 23 hours and 30 minutes ago leaves 30 minutes.
    $user->forceFill(['pin_reset_at' => CarbonImmutable::now()->subHours(23)->subMinutes(30)])->save();

    expect(sulCheck($user->refresh()))->toBe(['cooloff_active', 409, 30]);
});

it('asks for the step-up first when both are missing (the middleware answers the same)', function (): void {
    sulFresh(false);
    $user = FactorsFixtures::user(['PAT']);
    $user->forceFill(['pin_reset_at' => CarbonImmutable::now()->subHour()])->save();

    expect(sulCheck($user->refresh())[0])->toBe('step_up_required');
});

it('passes with a fresh step-up and no cool-off, and again once the cool-off has ended', function (): void {
    sulFresh(true);
    $user = FactorsFixtures::user(['PAT']);

    expect(sulCheck($user))->toBeNull();

    $user->forceFill(['pin_reset_at' => CarbonImmutable::now()->subHours(25)])->save();

    expect(sulCheck($user->refresh()))->toBeNull();
});

/*
 * W8S2-14, closed by the lead's decision of 22 Dec 2026: the guard throws Foundation's AuthProblem('cooloff_active'),
 * whose API title reads lang/json/auth_errors only. auth_errors therefore holds the key, with the meaning of
 * accounts_errors.cooloff_active, so the API answer carries words in Bangla and in English, never the bare code. An
 * Inertia page gets the code and the minutes in the `auth_problem` flash and shows the words of the same key
 * (problemText in kit/auth/code-step.tsx reads `auth_errors.<code>` with `{m}`).
 */

const SUL_COOLOFF_WORDS = [
    'bn' => 'আপনার পিন কিছুক্ষণ আগে রিসেট করা হয়েছে। 30 মিনিট পরে এটি করতে পারবেন।',
    'en' => 'Your PIN was reset recently. You can do this in 30 minutes.',
];

/** A patient whose PIN was reset 23 hours and 30 minutes ago (30 minutes of the 24-hour cool-off left), step-up fresh. */
function sulCooloffUser(): User
{
    sulFresh(true);
    $user = FactorsFixtures::user(['PAT']);
    $user->forceFill(['pin_reset_at' => CarbonImmutable::now()->subHours(23)->subMinutes(30)])->save();

    return $user->refresh();
}

/** Probe routes that run the guard for $user: one in the api group (problem+json), one in the web group (Inertia). */
function sulCooloffProbes(User $user): void
{
    Route::middleware('api')->post('/api/v1/_test/cooloff', function () use ($user) {
        app(SensitiveAction::class)->check($user);

        return response()->noContent();
    });
    Route::middleware('web')->post('/_test/cooloff', function () use ($user) {
        app(SensitiveAction::class)->check($user);

        return response()->noContent();
    });
}

it('answers cooloff_active on the API with the words of the language asked for, not the code', function (string $locale): void {
    sulCooloffProbes(sulCooloffUser());

    $answer = $this->postJson('/api/v1/_test/cooloff', [], ['Accept-Language' => $locale]);

    $answer->assertStatus(409)->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'cooloff_active')
        ->assertJsonPath('minutes', 30)
        ->assertJsonPath('title', SUL_COOLOFF_WORDS[$locale]);
    expect($answer->json('title'))->not->toBe('cooloff_active');
})->with(['bn', 'en']);

it('gives cooloff_active the same English words as accounts_errors.cooloff_active (the decision: reuse its words)', function (): void {
    $accounts = str_replace('{m}', '30', (string) trans('accounts_errors.cooloff_active', [], 'en'));

    expect(SUL_COOLOFF_WORDS['en'])->toBe($accounts)
        ->and(trans('auth_errors.cooloff_active', [], 'en'))->toBe(trans('accounts_errors.cooloff_active', [], 'en'));
});

it('sends an Inertia page back with cooloff_active and the minutes, and the page has the words for that code in bn and en', function (string $locale): void {
    sulCooloffProbes(sulCooloffUser());
    $this->withoutMiddleware(ValidateCsrfToken::class);

    $this->from('/app/account')->post('/_test/cooloff', [], ['X-Inertia' => 'true'])
        ->assertStatus(303)->assertRedirect('/app/account')
        ->assertSessionHas(AuthProblem::FLASH, ['code' => 'cooloff_active', 'minutes' => 30]);

    $key = 'auth_errors.cooloff_active';
    $words = trans($key, [], $locale);
    expect($words)->toBeString()->not->toBe($key)->toContain('{m}')
        ->and(str_replace('{m}', '30', (string) $words))->toBe(SUL_COOLOFF_WORDS[$locale]);
})->with(['bn', 'en']);
