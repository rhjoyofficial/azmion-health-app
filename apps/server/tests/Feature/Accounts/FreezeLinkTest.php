<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Actions\ConfirmPhoneChange;
use App\Modules\Accounts\Actions\StartPhoneChange;
use App\Modules\Foundation\Actions\UnlockAccount;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;

// plan-WP-07 decision 38, R12: the "this was not me" link sent to the old number after a phone move.

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
});

/** A finished phone move; returns [the user, the freeze token from the old number's SMS]. */
function freezeLinkAfterMove(): array
{
    $user = FlowsFixtures::patient();
    $old = (string) $user->phone_enc;
    $new = FlowsFixtures::phone();
    $started = app(StartPhoneChange::class)->handle($user, Surface::PatientApp, $new, 'bn');
    app(ConfirmPhoneChange::class)->handle($user, Surface::PatientApp, $started['ticket'], $started['requestId'],
        AccountsFlowsFixtures::codeFor($old), AccountsFlowsFixtures::codeFor($new), null);

    return [$user->refresh(), (string) AccountsFlowsFixtures::freezeToken($old)];
}

it('GET shows a confirm page and changes nothing; POST freezes the account, signs every device out and queues the support task', function (): void {
    [$user, $token] = freezeLinkAfterMove();
    [, $deviceId] = FlowsFixtures::appToken($user);

    $this->get("/freeze/{$token}")->assertOk()->assertInertia(fn ($page) => $page->component('website/freeze')->where('state', 'confirm'));
    expect($user->refresh()->status)->toBe('active');

    $this->post("/freeze/{$token}")->assertOk()->assertInertia(fn ($page) => $page->where('state', 'done'));

    expect($user->refresh()->status)->toBe('locked')
        ->and(FlowsFixtures::tokens($deviceId))->toBe(0)
        ->and(FactorsFixtures::audits($user->id))->toContain('account.frozen_by_link')
        ->and(FactorsFixtures::audits($user->id))->toContain('support.task_queued');
});

it('the link works once; a used, tampered or expired link shows the invalid page and changes nothing', function (string $case): void {
    [$user, $token] = freezeLinkAfterMove();

    $link = match ($case) {
        'used' => (function () use ($token, $user): string {
            $this->post("/freeze/{$token}")->assertOk();
            app(UnlockAccount::class)->handle(FactorsFixtures::user(['ADM']), $user->id, 'Owner verified');

            return $token;
        })(),
        'tampered' => strrev($token),
        'expired' => (function () use ($token): string {
            $this->clock->advance('PT73H');

            return $token;
        })(),
    };

    $this->post("/freeze/{$link}")->assertOk()->assertInertia(fn ($page) => $page->where('state', 'invalid'));
    expect($user->refresh()->status)->toBe('active');
})->with(['used', 'tampered', 'expired']);

it('the link page is no-store and the token reaches no audit row and no prop but the confirm URL (R12)', function (): void {
    [$user, $token] = freezeLinkAfterMove();

    $answer = $this->get("/freeze/{$token}");

    expect((string) $answer->headers->get('Cache-Control'))->toContain('no-store');
    expect(str_contains(collect(DB::select('SELECT row_to_json(a)::text AS j FROM audit_logs a'))->pluck('j')->implode("\n"), $token))->toBeFalse()
        // The token is in the link itself (decision 38); the page repeats it only as the confirm form's own URL.
        ->and(str_contains((string) json_encode(collect($answer->viewData('page')['props'])->except('actions')->all()), $token))->toBeFalse()
        ->and($answer->viewData('page')['props']['actions']['confirm'])->toBe("/freeze/{$token}");
    expect(User::query()->find($user->id)?->status)->toBe('active');
});

it('sends no referrer with any of its three answers, as the token is in the address (review RW8D2, L-3)', function (): void {
    [, $token] = freezeLinkAfterMove();

    $answers = ['confirm' => $this->get("/freeze/{$token}"), 'done' => $this->post("/freeze/{$token}"), 'invalid' => $this->post("/freeze/{$token}"), 'gone' => $this->get("/freeze/{$token}")];

    foreach ($answers as $answer) {
        $answer->assertOk()->assertHeader('Referrer-Policy', 'no-referrer');
    }
    expect(array_map(fn ($answer) => $answer->viewData('page')['props']['state'], $answers))
        ->toBe(['confirm' => 'confirm', 'done' => 'done', 'invalid' => 'invalid', 'gone' => 'invalid']);
});
