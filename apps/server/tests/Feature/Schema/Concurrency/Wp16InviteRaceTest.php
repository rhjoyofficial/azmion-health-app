<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Crypto\InviteCodeMac;
use App\Models\User;
use App\Modules\Calls\Actions\Invite\InviteToCall;
use App\Modules\Calls\Actions\Invite\JoinByCode;
use App\Modules\Calls\Actions\Invite\TakeBackInvitation;
use App\Modules\Calls\Models\CallInvite;
use Illuminate\Support\Str;
use Tests\Support\CallScene;
use Tests\Support\PeopleFixtures;
use Tests\Support\RacePair;

/*
 * The invitations into a call (plan-WP-16 decision 6) with the REAL Actions on two connections that commit: one invitation per number,
 * each guess counted, and a code that was taken back in the same moment opens nothing.
 */

const INVITE16_CODE = '482913';

beforeEach(function (): void {
    $this->pair = new RacePair;
    $this->scene = CallScene::inARace($this->pair);
    $this->uncle = $this->pair->committed(fn (): User => PeopleFixtures::patient('Uncle Kamal')[0]);
});

afterEach(function (): void {
    CallScene::afterTheRace($this->pair);
    $this->pair->down();
});

function invite16_open(CallScene $scene, User $uncle, RacePair $pair): string
{
    return $pair->committed(function () use ($scene, $uncle): string {
        $id = (string) Str::uuid7();
        CallInvite::factory()->create([
            'id' => $id, 'consult_id' => $scene->consultId, 'invited_user_id' => null, 'invited_by' => $scene->patient->id, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, (string) $uncle->phone_enc),
            'phone_last3' => '123', 'code_hash' => InviteCodeMac::of($id, INVITE16_CODE), 'expires_at' => $scene->clock->now()->addMinutes(30),
        ]);

        return $id;
    });
}

function invite16_guess(User $user, string $code): string
{
    app()->forgetScopedInstances();

    return app(JoinByCode::class)->handle($user, $code, 1, 'en');
}

it('leaves one invitation when one number is asked twice at once', function (string $level): void {
    $scene = $this->scene;
    $phone = (string) $this->uncle->phone_enc;
    $ask = function () use ($scene, $phone): bool {
        app()->forgetScopedInstances();
        app(InviteToCall::class)->handle($scene->patient, $scene->consultId, $phone);

        return true;
    };
    $answer = $this->pair->raceThenAgain($level, $ask, $ask);

    expect($answer)->toBe(['waited' => true, 'value' => true, 'error' => null])
        ->and($this->pair->on(fn (): array => [CallInvite::query()->count(), CallInvite::query()->whereNull('revoked_at')->count()]))->toBe([2, 1]);
})->with(RacePair::LEVELS);

it('opens nothing with a code that is taken back in the same moment', function (string $level): void {
    $scene = $this->scene;
    $id = invite16_open($scene, $this->uncle, $this->pair);
    $uncle = $this->uncle;
    $answer = $this->pair->raceThenAgain($level,
        function () use ($scene, $id): void {
            app()->forgetScopedInstances();
            app(TakeBackInvitation::class)->handle($scene->patient, $scene->consultId, $id);
        },
        fn (): string => invite16_guess($uncle, INVITE16_CODE),
    );

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'code_wrong'])
        ->and($this->pair->on(fn (): int => CallInvite::query()->whereNotNull('accepted_at')->count()))->toBe(0);
})->with(RacePair::LEVELS);

it('lets one of two requests with the right code in', function (string $level): void {
    invite16_open($this->scene, $this->uncle, $this->pair);
    $uncle = $this->uncle;
    $guess = fn (): string => invite16_guess($uncle, INVITE16_CODE);
    $answer = $this->pair->raceThenAgain($level, $guess, $guess);

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'code_wrong'])
        ->and($this->pair->on(fn (): int => CallInvite::query()->whereNotNull('accepted_at')->count()))->toBe(1);
})->with(RacePair::LEVELS);
