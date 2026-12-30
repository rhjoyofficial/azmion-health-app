<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Core\Settings\SettingsService;
use App\Core\Ui\CoverPicture;
use App\Core\Ui\UiPreferences;
use App\Modules\Education\Actions\Reports\ReportVideo;
use App\Modules\Education\Actions\Watch\ReadVideos;
use App\Modules\Education\Http\Requests\Watch\WatchListRequest;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The props of the two pages of a patient (types/patient-videos.d.ts). Nobody but this person sees them, and still they hold no id of a
 * file, no number of views and no name but the publisher's. Covers and subtitles come from the signed-in addresses, so the rule is asked
 * for each of them and nobody keeps them (plan-WP-23 decision 29).
 *
 * @phpstan-import-type Card from ShowableVideo
 */
final class WatchPages
{
    public const string PLAY_ROUTE = 'app.media.videos.play';

    public function __construct(
        private readonly ReadVideos $videos,
        private readonly SettingsService $settings,
        private readonly CoverPicture $pictures,
    ) {}

    /** @return array<string, mixed> */
    public function list(WatchListRequest $request): array
    {
        $prefs = UiPreferences::for($request);
        $language = $request->language();
        $topics = $this->videos->topics($language);
        $list = $this->videos->list($language, $request->topic($topics), $request->search(), $request->cursor(),
            $this->size($prefs));

        return [
            'videos' => array_map(fn (array $video): array => $this->card($video, $prefs->lowData()), $list['videos']),
            'topics' => $topics,
            'filters' => ['q' => $request->search(), 'topic' => $request->topic($topics), 'language' => $language],
            'listHref' => self::to(),
            'olderCursor' => $list['older'],
            'laterPage' => $request->cursor() !== null,
            'healthNote' => $this->healthNote($prefs->locale()),
            // Nothing in this language at all, whatever was searched.
            'empty' => $list['videos'] === [] && $topics === [] && ($request->search() === null || ! $this->videos->any($language)),
        ];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws NotFoundHttpException 404: not shown now
     */
    public function show(string $videoId, UiPreferences $prefs, bool $mayReport): array
    {
        $video = $this->videos->find($videoId, $prefs->locale()) ?? throw new NotFoundHttpException;

        return [
            'title' => $video['title'],
            'publisher' => $video['publisher'],
            'topic' => $video['topic'] === null ? null : [
                'name' => $video['topic']['name'], 'href' => self::to().'?'.http_build_query(['topic' => $video['topic']['key'], 'language' => $video['language']]),
            ],
            'publishedOn' => $video['publishedOn'],
            'seconds' => $video['seconds'],
            'language' => $video['language'],
            'healthNote' => $this->healthNote($prefs->locale()),
            'description' => $video['description'],
            'picture' => $this->picture($video, $prefs->lowData()),
            'bytes' => ['standard' => $video['files']['standard']['bytes'], 'lowData' => $video['files']['low_data']['bytes']],
            'captionsUrl' => $video['captionsId'] === null ? null : "/app/media/video-captions/{$video['id']}",
            'more' => array_map(fn (array $other): array => $this->card($other, $prefs->lowData()),
                $this->videos->more($video['id'], $video['language'], $this->settings->int('site.video_more_count'))),
            'listHref' => self::to(),
            'bookHref' => $video['doctorId'] === null ? null : '/app/book/'.$video['doctorId'],
            'report' => ! $mayReport ? null : ['url' => self::to($video['id'], 'reports'), 'reasons' => ReportVideo::REASONS, 'maxNoteLength' => 500],
            'play' => self::to($video['id'], 'play'),
            'complete' => self::to($video['id'], 'complete'),
        ];
    }

    public static function to(string $videoId = '', string $what = ''): string
    {
        return '/app/videos'.($videoId === '' ? '' : "/{$videoId}").($what === '' ? '' : "/{$what}");
    }

    /**
     * @param  Card  $video
     * @return array<string, mixed>
     */
    private function card(array $video, bool $lowData): array
    {
        return [
            'title' => $video['title'],
            'href' => self::to($video['id']),
            'seconds' => $video['seconds'],
            'publishedOn' => $video['publishedOn'],
            'publisher' => $video['publisher'],
            'topic' => $video['topic']['name'] ?? null,
            'picture' => $this->picture($video, $lowData),
        ];
    }

    /**
     * @param  array{id: string, cover: list<array{width: int, bytes: int}>, ...}  $video
     * @return array{url: string, copies: list<array{url: string, width: int}>}|null
     */
    private function picture(array $video, bool $lowData): ?array
    {
        return $this->pictures->of($video['cover'], $lowData, fn (int $width): string => "/app/media/video-covers/{$video['id']}/{$width}");
    }

    /** Videos on one page of the list. */
    public function size(UiPreferences $prefs): int
    {
        $size = $this->settings->int('site.videos_per_page');

        return $prefs->lowData() ? min($size, $prefs->lowDataPageSize()) : $size;
    }

    /** The words of `videos.disclaimer_text`: health information is not advice for one person. */
    public function healthNote(string $locale): string
    {
        $note = $this->settings->json('videos.disclaimer_text');

        return is_string($note[$locale] ?? null) ? $note[$locale] : '';
    }
}
