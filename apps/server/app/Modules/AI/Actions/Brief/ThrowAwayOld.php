<?php

declare(strict_types=1);

namespace App\Modules\AI\Actions\Brief;

use App\Modules\AI\Models\AiDraft;
use App\Modules\AI\Support\Drafts;
use App\Modules\AI\Support\VisitReader;
use App\Modules\AI\Work\BriefWork;
use App\Modules\AI\Work\VoiceNoteWork;
use App\Modules\Calls\Actions\HoldConsultById;
use App\Modules\Calls\Support\ConsultFacts;
use Illuminate\Support\Facades\DB;

/**
 * Deletes what the AI wrote before a visit and what has lost its ground (plan-WP-20 decision 12): it was written for another doctor or
 * for nobody any more, or made from a recording or an answer the patient has taken back. The whole draft goes, whatever its lines name,
 * and nobody waits for a new one. An answer that was only changed takes nothing away: the page says so until the new brief is there.
 */
final class ThrowAwayOld
{
    public function __construct(
        private readonly ConsultFacts $consults,
        private readonly VisitReader $reader,
        private readonly Drafts $drafts,
        private readonly HoldConsultById $hold,
    ) {}

    public function handle(string $bookingId): void
    {
        $consultId = $this->consults->of($bookingId)['id'] ?? null;
        if ($consultId === null) {
            return;
        }
        DB::transaction(function () use ($bookingId, $consultId): void {
            // First, and also when there seems to be nothing: an answer that is just being stored is seen only after it.
            $this->hold->handle($consultId);
            $doctorId = $this->reader->about($bookingId)?->doctorId;
            $old = AiDraft::query()->where('consult_id', $consultId)->where('status', 'ready')->whereIn('kind', [BriefWork::DRAFT, VoiceNoteWork::DRAFT])->get()
                ->filter(fn (AiDraft $draft): bool => $doctorId === null || $draft->for_doctor_id !== $doctorId || $this->reader->takenBack($draft, $bookingId) !== []);
            $this->drafts->deleteWords($old->modelKeys(), 'discarded');
        }, 3);
    }
}
