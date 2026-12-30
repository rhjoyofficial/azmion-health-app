<?php

declare(strict_types=1);

use App\Modules\AI\Models\AiDraft;
use App\Modules\AI\Models\AiDraftDiff;
use App\Modules\AI\Models\AiDraftItem;
use App\Modules\AI\Support\Drafts;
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
