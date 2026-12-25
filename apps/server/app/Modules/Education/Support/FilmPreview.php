<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Models\User;
use App\Modules\Education\Models\HealthVideo;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The two versions of a film before everybody may see it, for its doctor and for the staff who may watch it (plan-WP-23 decision 29).
 * The policy is asked at the press and at every piece: whoever loses the right loses the film at the next piece, whatever the address
 * still allows. The original has no way in here.
 */
final class FilmPreview
{
    public function __construct(private readonly VideoRows $rows, private readonly FileStore $files) {}

    /**
     * What a page says before the press.
     *
     * @return array{play: string, coverUrl: string|null, captionsUrl: string|null, bytes: array{standard: int, lowData: int}}|null null: no film to watch
     */
    public function props(HealthVideo $video, VideoSide $side): ?array
    {
        $versions = $this->versions($video);

        return $versions === null ? null : [
            'play' => $side->to($video->id, 'play'),
            'coverUrl' => VideoCovers::addresses($side, [$video])[$video->id] ?? null,
            'captionsUrl' => $video->caption_file_id === null ? null : $side->captions($video->id, $video->caption_file_id),
            'bytes' => ['standard' => $versions['standard']->size_bytes, 'lowData' => $versions['low_data']->size_bytes],
        ];
    }

    /** The answer to the press on "play": two signed addresses, kept by nobody. */
    public function play(User $user, VideoSide $side, string $videoId): JsonResponse
    {
        $video = $this->rows->find($user, $videoId, $side->watches());
        $versions = $this->versions($video) ?? throw new NotFoundHttpException;
        $link = fn (string $kind): string => $this->files->playLink($versions[$kind], $side->playRoute(), (int) $video->duration_seconds);

        return new JsonResponse(['standard' => $link('standard'), 'lowData' => $link('low_data')], headers: ['Cache-Control' => 'private, no-store']);
    }

    /** One piece of a version. */
    public function piece(Request $request, User $user, VideoSide $side, string $fileId): Response
    {
        return $this->files->play($request, $fileId, function (StoredFile $file) use ($user, $side): bool {
            $video = HealthVideo::query()->whereHas('renditions', fn ($query) => $query->where('file_id', $file->id)->where('status', 'ready'))->first();

            return $video !== null && $user->can($side->watches(), $video);
        });
    }

    /**
     * A small file of the video for whoever may see it now.
     *
     * @param  string  $ability  `watchOwn`, `watch` or `seeCover`
     *
     * @throws ModelNotFoundException 404
     */
    public function small(Request $request, User $user, string $videoId, string $ability, ?StoredFile $file): Response
    {
        $video = $this->rows->find($user, $videoId, $ability);

        return $this->files->servePrivate($request, $file ?? throw new NotFoundHttpException, fn (): bool => $user->can($ability, $video));
    }

    /** @return array{standard: StoredFile, low_data: StoredFile}|null both or nothing */
    private function versions(HealthVideo $video): ?array
    {
        if ($video->isFilmGone() || in_array($video->status, ['draft', 'processing', 'failed'], true)) {
            return null;
        }
        $ids = $video->renditions()->where('status', 'ready')->pluck('file_id', 'kind');
        $files = StoredFile::query()->whereIn('id', $ids->filter()->values())->whereNull('deleted_at')->get()->keyBy('id');
        $standard = $files->get((string) $ids->get('standard'));
        $lowData = $files->get((string) $ids->get('low_data'));

        return $standard === null || $lowData === null ? null : ['standard' => $standard, 'low_data' => $lowData];
    }
}
