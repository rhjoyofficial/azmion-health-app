<?php

declare(strict_types=1);

use App\Modules\Calls\Actions\Rules\SetRecordingRule;
use App\Modules\Calls\Models\RecordingModeRule;
use App\Modules\Calls\Support\CallProblem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\CallScene;
use Tests\Support\FakeRecorder;
use Tests\Support\MessageFixtures;

uses(RefreshDatabase::class);

/* CR-10, plan-WP-16 decision 37: how calls are recorded, by speciality, by kind of consult or both. */

it('ends the old rule and keeps it, and refuses the same again', function (): void {
    MessageFixtures::boot();
    $staff = AccessFixtures::staff(['ADM']);
    AccessFixtures::signIn($staff);
    $kind = fn (string $mode) => app(SetRecordingRule::class)->set($staff, null, 'instant', $mode, 'The lawyer asked for it');
    $first = $kind('audio_only');
    $second = $kind('off');
    expect($first->refresh()->is_active)->toBeFalse()->and($second->is_active)->toBeTrue()->and(RecordingModeRule::query()->count())->toBe(2)
        ->and(fn () => $kind('off'))->toThrow(CallProblem::class, 'rule_the_same');

    app(SetRecordingRule::class)->end($staff, $second->id, 'No longer needed');
    expect($second->refresh()->is_active)->toBeFalse()->and(DB::table('audit_logs')->whereIn('action', ['recording_rule.set', 'recording_rule.ended'])->count())->toBe(3);
});

it('counts for an open consult only when it is stricter', function (string $booked, string $rule, string $counts): void {
    $scene = CallScene::booked();
    FakeRecorder::bind($scene->server);
    DB::table('consults')->where('id', $scene->consultId)->update(['recording_mode' => $booked]);
    RecordingModeRule::factory()->create(['speciality_id' => $scene->bookingRow()->speciality_id, 'booking_kind' => null, 'mode' => $rule]);
    $scene->talking(5);

    expect($scene->consultRow()->recording_mode)->toBe($counts);
})->with([
    'stricter' => ['audio_video', 'audio_only', 'audio_only'],
    'off is the strictest' => ['audio_video', 'off', 'off'],
    'looser changes nothing' => ['audio_only', 'audio_video', 'audio_only'],
]);
