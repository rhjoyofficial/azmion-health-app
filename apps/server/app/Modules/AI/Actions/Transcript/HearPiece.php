<?php

declare(strict_types=1);

namespace App\Modules\AI\Actions\Transcript;

use App\Core\Settings\SettingsService;
use App\Modules\AI\Actions\AskAi;
use App\Modules\AI\Enums\AiKind;
use App\Modules\AI\Models\AiJob;
use App\Modules\AI\Models\AiVendor;
use App\Modules\AI\Support\AiWorks;
use App\Modules\AI\Support\TaskPaper;
use App\Modules\AI\Work\TrackWork;

/** A piece of sound lies there: have it written down. It may be told twice, and once more with a longer file: the same sound is heard once. */
final class HearPiece
{
    public function __construct(private readonly AiWorks $works, private readonly AskAi $ask, private readonly SettingsService $settings) {}

    /** @return AiJob|null null: heard already, or nothing to hear */
    public function handle(string $pieceId): ?AiJob
    {
        return $this->isHeard($pieceId) ? null : $this->ask->handle(AiKind::Track, TrackWork::SWITCH, $pieceId);
    }

    /** By what stood on the paper of the last task that was done, the hash of the sound among it. */
    private function isHeard(string $pieceId): bool
    {
        $last = AiJob::query()->where('subject_type', 'recording_track')->where('subject_id', $pieceId)->where('kind', AiKind::Track->value)
            ->where('status', 'succeeded')->orderByDesc('id')->first();
        $work = $this->works->of(AiKind::Track);
        $about = $last === null ? null : $work->about($pieceId);
        $inputs = $about === null ? null : $work->inputs($pieceId, $about);
        if ($last === null || $about === null || $inputs === null) {
            return false;
        }

        return TaskPaper::write($last, AiVendor::query()->findOrFail($last->vendor_id), $work, $about, $inputs, TaskPaper::limit($this->settings, $work))->hash === $last->input_hash;
    }
}
