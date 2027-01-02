<?php

declare(strict_types=1);

use App\Modules\AI\Models\AiJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Support\ApplyFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\TalkFixtures;
use Tests\Support\VisitAiFixtures;

uses(RefreshDatabase::class);

/*
 * What a patient wrote and what the AI made of it stands in no log line and in no column that is not locked (plan-WP-20, "Checks"),
 * also when everything goes wrong, and on every way it can go wrong.
 */

const AI_LOG_LINE = 'Coughs blood since the wedding';

beforeEach(function (): void {
    FlowsFixtures::boot();
    BookingFixtures::shop();
    $this->ai = VisitAiFixtures::service();
    $this->ai->results['transcribe_track'] = ['segments' => [TalkFixtures::heard(TalkFixtures::SAID)]];
    [$user, $person] = BookingFixtures::signedUp();
    $this->booking = VisitAiFixtures::visit($user, $person->id, RosterFixtures::doctor(['DUT'])->id, '2027-01-15 12:50');
    $this->lines = [];
    Log::listen(function ($line): void {
        $this->lines[] = $line->message.' '.json_encode($line->context, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    });
});

afterEach(fn () => ApplyFixtures::forgetObjects());

it('writes no word of anybody down', function (Closure $trouble, bool $isLogged): void {
    $trouble($this->ai);
    VisitAiFixtures::speaks($this->booking);
    VisitAiFixtures::writes($this->booking);
    TalkFixtures::on($this->booking)->piece('patient', 1, 'OggS made up sound of a call');
    expect(AiJob::query()->where('kind', 'transcribe_track')->exists())->toBeTrue()->and(AiJob::query()->exists())->toBeTrue()->and($this->lines !== [])->toBe($isLogged);

    $rows = '';
    foreach (['ai_jobs', 'ai_drafts', 'ai_draft_items', 'ai_usage_days', 'transcript_segments', 'audit_logs', 'failed_jobs'] as $table) {
        $rows .= json_encode(DB::table($table)->get()->map(fn (object $row): array => array_map(
            static fn (mixed $value): mixed => is_resource($value) ? null : $value, (array) $row)), JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }
    foreach ([TalkFixtures::SAID, VisitAiFixtures::WROTE, VisitAiFixtures::SAID, VisitAiFixtures::LINE, AI_LOG_LINE, 'Rahima', 'made up sound'] as $words) {
        expect(implode("\n", $this->lines))->not->toContain($words)->and($rows)->not->toContain($words);
    }
})->with([
    'it goes well' => [fn ($ai) => null, false],
    'an answer of another form' => [function ($ai): void {
        $ai->results['pre_visit_brief'] = ['lines' => [['advice' => AI_LOG_LINE]]];
        $ai->results['voice_note_summary'] = [AI_LOG_LINE => AI_LOG_LINE];
        $ai->results['transcribe_track'] = ['segments' => [[AI_LOG_LINE => AI_LOG_LINE]]];
    }, true],
    'a sentence in place of a code' => [function ($ai): void {
        $ai->error = AI_LOG_LINE;
    }, true],
    'no answer, with the words in the message' => [function ($ai): void {
        $ai->instead = array_fill(0, 9, fn () => throw new ConnectionException('failed to send '.AI_LOG_LINE));
    }, true],
    'an error page with the words' => [function ($ai): void {
        $ai->instead = array_fill(0, 9, fn () => Http::response(AI_LOG_LINE, 500));
    }, true],
]);
