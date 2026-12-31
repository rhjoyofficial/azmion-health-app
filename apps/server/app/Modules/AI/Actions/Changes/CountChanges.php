<?php

declare(strict_types=1);

namespace App\Modules\AI\Actions\Changes;

use App\Core\Time\Clock;
use App\Modules\AI\Models\AiDraft;
use App\Modules\AI\Models\AiDraftDiff;
use App\Modules\AI\Models\AiDraftItem;
use App\Modules\AI\Support\WhatChanged;
use App\Modules\Calls\Actions\HoldConsultById;
use App\Modules\Calls\Support\ConsultStates;
use App\Modules\DoctorPortal\Support\FinalNote;
use App\Modules\Prescriptions\Support\SignedWords;
use Illuminate\Support\Facades\DB;

/**
 * Compares the drafts of the AI with what the doctor signed (plan-WP-20 decision 21), once the consult is closed. The numbers are for the
 * medical lead; the words before and after are sealed and go with the words of the draft. A draft whose paper was never written has
 * nothing to be compared with and gets no row.
 */
final readonly class CountChanges
{
    public function __construct(private HoldConsultById $hold, private ConsultStates $consults, private FinalNote $notes, private SignedWords $signed, private Clock $clock) {}

    public function handle(string $consultId): void
    {
        DB::transaction(function () use ($consultId): void {
            $this->hold->handle($consultId);
            if ($this->consults->find($consultId)?->status !== 'closed') {
                return;
            }
            $drafts = AiDraft::query()->with('items')->where('consult_id', $consultId)->whereIn('kind', ['soap', 'prescription', 'care_plan'])
                ->whereIn('status', ['ready', 'accepted'])->whereNotNull('content_enc')->orderBy('id')->get();
            if ($drafts->isEmpty()) {
                return;
            }
            $note = $this->notes->of($consultId);
            $signed = $this->signed->of($consultId);
            foreach ($drafts as $draft) {
                [$type, $id, $final] = match (true) {
                    $draft->kind === 'soap' => ['consult_note', $note['id'] ?? null, $note['words'] ?? []],
                    $draft->kind === 'prescription' => ['prescription_version', $signed['versionId'] ?? null, ['medicines' => $signed['medicines'] ?? [], 'test' => implode("\n", $signed['tests'] ?? [])]],
                    default => ['prescription_version', $signed['versionId'] ?? null, ['advice' => $signed['advice'] ?? '']],
                };
                if ($id === null) {
                    continue;
                }
                $changed = WhatChanged::between(array_values($draft->items->map(self::proposal(...))->all()), $final);
                AiDraftDiff::query()->updateOrCreate(['draft_id' => $draft->id, 'final_type' => $type, 'final_id' => $id],
                    [...$changed->counts(), 'diff_enc' => $changed->words(), 'computed_at' => $this->clock->now()]);
            }
        }, 3);
    }

    /** @return array{section: string, text: string, decision: string|null, medicineId: string|null, days: int|null} */
    private static function proposal(AiDraftItem $item): array
    {
        $medicine = $item->structured_enc['medicine'] ?? null;
        $medicine = is_array($medicine) ? $medicine : [];

        return [
            'section' => $item->section, 'text' => (string) $item->text_enc, 'decision' => $item->decision,
            'medicineId' => is_string($medicine['medicine_id'] ?? null) ? $medicine['medicine_id'] : null,
            'days' => is_int($medicine['days'] ?? null) ? $medicine['days'] : null,
        ];
    }
}
