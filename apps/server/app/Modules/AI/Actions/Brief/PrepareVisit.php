<?php

declare(strict_types=1);

namespace App\Modules\AI\Actions\Brief;

use App\Core\Database\Casts\Bytea;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\AI\Actions\AskAi;
use App\Modules\AI\Enums\AiKind;
use App\Modules\AI\Models\AiDraft;
use App\Modules\AI\Support\Drafts;
use App\Modules\AI\Support\Tries;
use App\Modules\AI\Support\VisitReader;
use App\Modules\AI\Work\BriefWork;
use App\Modules\AI\Work\VoiceNoteWork;
use App\Modules\Booking\Support\VisitFacts;
use App\Modules\Calls\Actions\HoldConsultById;
use App\Modules\Calls\Support\ConsultFacts;
use Illuminate\Support\Facades\DB;

/**
 * Brings what the AI wrote before a visit up to date (plan-WP-20 decisions 11 and 12): throws away what belongs to another doctor, to an
 * older recording or to nobody any more; asks for the summary of the recording at once, and for the brief when the consult is near. It
 * may be called for any reason and any number of times.
 */
final class PrepareVisit
{
    public function __construct(
        private readonly VisitFacts $visits,
        private readonly ConsultFacts $consults,
        private readonly VisitReader $reader,
        private readonly Drafts $drafts,
        private readonly HoldConsultById $hold,
        private readonly AskAi $ask,
        private readonly Tries $tries,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    /** @return bool true: something it needs is still under way, look again soon */
    public function handle(string $bookingId): bool
    {
        $consultId = $this->consults->of($bookingId)['id'] ?? null;
        if ($consultId === null) {
            return false;
        }
        $about = $this->reader->about($bookingId);
        $voice = $about === null ? null : $this->visits->voice($bookingId);
        $this->throwAwayWhatIsOver($consultId, $about?->doctorId, $voice['id'] ?? null);
        if ($about === null) {
            return false;
        }
        if ($voice !== null && $this->reader->summary($consultId, $voice['id']) === [] && $this->tries->mayAsk(AiKind::VoiceNoteSummary, $consultId, $voice['id'])) {
            $this->ask->handle(AiKind::VoiceNoteSummary, VoiceNoteWork::SWITCH, $voice['id']);
        }
        if ($voice !== null && $this->tries->isOpen(AiKind::VoiceNoteSummary, $consultId, $voice['id'])) {
            // Its answer calls this again.
            return false;
        }

        return $this->isNear($bookingId) && $this->brief($bookingId, $consultId);
    }

    /** `ai.brief_minutes_before`: before that the patient may still write. */
    public function isNear(string $bookingId): bool
    {
        $visit = $this->visits->visit($bookingId);

        return $visit !== null && $visit['startsAt']->subMinutes($this->settings->int('ai.brief_minutes_before'))->lessThanOrEqualTo($this->clock->now());
    }

    private function brief(string $bookingId, string $consultId): bool
    {
        // The hash is the same in both languages.
        $sources = $this->reader->sources($bookingId, $consultId, 'en');
        $hash = VisitReader::hash($sources);
        $isDone = AiDraft::query()->where('consult_id', $consultId)->where('kind', BriefWork::DRAFT)->where('status', 'ready')->where('input_hash', Bytea::literal($hash))->exists();
        if ($sources === [] || $isDone) {
            return false;
        }
        if (! $this->tries->mayAsk(AiKind::PreVisitBrief, $consultId, $consultId)) {
            // An open one may still be about the older words.
            return $this->tries->isOpen(AiKind::PreVisitBrief, $consultId, $consultId);
        }
        $this->ask->handle(AiKind::PreVisitBrief, BriefWork::SWITCH, $consultId);

        return false;
    }

    private function throwAwayWhatIsOver(string $consultId, ?string $doctorId, ?string $voiceNoteId): void
    {
        $isOver = static fn (AiDraft $draft): bool => $doctorId === null || $draft->for_doctor_id !== $doctorId
            || ($draft->kind === VoiceNoteWork::DRAFT && ($voiceNoteId === null || $draft->items->contains(static fn ($item): bool => $item->source_id !== $voiceNoteId)));
        $drafts = static fn () => AiDraft::query()->with('items:id,draft_id,source_id')->where('consult_id', $consultId)->where('status', 'ready')
            ->whereIn('kind', [BriefWork::DRAFT, VoiceNoteWork::DRAFT])->get(['id', 'kind', 'for_doctor_id'])->filter($isOver);
        if ($drafts()->isEmpty()) {
            return;
        }
        DB::transaction(function () use ($consultId, $drafts): void {
            $this->hold->handle($consultId);
            $this->drafts->deleteWords($drafts()->modelKeys(), 'discarded');
        }, 3);
    }
}
