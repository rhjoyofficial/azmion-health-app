<?php

declare(strict_types=1);

namespace App\Modules\AI\Support;

use App\Core\Settings\SettingsService;
use App\Modules\AI\Enums\AiKind;
use App\Modules\AI\Models\AiJob;
use App\Modules\AI\Models\AiVendor;

/** Would a new task be told the very same thing as this one was? By the hash of its paper, the sound among it. */
final class SamePaper
{
    public function __construct(private readonly AiWorks $works, private readonly SettingsService $settings) {}

    public function as(AiJob $job): bool
    {
        $work = $this->works->of(AiKind::from($job->kind));
        $about = $work->about((string) $job->subject_id);
        $inputs = $about === null ? null : $work->inputs((string) $job->subject_id, $about);
        if ($about === null || $inputs === null || $job->input_hash === null) {
            return false;
        }

        return TaskPaper::write($job, AiVendor::query()->findOrFail($job->vendor_id), $work, $about, $inputs, TaskPaper::limit($this->settings, $work))->hash === $job->input_hash;
    }
}
