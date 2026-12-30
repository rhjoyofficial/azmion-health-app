<?php

declare(strict_types=1);

use App\Core\Health\Checks\AiServiceCheck;
use App\Core\Time\Clock;
use App\Modules\AI\Actions\AskAi;
use App\Modules\AI\Actions\RunTask;
use App\Modules\AI\Client\AiService;
use App\Modules\AI\Enums\AiKind;
use App\Modules\AI\Models\AiDraftItem;
use App\Modules\AI\Models\AiVendor;
use App\Modules\AI\Work\BriefWork;
use App\Modules\AI\Work\VoiceNoteWork;
use Database\Seeders\Core\AiVendorSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ApplyFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\VisitAiFixtures;

uses(RefreshDatabase::class);

/*
 * Our side against the real container `ai` with its practice AI (services/ai), so that both computed the same signatures and mean the
 * same words. Without the container every test here is skipped and says so.
 *
 * To run it, start the service with the two secrets of phpunit.xml and the address http://ai:8000 for the container of the tests; it
 * says no to everybody for the first six seconds.
 */

beforeEach(function (): void {
    $url = config()->string('core.ai.url');
    Http::allowStrayRequests(["{$url}/*"]);
    try {
        $isUp = Http::connectTimeout(1)->timeout(5)->get("{$url}/v1/jobs/0")->status() > 0;
    } catch (ConnectionException) {
        $isUp = false;
    }
    if (! $isUp) {
        $this->markTestSkipped('NOT PROVEN HERE: no AI container answers. Start the service `ai` and run this file again.');
    }
    // The signatures hold the time of the wall.
    FlowsFixtures::boot(gmdate('Y-m-d H:i:s'));
    (new AiVendorSeeder)->run();
    Queue::fake();
    /** Asks until it is done, as the worker does. */
    $this->run = function (string $jobId): void {
        for ($i = 0; $i < 40 && app(RunTask::class)->step($jobId); $i++) {
            usleep(500_000);
            FlowsFixtures::boot(gmdate('Y-m-d H:i:s'));
        }
    };
});

afterEach(fn () => ApplyFixtures::forgetObjects());

it('is there, and both hold the same secrets', function (): void {
    (new AiServiceCheck(app(Clock::class)))->run();

    expect(app(AiService::class)->isThere())->toBeTrue();
    config(['core.ai.answer_secret' => str_repeat('x', 40)]);
    expect(app(AiService::class)->isThere())->toBeFalse();
});

it('answers the test of the office', function (): void {
    $job = app(AskAi::class)->handle(AiKind::Evaluation, 'evaluation', AiVendor::query()->where('key', 'fake')->sole()->id);
    ($this->run)($job->id);

    expect([$job->refresh()->status, $job->error])->toBe(['succeeded', null]);
});

it('sums up a recording and writes the brief with a source for every line it can name', function (): void {
    BookingFixtures::shop();
    [$user, $person] = BookingFixtures::signedUp();
    $booking = VisitAiFixtures::visit($user, $person->id, RosterFixtures::doctor(['DUT'])->id, now('Asia/Dhaka')->addDay()->format('Y-m-d').' 15:00');
    $note = VisitAiFixtures::speaks($booking, (string) file_get_contents(base_path('tests/Fixtures/Sound/tone-opus.ogg')));
    VisitAiFixtures::writes($booking);
    $voice = app(AskAi::class)->handle(AiKind::VoiceNoteSummary, VoiceNoteWork::SWITCH, $note->id);
    ($this->run)($voice->id);
    expect([$voice->refresh()->status, $voice->error])->toBe(['succeeded', null]);

    $brief = app(AskAi::class)->handle(AiKind::PreVisitBrief, BriefWork::SWITCH, VisitAiFixtures::consult($booking));
    ($this->run)($brief->id);
    expect([$brief->refresh()->status, $brief->error])->toBe(['succeeded', null])
        ->and(AiDraftItem::query()->where('draft_id', VisitAiFixtures::brief($booking)->id)->whereNotNull('source_id')->count())->toBeGreaterThan(0);
});
