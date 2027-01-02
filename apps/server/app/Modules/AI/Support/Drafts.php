<?php

declare(strict_types=1);

namespace App\Modules\AI\Support;

use App\Core\Time\Clock;
use App\Modules\AI\Contracts\AiAbout;
use App\Modules\AI\Models\AiDraft;
use App\Modules\AI\Models\AiDraftDiff;
use App\Modules\AI\Models\AiDraftItem;
use App\Modules\AI\Models\AiJob;
use LogicException;

/**
 * Keeps and takes away what the AI wrote. One ready draft for a consult and a kind: a new one takes the place of the old one. Words are
 * never changed, only deleted; the empty row stays, because a signed record may point at it. Call it with the consult held.
 *
 * @phpstan-type Line array{section: string, text: string, sure: int, sources: list<array{type: string, id: string, key: string|null}>, more?: array<string, mixed>, segments?: list<string>, flags?: list<string>}
 */
final class Drafts
{
    public function __construct(private readonly Clock $clock) {}

    /**
     * @param  list<Line>  $lines
     * @param  list<string>  $given  what it was made from (VisitReader::given)
     * @param  array<string, mixed>  $talk  what the page says beside the lines: how much was missing, what was not heard
     */
    public function keep(AiJob $job, AiAbout $about, string $kind, string $inputHash, array $lines, array $given, array $talk = []): AiDraft
    {
        $consultId = $about->consultId ?? throw new LogicException('a draft without a consult');
        $this->throwAway($consultId, [$kind]);
        $draft = AiDraft::query()->create([
            'consult_id' => $consultId, 'person_id' => $about->personId, 'for_doctor_id' => $about->doctorId, 'kind' => $kind, 'ai_job_id' => $job->id,
            // The lines hold the words. This says how many there are and what they were made from.
            'status' => 'ready', 'content_enc' => json_encode(['lines' => count($lines), 'given' => $given, ...$talk], JSON_THROW_ON_ERROR), 'input_hash' => $inputHash,
        ]);
        foreach ($lines as $place => $line) {
            $first = $line['sources'][0] ?? null;
            $segments = $line['segments'] ?? [];
            AiDraftItem::query()->create([
                'draft_id' => $draft->id, 'section' => $line['section'], 'item_key' => (string) ($place + 1), 'sort' => $place + 1,
                'text_enc' => $line['text'], 'confidence_bp' => $line['sure'],
                'source_type' => $first['type'] ?? null, 'source_id' => $first['id'] ?? null, 'source_segment_ids' => $segments,
                'flags' => [...($line['flags'] ?? []), ...($first === null && $segments === [] ? ['no_source'] : [])],
                'structured_enc' => ['sources' => $line['sources'], ...($line['more'] ?? [])],
            ]);
        }

        return $draft;
    }

    /**
     * Drafts nobody has taken yet go at once, with all their words.
     *
     * @param  list<string>|null  $kinds  null: all of them
     */
    public function throwAway(string $consultId, ?array $kinds = null): int
    {
        return $this->deleteWords(AiDraft::query()->where('consult_id', $consultId)->where('status', 'ready')
            ->when($kinds !== null, fn ($query) => $query->whereIn('kind', $kinds ?? []))->pluck('id')->all(), 'discarded');
    }

    /**
     * @param  array<array-key, string>  $draftIds
     * @param  string|null  $status  null: as it is
     */
    public function deleteWords(array $draftIds, ?string $status = null): int
    {
        if ($draftIds === []) {
            return 0;
        }
        $now = $this->clock->now();
        $gone = AiDraft::query()->whereKey($draftIds)->whereNotNull('content_enc')
            ->update(['content_enc' => null, 'words_deleted_at' => $now, 'updated_at' => $now, ...($status === null ? [] : ['status' => $status])]);
        AiDraftItem::query()->whereIn('draft_id', $draftIds)->delete();
        // What a doctor changed of them holds the same words; the row stays for the counts.
        AiDraftDiff::query()->whereIn('draft_id', $draftIds)->update(['diff_enc' => null]);

        return $gone;
    }
}
