<?php

declare(strict_types=1);

namespace App\Modules\Education\Actions\Watch;

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Models\User;
use App\Modules\Education\Support\ViewCount;
use App\Modules\Foundation\SignIn\Surface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The press on "play" of a signed-in person: the signed addresses of both versions, and one view a day (plan-WP-23 decision 22). */
final class PlayVideo
{
    public function __construct(
        private readonly ReadVideos $videos,
        private readonly FileStore $files,
        private readonly ViewCount $views,
    ) {}

    /**
     * @param  bool  $isLowData  the version that will play first
     * @param  Surface::PatientWeb|Surface::PatientApp  $surface
     * @param  string  $route  the route that plays a piece for this surface
     * @return array{standard: string, low_data: string}
     *
     * @throws NotFoundHttpException 404: not shown to this person now
     */
    public function handle(User $user, string $videoId, bool $isLowData, Surface $surface, string $route): array
    {
        $video = $this->videos->find($videoId, 'en') ?? throw new NotFoundHttpException;
        $files = StoredFile::query()->findMany([$video['files']['standard']['id'], $video['files']['low_data']['id']])->keyBy('id');
        $link = fn (string $id): string => $this->files->playLink($files->get($id) ?? throw new NotFoundHttpException, $route, $video['seconds']);
        $addresses = ['standard' => $link($video['files']['standard']['id']), 'low_data' => $link($video['files']['low_data']['id'])];
        $this->views->note($user, $video['id'], 'play', $isLowData, $surface);

        return $addresses;
    }
}
