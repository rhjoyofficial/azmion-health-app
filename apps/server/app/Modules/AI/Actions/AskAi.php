<?php

declare(strict_types=1);

namespace App\Modules\AI\Actions;

use App\Core\Time\Clock;
use App\Modules\AI\Contracts\AiAbout;
use App\Modules\AI\Enums\AiKind;
use App\Modules\AI\Jobs\RunAiJob;
use App\Modules\AI\Models\AiJob;
use App\Modules\AI\Models\AiVendor;
use App\Modules\AI\Support\AiWorks;
use App\Modules\AI\Support\Breaker;
use App\Modules\AI\Support\BudgetNotice;
use App\Modules\AI\Support\Ending;
use App\Modules\AI\Support\MayAnswer;
use App\Modules\AI\Support\MayListen;
use App\Modules\AI\Support\UsageDays;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The one door to the AI (plan-WP-20 decision 8). It asks in this order: the switch, this person's yes, the doctor's yes, may this AI
 * answer at all, the money of today, the stop at faults. A no is written down with its reason and calls nobody. Nothing waits here:
 * the answer comes later, or never.
 */
final class AskAi
{
    public const string BUDGET_REACHED = 'budget_reached';

    public const string STOPPED_AFTER_FAULTS = 'stopped_after_faults';

    public function __construct(
        private readonly AiWorks $works,
        private readonly MayListen $listen,
        private readonly MayAnswer $answer,
        private readonly UsageDays $days,
        private readonly Breaker $breaker,
        private readonly BudgetNotice $budget,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  string  $capability  the switch it hangs on (`ai_jobs.capability`)
     * @return AiJob|null the new task, the open one for the same thing, or the last one when it got the same no (`wasRecentlyCreated` tells); null: there is nothing to ask about, or nobody to ask
     */
    public function handle(AiKind $kind, string $capability, string $subjectId): ?AiJob
    {
        $work = $this->works->of($kind);
        $about = $work->about($subjectId);
        if ($about === null) {
            return null;
        }
        $vendor = $this->answer->vendor($kind);
        if ($vendor === null) {
            // A task names its vendor, so there is no row that could say this.
            Log::warning('ai.no_vendor', ['adapter' => $kind->adapter()]);

            return null;
        }
        $no = $this->no($kind, $capability, $about, $vendor);
        if ($no?->code === self::BUDGET_REACHED) {
            DB::afterCommit(fn () => $this->budget->reached($capability, $vendor->id));
        }
        $told = $no === null ? null : $this->alreadyTold($kind, $capability, $about, $subjectId, $no);
        if ($told !== null) {
            return $told;
        }
        if ($no?->code === MayAnswer::OUTSIDE_NOT_ALLOWED) {
            // The database keeps no task of a person beside the name of an outside company.
            return null;
        }
        $now = $this->clock->now();
        $values = [
            'kind' => $kind->value, 'capability' => $capability, 'vendor_id' => $vendor->id, 'consult_id' => $about->consultId,
            'subject_type' => $work->subjectType(), 'subject_id' => $subjectId, 'prompt_version' => $work->promptVersion(),
            'status' => $no->status ?? 'queued', 'error' => $no?->code, 'finished_at' => $no === null ? null : $now, 'created_at' => $now, 'updated_at' => $now,
        ];

        return DB::transaction(function () use ($values, $no, $kind): ?AiJob {
            $id = (string) Str::uuid7();
            // Two that ask at once: the index ai_jobs_one_open_unique lets one of them in.
            $isNew = AiJob::query()->toBase()->insertOrIgnore(['id' => $id, ...$values]) === 1;
            $job = $isNew ? AiJob::query()->findOrFail($id) : AiJob::query()->where('subject_type', $values['subject_type'])
                ->where('subject_id', $values['subject_id'])->where('kind', $values['kind'])->whereIn('status', ['queued', 'running'])->first();
            if ($isNew) {
                $job->wasRecentlyCreated = true;
                if ($no === null) {
                    RunAiJob::dispatch($id, $kind->isTalk())->afterCommit();
                }
            }

            return $job;
        });
    }

    /** The same no is written down once, not at every minute in which somebody asks. */
    private function alreadyTold(AiKind $kind, string $capability, AiAbout $about, string $subjectId, Ending $no): ?AiJob
    {
        $last = AiJob::query()->where('consult_id', $about->consultId)->where('kind', $kind->value)->where('subject_id', $subjectId)
            ->where('capability', $capability)->orderByDesc('id')->first();

        return $last?->status === $no->status && $last->error === $no->code ? $last : null;
    }

    private function no(AiKind $kind, string $capability, AiAbout $about, AiVendor $vendor): ?Ending
    {
        return $this->listen->no($capability, $about) ?? $this->answer->no($kind, $vendor) ?? match (true) {
            $this->days->isSpent($capability) => Ending::unavailable(self::BUDGET_REACHED),
            $this->breaker->isClosedFor($capability) => Ending::unavailable(self::STOPPED_AFTER_FAULTS),
            default => null,
        };
    }
}
