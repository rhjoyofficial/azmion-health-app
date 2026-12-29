<?php

declare(strict_types=1);

use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Modules\Calls\Actions\Room\AskToken;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Support\CallProblem;
use App\Modules\Calls\Support\PracticeLock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CallScene;
use Tests\Support\MessageFixtures;

uses(RefreshDatabase::class);

/* plan-WP-16 decision 1: until the recording runs, no real patient gets a place in a call. Three locks, each alone is enough. */

/** @return array{0: string, 1: int} the code and the status of the refusal */
function call16_lock(CallScene $scene): array
{
    app()->forgetScopedInstances();
    try {
        app(AskToken::class)->handle($scene->patient, $scene->consultId);
    } catch (CallProblem $e) {
        return [$e->problem, $e->status];
    }

    return ['let in', 200];
}

beforeEach(fn () => $this->scene = CallScene::booked());

it('gives no token outside the practice machine, and none without the sample mode', function (): void {
    foreach (['production', 'staging', 'acceptance'] as $environment) {
        app()->detectEnvironment(fn (): string => $environment);
        expect(call16_lock($this->scene))->toBe(['practice_only', 503]);
    }
    app()->detectEnvironment(fn (): string => 'testing');
    app(SettingsService::class)->set('system.sample_mode', false, SettingScope::global(), 'Going live in the test');

    expect(call16_lock($this->scene))->toBe(['practice_only', 503])->and(CallSession::query()->count())->toBe(0)->and(CallParticipant::query()->count())->toBe(0);
});

it('gives no token with the switch off, and lets a running call go on', function (): void {
    $this->scene->talking(30);
    MessageFixtures::setting('calls.enabled', false);
    app()->forgetScopedInstances();
    expect(app(PracticeLock::class)->isOpen())->toBeFalse()->and(call16_lock($this->scene))->toBe(['call_service_unavailable', 503]);
    $this->scene->run(60);

    expect($this->scene->state()[0])->toBe('in_progress')->and($this->scene->session()->together_seconds)->toBeGreaterThanOrEqual(85);
});

it('is shut when the settings cannot be read', function (): void {
    DB::table('setting_definitions')->where('key', 'calls.enabled')->delete();
    app(SettingsService::class)->forget(['calls.enabled']);

    expect(call16_lock($this->scene)[1])->toBe(503);
});

it('writes "without a recording" by itself in no row', function (): void {
    $this->scene->talking(30);

    expect(DB::table('call_sessions')->pluck('gate_reason')->unique()->all())->toBe(['practice']);
});
