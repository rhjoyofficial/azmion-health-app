<?php

declare(strict_types=1);

use App\Modules\AI\Actions\AskAi;
use App\Modules\AI\Actions\RunTask;
use App\Modules\AI\Enums\AiKind;
use App\Modules\AI\Models\AiJob;
use App\Modules\AI\Models\AiVendor;
use App\Modules\AI\Support\MayAnswer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AiServiceFake;
use Tests\Support\SettingsFixtures;

uses(RefreshDatabase::class);

/*
 * THE LOCK OF THE PRACTICE AI (plan-WP-20 decision 5, finding 1 of its review): its lines are made up, so they may never stand in the
 * record of a real patient. And decision 6: a company outside gets nothing that is about a person.
 */

beforeEach(function (): void {
    $this->clock = SettingsFixtures::boot();
    $this->ai = AiServiceFake::boot();
    Queue::fake();
});

function aiLockAsk(): AiJob
{
    return app(AskAi::class)->handle(AiKind::Evaluation, 'doctor.brief', AiVendor::query()->where('key', 'fake')->sole()->id) ?? throw new LogicException('nothing was asked');
}

/** Written past the service of the settings: the switch to real patients has checks of its own. */
function aiLockSampleMode(bool $on): void
{
    DB::table('setting_definitions')->where('key', 'system.sample_mode')->update(['default_value' => json_encode($on)]);
}

it('lets the practice AI answer only on a computer or in a test, and only in sample mode', function (string $environment, bool $isSample, ?string $code): void {
    app()->detectEnvironment(fn (): string => $environment);
    aiLockSampleMode($isSample);

    $job = aiLockAsk();

    expect([$job->status, $job->error])->toBe($code === null ? ['queued', null] : ['unavailable', $code])->and($this->ai->calls)->toBe([]);
})->with([
    ['testing', true, null], ['local', true, null], ['testing', false, 'practice_not_allowed'], ['local', false, 'practice_not_allowed'],
    ['production', true, 'practice_not_allowed'], ['production', false, 'practice_not_allowed'], ['staging', true, 'practice_not_allowed'],
]);

it('throws the answer away when sample mode went off while the practice AI wrote', function (): void {
    $job = aiLockAsk();
    $this->ai->meanwhile = fn () => aiLockSampleMode(false);

    expect(app(RunTask::class)->step($job->id))->toBeFalse()->and([$job->refresh()->status, $job->error])->toBe(['unavailable', 'practice_not_allowed'])
        ->and($this->ai->deleted)->toBe([$job->id]);
});

it('sends nothing when it went off before', function (): void {
    $job = aiLockAsk();
    aiLockSampleMode(false);

    expect(app(RunTask::class)->step($job->id))->toBeFalse()->and($job->refresh()->error)->toBe('practice_not_allowed')->and($this->ai->calls)->toBe([]);
});

it('knows who may answer: active, able, below the ceiling, and nobody from outside for a person', function (): void {
    $may = app(MayAnswer::class);
    $code = fn (AiKind $kind, AiVendor $vendor): ?string => $may->no($kind, $vendor)?->code;
    $own = AiVendor::factory()->create(['capabilities' => ['llm'], 'is_active' => true]);
    $outside = AiVendor::factory()->external()->create(['capabilities' => ['llm', 'stt_batch'], 'is_active' => true]);

    expect($code(AiKind::PreVisitBrief, $own))->toBe('vendor_off');
    AiServiceFake::setting('ai.vendor_mode', 'self_hosted');
    expect($code(AiKind::PreVisitBrief, $own))->toBeNull()
        ->and($code(AiKind::VoiceNoteSummary, $own))->toBe('vendor_off')
        ->and($code(AiKind::Evaluation, $outside))->toBe('vendor_off');
    AiServiceFake::setting('ai.vendor_mode', 'test_vendor');
    expect($code(AiKind::Evaluation, $outside))->toBeNull()
        ->and($code(AiKind::PreVisitBrief, $outside))->toBe('outside_not_allowed')
        ->and($code(AiKind::VoiceNoteSummary, $outside))->toBe('outside_not_allowed');
    $own->update(['is_active' => false]);
    expect($code(AiKind::PreVisitBrief, $own->refresh()))->toBe('vendor_off');
});
