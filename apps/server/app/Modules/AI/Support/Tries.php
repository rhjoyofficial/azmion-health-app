<?php

declare(strict_types=1);

namespace App\Modules\AI\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\AI\Enums\AiKind;
use App\Modules\AI\Models\AiJob;

/** May something be asked again that was asked before? A page that is opened ten times must not ask ten times. A consult has a handful of tasks (index ai_jobs_consult_kind_index). */
final class Tries
{
    public function __construct(private readonly SettingsService $settings, private readonly Clock $clock) {}

    /** Not while one is open. After a no or a failure only when the pause of `ai.breaker_open_seconds` is over. */
    public function mayAsk(AiKind $kind, string $consultId, string $subjectId): bool
    {
        $last = AiJob::query()->where('consult_id', $consultId)->where('kind', $kind->value)->where('subject_id', $subjectId)->orderByDesc('id')->first(['status', 'error', 'finished_at']);

        return match ($last?->status) {
            null, 'succeeded' => true,
            'queued', 'running' => false,
            default => $last->error === 'input_changed' || $last->finished_at?->addSeconds($this->settings->int('ai.breaker_open_seconds'))->lessThan($this->clock->now()) === true,
        };
    }

    public function isOpen(AiKind $kind, string $consultId, string $subjectId): bool
    {
        return AiJob::query()->where('consult_id', $consultId)->where('kind', $kind->value)->where('subject_id', $subjectId)->whereIn('status', ['queued', 'running'])->exists();
    }
}
