<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Core\Desk\DeskCount;
use App\Core\Desk\DeskLine;
use App\Core\Desk\DeskWork;
use App\Models\User;

/** Videos of doctors that wait for approval. */
final readonly class VideosDesk implements DeskWork
{
    public function __construct(private DeskCount $count) {}

    public function linesFor(User $staff): array
    {
        return $staff->can(VideoKeys::DECIDE) ? ['videos' => fn (): ?DeskLine => $this->count->since(VideosThatWait::query(), 'submitted_at', '/admin/videos/review')] : [];
    }
}
