<?php

declare(strict_types=1);

use App\Core\DataRights\ExportBundle;
use App\Modules\AI\DataRights\AiDraftsSection;
use App\Modules\AI\Models\AiDraft;
use App\Modules\AI\Models\AiDraftDiff;
use App\Modules\AI\Models\AiDraftItem;
use App\Modules\AI\Models\TranscriptSegment;
use App\Modules\AI\Support\Drafts;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\ErasureFixtures;
use Tests\Support\RightsFixtures;

/* The words the AI wrote about a person go with the person; of others nothing is touched (plan-WP-20, "Person data map"). */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    DeletionFixtures::everythingIsBuilt();
    BookingFixtures::shop();
    [, $this->person] = BookingFixtures::signedUp();
    $this->draft = AiDraft::factory()->create(['person_id' => $this->person->id]);
    AiDraftItem::factory()->create(['draft_id' => $this->draft->id]);
    $this->diff = AiDraftDiff::factory()->create(['draft_id' => $this->draft->id, 'diff_enc' => ['items' => [['before' => 'fever']]]]);
});

afterEach(fn () => RightsFixtures::cleanFiles());

it('deletes every word at a deletion, keeps the empty row, and says so', function (): void {
    $other = AiDraft::factory()->create();
    AiDraftItem::factory()->create(['draft_id' => $other->id]);

    $request = ErasureFixtures::run(ErasureFixtures::due($this->clock, $this->person));

    $this->draft->refresh();
    expect(ErasureFixtures::outcome($request)['ai_drafts'])->toBe(['1 anonymised (content_enc)'])
        ->and([$this->draft->content_enc, $this->draft->words_deleted_at !== null, $this->draft->items()->count()])->toBe([null, true, 0])
        ->and($this->diff->refresh()->only(['diff_enc', 'kept_count']))->toBe(['diff_enc' => null, 'kept_count' => 3])
        ->and($other->refresh()->content_enc)->not->toBeNull()->and($other->items()->count())->toBe(1);
});

it('deletes the words once: what is empty is not counted again', function (): void {
    expect(app(Drafts::class)->deleteWords([$this->draft->id]))->toBe(1)->and(app(Drafts::class)->deleteWords([$this->draft->id]))->toBe(0)
        ->and(app(Drafts::class)->deleteWords([]))->toBe(0)->and($this->draft->refresh()->status)->toBe('ready');
});

it('deletes the text of the calls of the person, and of nobody else', function (): void {
    $line = fn (string $consultId): string => TranscriptSegment::factory()->create(['call_participant_id' => CallParticipant::factory()->create([
        'call_session_id' => CallSession::factory()->create(['consult_id' => $consultId])->id,
    ])->id])->id;
    $line(Consult::factory()->closed()->create(['booking_id' => Booking::factory()->create(['person_id' => $this->person->id, 'status' => 'completed'])->id, 'service_outcome' => 'enough'])->id);
    $ofAnother = $line(Consult::factory()->closed()->create()->id);

    $request = ErasureFixtures::run(ErasureFixtures::due($this->clock, $this->person));

    expect($request->stopped_by)->toBeNull()->and(ErasureFixtures::outcome($request)['transcript_segments'])->toBe(['1 deleted'])->and(TranscriptSegment::query()->pluck('id')->all())->toBe([$ofAnother]);
});

it('says in the copy of the data that such notes exist, and shows none of their words', function (): void {
    $draft = AiDraft::factory()->forConsult()->create();
    AiDraftItem::factory()->create(['draft_id' => $draft->id, 'text_enc' => 'Could be the gall bladder']);
    $copy = function (string $personId): array {
        $bundle = new ExportBundle;
        app(AiDraftsSection::class)->export($personId, $bundle);

        return $bundle->sections();
    };
    $part = $copy($draft->person_id)['ai.drafts'];

    expect($part['lines'])->toBe([['label' => 'ai_notes', 'parts' => ['1']]])->and(json_encode($part, JSON_THROW_ON_ERROR))->not->toContain('gall')
        ->and($copy($this->person->id))->toBe([])
        ->and(__('accounts_export.label.ai_notes', locale: 'en'))->not->toContain('accounts_export')
        ->and(__('accounts_export.label.ai_notes', locale: 'bn'))->not->toContain('accounts_export')->not->toBe(__('accounts_export.label.ai_notes', locale: 'en'));
});
