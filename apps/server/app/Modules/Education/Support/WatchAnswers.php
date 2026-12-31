<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Core\Ui\CoverPicture;
use App\Core\Ui\UiPreferences;
use App\Modules\Education\Actions\Watch\ReadVideos;
use App\Modules\Education\Http\Requests\Watch\WatchListRequest;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * What the patient app gets about the health videos (spec/05 M16): the same reads as the pages of the website (WatchPages), with the
 * addresses of the app. An address begins with `/api/v1` and names no host.
 *
 * @phpstan-import-type Card from ShowableVideo
 */
final class WatchAnswers
{
    public const string PLAY_ROUTE = 'api.media.videos.play';

    public function __construct(
        private readonly ReadVideos $videos,
        private readonly WatchPages $pages,
        private readonly CoverPicture $pictures,
    ) {}

    /** @return array{data: list<array<string, mixed>>, meta: array{limit: int, has_more: bool, next_cursor: string|null}, links: array{next: string|null}} */
    public function list(WatchListRequest $request): array
    {
        $prefs = UiPreferences::for($request);
        $language = $request->language();
        $topic = $request->topic($this->videos->topics($language));
        $limit = $this->pages->size($prefs);
        $list = $this->videos->list($language, $topic, $request->search(), $request->cursor(), $limit);
        $next = $list['older'];

        return [
            'data' => array_map(fn (array $video): array => $this->card($video, $prefs->lowData()), $list['videos']),
            'meta' => ['limit' => $limit, 'has_more' => $next !== null, 'next_cursor' => $next],
            'links' => ['next' => $next === null ? null : '/api/v1/videos?'.http_build_query(
                array_filter(['language' => $language, 'topic' => $topic, 'q' => $request->search(), 'cursor' => $next], fn (?string $part): bool => $part !== null))],
        ];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws NotFoundHttpException 404: not shown now
     */
    public function show(string $videoId, UiPreferences $prefs): array
    {
        $video = $this->videos->find($videoId, $prefs->locale()) ?? throw new NotFoundHttpException;

        return [
            ...$this->card($video, $prefs->lowData()),
            'language' => $video['language'],
            'description' => $video['description'],
            'health_note' => $this->pages->healthNote($prefs->locale()),
            'bytes' => ['standard' => $video['files']['standard']['bytes'], 'low_data' => $video['files']['low_data']['bytes']],
            'captions_url' => $video['captionsId'] === null ? null : "/api/v1/media/video-captions/{$video['id']}",
            'doctor_id' => $video['doctorId'],
        ];
    }

    /**
     * @param  Card  $video
     * @return array<string, mixed>
     */
    private function card(array $video, bool $lowData): array
    {
        return [
            'id' => $video['id'],
            'title' => $video['title'],
            'seconds' => $video['seconds'],
            'published_on' => $video['publishedOn'],
            'publisher' => ['name' => $video['publisher']['name'], 'bmdc_number' => $video['publisher']['bmdcNumber']],
            'topic' => $video['topic'],
            'cover' => $this->pictures->of($video['cover'], $lowData, fn (int $width): string => "/api/v1/media/video-covers/{$video['id']}/{$width}"),
        ];
    }
}
