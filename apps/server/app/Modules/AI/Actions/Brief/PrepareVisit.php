<?php

declare(strict_types=1);

namespace App\Modules\AI\Actions\Brief;

use App\Core\Database\Casts\Bytea;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\AI\Actions\AskAi;
use App\Modules\AI\Contracts\AiAbout;
use App\Modules\AI\Enums\AiKind;
use App\Modules\AI\Models\AiDraft;
use App\Modules\AI\Support\Tries;
use App\Modules\AI\Support\VisitReader;
use App\Modules\AI\Work\BriefWork;
use App\Modules\AI\Work\VoiceNoteWork;
use App\Modules\Booking\Support\VisitFacts;
use App\Modules\Calls\Support\ConsultFacts;

/**
 * Brings what the AI wrote before a visit up to date (plan-WP-20 decisions 11 and 12): throws away what has lost its ground
 * (ThrowAwayOld); asks for the summary of the recording at once, and for the brief when the consult is near. It
 * may be called for any reason and any number of times.
 */
final class PrepareVisit
{
    public function __construct(
        private readonly VisitFacts $visits,
        private readonly ConsultFacts $consults,
        private readonly VisitReader $reader,
        private readonly ThrowAwayOld $old,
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
        $this->old->handle($bookingId);
        $about = $this->reader->about($bookingId);
        if ($about === null) {
            return false;
        }
        $voice = $this->visits->voice($bookingId);
        if ($voice !== null && $this->reader->summary($consultId, $voice['id']) === [] && $this->tries->mayAsk(AiKind::VoiceNoteSummary, $consultId, $voice['id'])) {
            $this->ask->handle(AiKind::VoiceNoteSummary, VoiceNoteWork::SWITCH, $voice['id']);
        }
        if ($voice !== null && $this->tries->isOpen(AiKind::VoiceNoteSummary, $consultId, $voice['id'])) {
            // Its answer calls this again.
            return false;
        }

        return $this->isNear($bookingId) && $this->brief($bookingId, $consultId, $about);
    }

    /** `ai.brief_minutes_before`: before that the patient may still write. */
    public function isNear(string $bookingId): bool
    {
        $visit = $this->visits->visit($bookingId);

        return $visit !== null && $visit['startsAt']->subMinutes($this->settings->int('ai.brief_minutes_before'))->lessThanOrEqualTo($this->clock->now());
    }

    private function brief(string $bookingId, string $consultId, AiAbout $about): bool
    {
        // The hash is the same in both languages.
        $sources = $this->reader->sources($bookingId, $about, 'en');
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
}
