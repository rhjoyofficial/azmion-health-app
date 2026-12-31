<?php

declare(strict_types=1);

namespace App\Modules\AI\Actions\Drafts;

use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\AI\Models\AiDraftItem;
use App\Modules\Calls\Actions\HoldConsultById;
use App\Modules\Calls\Support\ConsultFacts;
use App\Modules\DoctorPortal\Support\WorkAccess;
use App\Modules\DoctorPortal\Support\WorkProblem;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * What the doctor did with one line: taken as it is, taken and changed, thrown away; null: not decided after all. It writes down the
 * decision and nothing else: the words come into the note or the prescription through the doctor's own save.
 */
final readonly class DecideItem
{
    public const array DECISIONS = ['kept', 'edited', 'removed'];

    public function __construct(private WorkAccess $access, private HoldConsultById $hold, private Clock $clock) {}

    /**
     * @return array{id: string, version: string|null, decision: string|null}
     *
     * @throws StaleWrite decided in another window (R8)
     * @throws WorkProblem closed
     */
    public function handle(User $doctor, string $consultId, string $itemId, ?string $decision, ?string $version): array
    {
        return DB::transaction(function () use ($doctor, $consultId, $itemId, $decision, $version): array {
            $this->access->record($doctor, $consultId);
            $this->hold->handle($consultId);
            // Asked again: it may have been closed while this one waited.
            if (in_array($this->access->record($doctor, $consultId)->status, ConsultFacts::OVER, true)) {
                throw new WorkProblem('closed');
            }
            $item = AiDraftItem::query()->whereKey($itemId)->whereHas('draft', fn ($draft) => $draft->where('consult_id', $consultId)->where('status', 'ready'))->first()
                ?? throw new NotFoundHttpException;
            ETag::check('ai_draft_items', $item->id, $version);
            $item->timestamps = false;
            $item->update(['decision' => $decision, 'decided_at' => $decision === null ? null : $this->clock->now()]);

            return ['id' => $item->id, 'version' => ETag::touch('ai_draft_items', $item->id), 'decision' => $decision];
        }, 3);
    }
}
