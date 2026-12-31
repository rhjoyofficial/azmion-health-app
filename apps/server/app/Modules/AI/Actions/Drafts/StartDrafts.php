<?php

declare(strict_types=1);

namespace App\Modules\AI\Actions\Drafts;

use App\Core\Settings\SettingsService;
use App\Modules\AI\Actions\AskAi;
use App\Modules\AI\Actions\Transcript\HearPiece;
use App\Modules\AI\Enums\AiKind;
use App\Modules\AI\Models\AiDraft;
use App\Modules\AI\Models\AiJob;
use App\Modules\AI\Support\SamePaper;
use App\Modules\AI\Support\TalkProgress;
use App\Modules\AI\Support\TalkText;
use App\Modules\AI\Support\Tries;
use App\Modules\AI\Work\ConsultDraftWork;
use App\Modules\Calls\Actions\HoldConsultById;
use Illuminate\Support\Facades\DB;

/**
 * Have the three drafts written, once everything is heard (plan-WP-20 decisions 15 to 17). It may be called for any reason and any number
 * of times: whoever calls holds the consult first, so of two that come at the same moment the second one sees the tasks of the first (R5).
 * A draft the doctor has begun to take is left alone.
 */
final class StartDrafts
{
    public function __construct(
        private readonly TalkProgress $progress,
        private readonly TalkText $text,
        private readonly HearPiece $hear,
        private readonly AskAi $ask,
        private readonly Tries $tries,
        private readonly SamePaper $same,
        private readonly HoldConsultById $hold,
        private readonly SettingsService $settings,
    ) {}

    public function handle(string $consultId): void
    {
        DB::transaction(function () use ($consultId): void {
            $this->hold->handle($consultId);
            $now = $this->progress->of($consultId);
            // Nobody was told about them, or the task was lost.
            array_map($this->hear->handle(...), $now->unasked);
            if ($now->state !== 'heard' || $now->unasked !== []) {
                return;
            }
            foreach ($this->text->isThere($consultId) ? AiKind::drafts() : [] as $kind) {
                if ($this->isWanted($consultId, $kind)) {
                    $this->ask->handle($kind, ConsultDraftWork::SWITCH, $consultId);
                }
            }
        }, 3);
    }

    private function isWanted(string $consultId, AiKind $kind): bool
    {
        $jobs = AiJob::query()->where('consult_id', $consultId)->where('kind', $kind->value)->orderByDesc('id')->get();
        $last = $jobs->first();
        if ($last !== null && ! $this->tries->mayAsk($kind, $consultId, $consultId)) {
            // Under way, or refused a moment ago.
            return false;
        }
        // The same words were answered already, well or not: once more only when the doctor asks for it.
        $isKnown = $last !== null && in_array($last->status, ['succeeded', 'failed'], true) && $this->same->as($last);
        $isBegun = AiDraft::query()->where('consult_id', $consultId)->where('kind', ConsultDraftWork::draftKind($kind))->where('status', 'ready')
            ->whereHas('items', fn ($items) => $items->whereNotNull('decision'))->exists();

        return ! $isKnown && ! $isBegun && $jobs->where('runs', '>', 0)->count() <= $this->settings->int('ai.max_new_drafts');
    }
}
