<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Calls\Actions\Room\EndCall;
use App\Modules\Calls\Models\CallQualityStat;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Support\CallScene;
use Tests\Support\OfficeFixtures;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * plan-WP-16 decision 20: one row a minute about the own line, at most 3 minutes back, and a summary when the call is over. They serve
 * the office and us; nothing that costs money reads them.
 */

beforeEach(function (): void {
    $this->scene = CallScene::booked()->talking(300);
    $this->side = "/app/people/{$this->scene->person->id}/consults/{$this->scene->consultId}/call/numbers";
    $this->desk = "/console/consults/{$this->scene->consultId}/call/numbers";
});

/** @param  array<string, mixed>  $over */
function numbers16(CallScene $scene, User $user, string $url, int $back = 0, array $over = []): TestResponse
{
    app()->forgetScopedInstances();
    OfficeFixtures::signIn($user, str_starts_with($url, '/console') ? Surface::Console : Surface::PatientWeb);

    return test()->flushHeaders()->postJson($url, [
        'minute' => $scene->clock->now()->utc()->startOfMinute()->subMinutes($back)->format('Y-m-d\TH:i:s.v\Z'),
        'kbps' => 620, 'lost' => 12, 'delay_ms' => 90, 'quality' => 'good', 'video_on' => true, ...$over,
    ]);
}

it('writes one minute of the own place, and the same minute once', function (): void {
    numbers16($this->scene, $this->scene->patient, $this->side)->assertNoContent();
    numbers16($this->scene, $this->scene->patient, $this->side, over: ['kbps' => 1])->assertNoContent();
    numbers16($this->scene, $this->scene->doctorLogin, $this->desk, over: ['kbps' => null, 'lost' => null, 'delay_ms' => null, 'quality' => null, 'video_on' => false])->assertNoContent();

    $mine = CallQualityStat::query()->where('call_participant_id', $this->scene->place($this->scene->patient)->id)->sole();
    expect([$mine->consult_id, $mine->bitrate_kbps, $mine->packet_loss_pm, $mine->rtt_ms, $mine->quality, $mine->video_on])->toBe([$this->scene->consultId, 620, 12, 90, 'good', true])
        ->and($mine->minute->equalTo($this->scene->clock->now()->utc()->startOfMinute()))->toBeTrue()
        ->and(CallQualityStat::query()->where('call_participant_id', $this->scene->place($this->scene->doctorLogin)->id)->sole()->quality)->toBeNull();
});

it('takes three minutes back and no more, nothing of the future, and whole minutes only', function (): void {
    numbers16($this->scene, $this->scene->patient, $this->side, 3)->assertNoContent();
    numbers16($this->scene, $this->scene->patient, $this->side, 4)->assertUnprocessable()->assertJsonValidationErrors('minute');
    numbers16($this->scene, $this->scene->patient, $this->side, -1)->assertUnprocessable();
    numbers16($this->scene, $this->scene->patient, $this->side, over: ['minute' => $this->scene->clock->now()->utc()->startOfMinute()->addSeconds(7)->toIso8601ZuluString()])->assertUnprocessable();

    expect(CallQualityStat::query()->count())->toBe(1);
});

it('refuses what no line can have', function (array $over): void {
    numbers16($this->scene, $this->scene->patient, $this->side, over: $over)->assertUnprocessable();

    expect(CallQualityStat::query()->count())->toBe(0);
})->with([
    'more lost than sent' => [['lost' => 1001]],
    'less than nothing' => [['kbps' => -1]],
    'a number beyond the column' => [['delay_ms' => 9999999999]],
    'a word of its own' => [['quality' => 'fine']],
    'no word about the picture' => [['video_on' => null]],
]);

it('has no place for whoever never came in, and is not there for a stranger', function (): void {
    $scene = $this->scene->another();
    numbers16($scene, $scene->patient, "/app/people/{$scene->person->id}/consults/{$scene->consultId}/call/numbers")->assertNotFound();
    numbers16($this->scene, PeopleFixtures::patient('Stranger')[0], $this->side)->assertNotFound();
    // The console has no door for a patient, whatever the address: it says so before it looks for a consult (CallIdorTest).
    numbers16($this->scene, $this->scene->patient, $this->desk)->assertForbidden();

    expect(CallQualityStat::query()->count())->toBe(0);
});

it('sums the call up at its end: the middle, the worst minute, the breaks and the time with sound only', function (): void {
    foreach ([[3, 800, 5, 'excellent', true], [2, 600, 10, 'good', true], [1, 90, 220, 'poor', false]] as [$back, $kbps, $lost, $quality, $video]) {
        numbers16($this->scene, $this->scene->patient, $this->side, $back, ['kbps' => $kbps, 'lost' => $lost, 'quality' => $quality, 'video_on' => $video])->assertNoContent();
    }
    expect($this->scene->consultRow()->quality_summary)->toBeNull();
    app()->forgetScopedInstances();
    app(EndCall::class)->byDoctor($this->scene->consultId, $this->scene->doctorLogin);
    $worst = $this->scene->clock->now()->utc()->startOfMinute()->subMinute()->toIso8601ZuluString();

    expect($this->scene->consultRow()->quality_summary)->toEqual([
        'minutes' => 3, 'kbps' => 600, 'lost' => 10, 'delay_ms' => 90, 'quality' => 'good', 'breaks' => 0, 'sound_only_seconds' => 60,
        'worst' => ['minute' => $worst, 'kbps' => 90, 'lost' => 220, 'delay_ms' => 90, 'quality' => 'poor'],
    ]);
});

it('takes the last minute after the end too, and sums up again', function (): void {
    app(EndCall::class)->byDoctor($this->scene->consultId, $this->scene->doctorLogin);
    expect($this->scene->consultRow()->quality_summary)->toEqual(['minutes' => 0, 'kbps' => null, 'lost' => null, 'delay_ms' => null, 'quality' => null, 'breaks' => 0, 'sound_only_seconds' => 0, 'worst' => null]);
    numbers16($this->scene, $this->scene->patient, $this->side)->assertNoContent();

    expect($this->scene->consultRow()->quality_summary['minutes'] ?? null)->toBe(1);
});

it('asks for the right to join and counts the minutes of a login', function (string $name): void {
    expect(Route::getRoutes()->getByName($name)?->gatherMiddleware())->toContain('can:calls.join_token.get')->toContain('throttle:call_numbers');
})->with(['app.people.consults.call.numbers', 'app.calls.numbers', 'console.consults.call.numbers']);
