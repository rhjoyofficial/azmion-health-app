<?php

declare(strict_types=1);

namespace App\Modules\Web\Http\Controllers;

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Settings\SettingsService;
use App\Core\Ui\UiPreferences;
use App\Modules\Education\Actions\ReadPublicVideos;
use App\Modules\Web\Support\Seo;
use App\Modules\Web\Support\SeoJson;
use App\Modules\Web\Support\SiteProps;
use App\Modules\Web\Support\SiteUrl;
use App\Modules\Web\Support\VideoCards;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * GET /{locale}/videos/{video} (site.videos.show): one public health video with its player (plan-WP-10 decisions 24, 24a).
 *
 * The two signed addresses are the prop `play`, which only a press asks for: a page that held them would change at every load
 * (no 304 any more), and everybody who opens it would carry an address nobody uses.
 */
final class VideoController
{
    private const int DESCRIPTION_LENGTH = 160;

    public function __construct(
        private readonly ReadPublicVideos $videos,
        private readonly VideoCards $cards,
        private readonly FileStore $files,
        private readonly SettingsService $settings,
        private readonly SiteProps $props,
    ) {}

    public function __invoke(Request $request, string $locale, string $video): Response
    {
        $shown = $this->videos->find($video, $locale) ?? abort(404);
        $preferences = UiPreferences::for($request);
        $lowData = $preferences->lowData();
        $other = $locale === 'bn' ? 'en' : 'bn';
        $note = $this->settings->json('videos.disclaimer_text');
        $description = Str::limit(Str::squish((string) $shown['description']), self::DESCRIPTION_LENGTH);
        $preview = VideoCards::largest($shown['id'], $shown['cover']);

        return Inertia::render('website/video', [
            ...$this->props->page($request, new Seo(
                title: $shown['title'],
                description: $description,
                canonical: SiteUrl::path('site.videos.show', $locale, ['video' => $shown['id']]),
                ogType: 'video.other',
                image: $preview,
                structuredData: $preview === null ? null : SeoJson::video($shown['title'], Seo::first($description, $shown['title']), $preview, $shown['publishedOn'], $shown['seconds']),
                // A video stands in one language: the switch opens the other list, never a twin.
            ), $this->videos->any($other) ? [$other => SiteUrl::path('site.videos', $other)] : []),
            'title' => $shown['title'],
            'publisher' => $shown['publisher'],
            'topic' => $shown['topic'] === null ? null : [
                'name' => $shown['topic']['name'],
                'href' => SiteUrl::path('site.videos', $locale, ['topic' => $shown['topic']['key']]),
            ],
            'publishedOn' => $shown['publishedOn'],
            'seconds' => $shown['seconds'],
            'healthNote' => is_string($note[$locale] ?? null) ? $note[$locale] : '',
            'description' => $shown['description'],
            'picture' => $this->cards->picture($shown['id'], $shown['cover'], $lowData),
            'bytes' => ['standard' => $shown['files']['standard']['bytes'], 'lowData' => $shown['files']['low_data']['bytes']],
            'more' => fn (): array => $this->cards->of(
                $this->videos->more($shown['id'], $locale, $this->settings->int('site.video_more_count')), $locale, $lowData,
            ),
            'listHref' => SiteUrl::path('site.videos', $locale),
            'play' => Inertia::optional(fn (): array => $this->addresses($shown['files']['standard']['id'], $shown['files']['low_data']['id'], $shown['seconds'])),
        ]);
    }

    /** @return array{standard: string, lowData: string, expiresAt: string} */
    private function addresses(string $standardId, string $lowDataId, int $seconds): array
    {
        $files = StoredFile::query()->findMany([$standardId, $lowDataId])->keyBy('id');
        [$standard, $lowData] = array_map(
            fn (string $id): string => $this->files->playLink($files->get($id) ?? abort(404), 'public.video.play', $seconds),
            [$standardId, $lowDataId],
        );
        parse_str((string) parse_url($standard, PHP_URL_QUERY), $query);
        $expires = is_string($query['expires'] ?? null) ? (int) $query['expires'] : 0;

        return [
            'standard' => $standard,
            'lowData' => $lowData,
            'expiresAt' => CarbonImmutable::createFromTimestampUTC($expires)->toIso8601ZuluString(),
        ];
    }
}
