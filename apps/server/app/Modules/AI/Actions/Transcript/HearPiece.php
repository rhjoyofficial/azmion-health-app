<?php

declare(strict_types=1);

namespace App\Modules\AI\Actions\Transcript;

use App\Modules\AI\Actions\AskAi;
use App\Modules\AI\Enums\AiKind;
use App\Modules\AI\Models\AiJob;
use App\Modules\AI\Support\SamePaper;
use App\Modules\AI\Work\TrackWork;

/** A piece of sound lies there: have it written down. It may be told twice, and once more with a longer file: the same sound is heard once. */
final class HearPiece
{
    public function __construct(private readonly AskAi $ask, private readonly SamePaper $same) {}

    /** @return AiJob|null null: heard already, or nothing to hear */
    public function handle(string $pieceId): ?AiJob
    {
        $last = AiJob::query()->where('subject_type', TrackWork::SUBJECT)->where('subject_id', $pieceId)->where('kind', AiKind::Track->value)
            ->where('status', 'succeeded')->orderByDesc('id')->first();

        return $last !== null && $this->same->as($last) ? null : $this->ask->handle(AiKind::Track, TrackWork::SWITCH, $pieceId);
    }
}
