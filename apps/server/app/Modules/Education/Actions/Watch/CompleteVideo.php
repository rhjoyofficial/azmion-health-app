<?php

declare(strict_types=1);

namespace App\Modules\Education\Actions\Watch;

use App\Models\User;
use App\Modules\Education\Support\ViewCount;
use App\Modules\Foundation\SignIn\Surface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The player says that the film was watched to the end: once a day for each person (plan-WP-23 decision 22). */
final class CompleteVideo
{
    public function __construct(private readonly ReadVideos $videos, private readonly ViewCount $views) {}

    /**
     * @param  Surface::PatientWeb|Surface::PatientApp  $surface
     *
     * @throws NotFoundHttpException 404: not shown to this person now
     */
    public function handle(User $user, string $videoId, bool $isLowData, Surface $surface): void
    {
        if (! $this->videos->isShown($videoId)) {
            throw new NotFoundHttpException;
        }
        $this->views->note($user, $videoId, 'complete', $isLowData, $surface);
    }
}
