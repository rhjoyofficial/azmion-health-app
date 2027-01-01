<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Http\ETag;
use App\Models\User;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\PrivacyRule;
use App\Modules\Accounts\Support\SensitiveAction;
use App\Modules\Foundation\Support\AuthProblem;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\ActingFor;
use Tests\Support\ConsentFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\MoveFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * plan-WP-08 decision 46 (review R10): step-up and the PIN-reset cool-off. Step 1 builds the guard every Action on
 * the list calls, SensitiveAction::check(). Step 4 adds the data-driven pass over the routes of decision 46: web and API,
 * each action refused without a fresh step-up, refused in the cool-off, passing with both, and the narrowing twins
 * passing with neither. The own-account move is group F's: only its routes are on the list here.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

afterEach(function (): void {
    RightsFixtures::cleanFiles();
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

it('says a long wait in hours, rounded up, and a wait of two hours or less in minutes', function (string $locale, int $minutesLeft, string $words): void {
    sulFresh(true);
    $user = FactorsFixtures::user(['PAT']);
    $user->forceFill(['pin_reset_at' => CarbonImmutable::now()->subHours(24)->addMinutes($minutesLeft)])->save();
    sulCooloffProbes($user->refresh());

    $this->postJson('/api/v1/_test/cooloff', [], ['Accept-Language' => $locale])
        ->assertStatus(409)->assertJsonPath('minutes', $minutesLeft)->assertJsonPath('title', $words);
})->with([
    ['en', 1440, 'Your PIN was reset recently. You can do this in 24 hours.'],
    ['en', 121, 'Your PIN was reset recently. You can do this in 3 hours.'],
    ['en', 120, 'Your PIN was reset recently. You can do this in 120 minutes.'],
    ['bn', 1440, 'আপনার পিন কিছুক্ষণ আগে রিসেট করা হয়েছে। 24 ঘণ্টা পরে এটি করতে পারবেন।'],
]);

/*
 * Words that are true for everybody who reads them: a new PIN is also asked for after support moved the number, with no
 * wrong PIN typed; and an invitation that is over is read by the one who sent it too.
 */
it('does not blame wrong PINs for a new PIN, and does not tell the sender to ask for an invitation', function (string $locale, string $pin, string $invitation): void {
    expect(trans('auth_errors.pin_reset_required', [], $locale))->toBe($pin)
        ->and(trans('accounts_errors.invitation_ended', [], $locale))->toBe($invitation);
})->with([
    ['en', 'You need a new PIN. Reset it with a code to your phone.', 'This invitation is no longer open. If it is still needed, a new one must be sent.'],
    ['bn', 'আপনার নতুন পিন দরকার। ফোনে কোড নিয়ে পিন রিসেট করুন।', 'এই আমন্ত্রণ আর খোলা নেই। এখনও দরকার হলে নতুন আমন্ত্রণ পাঠাতে হবে।'],
]);

// Step 4: the routes of decision 46.

/** The Accounts routes that ask for the step-up before the controller runs. The others on the list ask in their Action, because only a part of what they do needs it. */
const SUL_STEP_UP_ROUTES = [
    // WP-07: the own phone number.
    'POST admin/settings/phone', 'POST app/settings/phone', 'POST console/settings/phone', 'POST api/v1/me/phone-change',
    'DELETE api/v1/profiles/{person}', 'DELETE api/v1/profiles/{person}/hidden-items/{rule}',
    'DELETE app/family/{group}/dependants/{dependant}', 'DELETE app/people/{person}/hidden-items/{rule}',
    'POST api/v1/families/{group}/holder', 'POST api/v1/families/{group}/invitations',
    'POST api/v1/profiles/{person}/caregiver-links', 'POST api/v1/profiles/{person}/move-to-own-account',
    'POST app/family/invitations', 'POST app/family/{group}/holder', 'POST app/family/{group}/invitations',
    'POST app/people/{person}/caregivers', 'POST app/people/{person}/own-account', 'PUT app/people/{person}/identity',
    'DELETE admin/legal-holds/{hold}', 'POST admin/consent-texts/{key}/{version}/publish', 'POST admin/data-requests/{req}/accept-deletion',
    'POST admin/data-requests/{req}/notice-again', 'POST admin/data-requests/{req}/undo-accept', 'POST admin/legal-holds', 'POST admin/phone-moves/{move}/approve',
];

it('has the step-up on exactly the routes of the list', function (): void {
    $found = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (str_starts_with($route->getActionName(), 'App\\Modules\\Accounts\\') && in_array('step_up', $route->gatherMiddleware(), true)) {
            $found[] = collect($route->methods())->first(fn (string $method): bool => $method !== 'HEAD').' '.$route->uri();
        }
    }

    expect($found)->toEqualCanonicalizing(SUL_STEP_UP_ROUTES);
});

/**
 * What $user does in $case, on the web or in the app, in a family of their own: Karim holds the group, Salma is an adult
 * who manages nobody, Tuni a dependant, a caregiver has Karim's bookings and consults.
 *
 * @return array{0: User, 1: string, 2: string, 3: array<string, mixed>, 4: array<string, string>} who, method, url, form, extra headers of the app
 */
function sulCase(string $case, string $side): array
{
    [$user, $karim] = PeopleFixtures::patient('Karim Ali');
    $group = PeopleFixtures::group($karim);
    [$salma, $salmaP] = PeopleFixtures::patient('Salma Ali');
    $member = PeopleFixtures::adult($group, $salmaP, manages: false);
    $child = PeopleFixtures::dependant($group);
    ActingFor::asCaregiver($karim, ['bookings', 'consults']);
    $link = CaregiverLink::query()->where('person_id', $karim->id)->sole();
    $web = $side === 'web';
    $person = $web ? "/app/people/{$karim->id}" : "/api/v1/profiles/{$karim->id}";
    $family = $web ? "/app/family/{$group->id}" : "/api/v1/families/{$group->id}";
    $linkUrl = ($web ? '/app' : '/api/v1')."/caregiver-links/{$link->id}";
    $put = $web ? 'put' : 'patch';
    $sharing = function (array $grants) use ($user, $karim, $person, $web): array {
        $version = ETag::ofSet('person_sharing', AccessGrant::query()->where('person_id', $karim->id)->whereNull('revoked_at')->pluck('id')->all());

        return [$user, 'put', "{$person}/sharing", ['grants' => $grants] + ($web ? ['version' => $version] : []), ['If-Match' => $version]];
    };
    $withdraw = function (string $key) use ($user, $karim, $person, $web): array {
        $consent = DB::table('consent_current')->where('person_id', $karim->id)->where('key', $key)->whereNull('purpose')->value('consent_record_id');

        return [$user, 'post', $web ? "{$person}/consents/{$key}/withdraw" : "/api/v1/me/consents/{$consent}/withdraw", [], []];
    };
    $ask = fn (string $type): array => [$user, 'post', $web ? "{$person}/data-requests" : '/api/v1/me/data-requests', ['type' => $type], []];
    $onRequest = fn (string $id, string $what): string => ($web ? '/app' : '/api/v1/me')."/data-requests/{$id}/{$what}";

    return match ($case) {
        'save the address' => [$user, 'put', "{$person}/identity", ['address' => 'House 7, Barguna'], []],
        'invite an adult' => [$user, 'post', "{$family}/invitations", ['phone' => '01711000321', 'confirmed' => true, 'relationship' => 'sibling'], []],
        'invite an adult into the first group' => [PeopleFixtures::patient('Rahima Begum')[0], 'post', '/app/family/invitations', ['phone' => '01711000321', 'confirmed' => true, 'relationship' => 'sibling'], []],
        'hand the family over' => [$user, 'post', "{$family}/holder", ['member_id' => $member->id], []],
        'remove a dependant' => [$user, 'delete', $web ? "{$family}/dependants/{$child->id}" : "/api/v1/profiles/{$child->id}", [], []],
        'invite a caregiver' => [$user, 'post', $web ? "{$person}/caregivers" : "{$person}/caregiver-links",
            ['phone' => '01711000322', 'confirmed' => true, 'scopes' => ['bookings'], 'end_preset_days' => null, 'versions' => ['caregiver_link' => 2]], []],
        'give a caregiver more' => [$user, $put, $linkUrl, ['scopes' => ['bookings', 'consults', 'prescriptions']], []],
        'move the end of a link' => (function () use ($user, $put, $link, $linkUrl): array {
            $soon = CarbonImmutable::now()->addDays(10);
            $link->forceFill(['valid_until' => $soon])->save();
            AccessGrant::query()->where('caregiver_link_id', $link->id)->update(['valid_until' => $soon]);

            return [$user, $put, $linkUrl, ['scopes' => ['bookings', 'consults'], 'end_preset_days' => 90], []];
        })(),
        'share more' => $sharing([$salma->id => ['profile']]),
        'withdraw the required tick' => $withdraw('signup_required'),
        'ask for an export' => $ask('export'),
        'ask for a deletion' => $ask('deletion'),
        'download an export' => [$user, 'get', $onRequest(RightsFixtures::export($user, $karim)[0]->id, 'download'), [], []],
        'show a hidden item again' => [$user, 'delete', "{$person}/hidden-items/".PrivacyRule::factory()->create(['person_id' => $karim->id, 'item_type' => 'consult', 'item_id' => (string) Str::uuid7()])->id, [], []],
        // The narrowing twins.
        'turn AI listening off' => [$user, 'put', "{$person}/ai-listening", ['enabled' => false], []],
        'withdraw the optional tick' => $withdraw('signup_optional'),
        'remove a caregiver' => [$user, 'delete', $linkUrl, [], []],
        'give a caregiver less' => [$user, $put, $linkUrl, ['scopes' => ['bookings']], []],
        'share less' => (function () use ($karim, $salma, $sharing): array {
            PeopleFixtures::share($karim, $salma, ['profile', 'payments']);

            return $sharing([$salma->id => ['profile']]);
        })(),
        'hide an item' => [$user, 'post', "{$person}/hidden-items", ['item_type' => 'consult', 'item_id' => (string) Str::uuid7()], []],
        'cancel a request' => [$user, 'post', $onRequest(DeletionFixtures::asked($karim, $user, ['status' => 'received'])->id, 'cancel'), [], []],
        'keep the record of a dependant' => [$user, 'post', ($web ? '/app' : '/api/v1').'/data-requests/'.DeletionFixtures::off($child, $user)->id.'/keep', [], []],
        'object to a number move' => [$user, 'post', $web ? '/app/phone-moves/'.MoveFixtures::request($user)->id.'/object' : '/api/v1/me/phone-change-requests/'.MoveFixtures::request($user)->id.'/object', [], []],
    };
}

/** Does it and gives the code of the refusal, or null when it went through. */
function sulDo(string $side, array $case, bool $stepUp): ?string
{
    [$user, $method, $url, $form, $headers] = $case;
    if ($side === 'app') {
        $answer = PeopleFixtures::api(strtoupper($method), $url, $form, PeopleFixtures::app($user, $stepUp) + $headers + ['Idempotency-Key' => (string) Str::uuid7()]);
        expect($answer->baseResponse->getStatusCode())->toBe(match ($code = $answer->isSuccessful() ? null : $answer->json('code')) {
            null => $answer->baseResponse->getStatusCode(), 'step_up_required' => 403, 'cooloff_active' => 409, default => $code,
        });

        return $code;
    }
    PeopleFixtures::web($user, $stepUp);
    $answer = $method === 'get' ? PeopleFixtures::visit($url) : PeopleFixtures::form($method, $url, $form);
    $answer->assertSessionHasNoErrors();
    $code = session(AuthProblem::FLASH.'.code');
    expect($answer->baseResponse->getStatusCode())->toBe($method === 'get' && $code === null ? 200 : 303);

    return $code;
}

function sulResetPin(User $user, bool $reset): void
{
    $user->refresh()->forceFill(['pin_reset_at' => $reset ? CarbonImmutable::now()->subHour() : null])->save();
}

it('asks a fresh step-up and the end of the cool-off of every widening action, and lets it through with both', function (string $case, string $side): void {
    // The deletion a withdrawal opens is group F's join; here only that the withdrawal is let through.
    ConsentFixtures::deletions();
    $action = sulCase($case, $side);

    expect(sulDo($side, $action, stepUp: false))->toBe('step_up_required');
    sulResetPin($action[0], true);
    expect(sulDo($side, $action, stepUp: true))->toBe('cooloff_active');
    sulResetPin($action[0], false);
    expect(sulDo($side, $action, stepUp: true))->toBeNull();
})->with(function (): array {
    $rows = [];
    foreach (['invite an adult', 'hand the family over', 'remove a dependant', 'invite a caregiver', 'give a caregiver more', 'move the end of a link', 'share more',
        'withdraw the required tick', 'ask for an export', 'ask for a deletion', 'download an export', 'show a hidden item again'] as $case) {
        $rows["{$case}, web"] = [$case, 'web'];
        $rows["{$case}, app"] = [$case, 'app'];
    }

    // The app has no identity form and no invitation without a group.
    return $rows + ['save the address, web' => ['save the address', 'web'], 'invite an adult into the first group, web' => ['invite an adult into the first group', 'web']];
});

it('never asks either of them of somebody who protects themself', function (string $case, string $side): void {
    $action = sulCase($case, $side);
    sulResetPin($action[0], true);

    expect(sulDo($side, $action, stepUp: false))->toBeNull();
})->with(['turn AI listening off', 'withdraw the optional tick', 'remove a caregiver', 'give a caregiver less', 'share less', 'hide an item', 'cancel a request',
    'keep the record of a dependant', 'object to a number move'])->with(['web', 'app']);

it('asks a fresh step-up of staff before the controller runs', function (string $method, string $url): void {
    $admin = AccessFixtures::staff(['ADM'], 'Sadia Admin');
    RightsFixtures::panel($admin);

    PeopleFixtures::form($method, str_replace('{id}', (string) Str::uuid7(), $url), [], '/admin')->assertStatus(303)
        ->assertSessionHas(AuthProblem::FLASH.'.code', 'step_up_required');
})->with([
    'publish a consent text' => ['post', '/admin/consent-texts/signup_required/1/publish'],
    'accept a deletion' => ['post', '/admin/data-requests/{id}/accept-deletion'],
    'undo the accept' => ['post', '/admin/data-requests/{id}/undo-accept'],
    'send the last notice again' => ['post', '/admin/data-requests/{id}/notice-again'],
    'place a legal hold' => ['post', '/admin/legal-holds'],
    'release a legal hold' => ['delete', '/admin/legal-holds/{id}'],
    'approve a number move' => ['post', '/admin/phone-moves/{id}/approve'],
]);
