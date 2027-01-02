<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Core\Directory\VideoDoctor;
use App\Core\Directory\VideoDoctors;
use App\Core\Files\Bucket;
use App\Core\Files\Models\StoredFile;
use App\Core\Http\InvalidListQuery;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Education\Models\HealthVideo;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * Which health video is there to be seen, and nothing else decides it (plan-WP-10 decision 24, plan-WP-23 decisions 19 and 20). A video
 * counts while ALL of this holds: `videos.enabled` is on; it is published, and its moment has come, which the table cannot know; the
 * company made it, or a doctor who may be booked now (VideoDoctors::visible(), the rule of the public doctor list itself); its length is
 * known; both streams are `ready`, each one live MP4 file in the bucket health-videos.
 *
 * One class for each audience says what it needs besides: ReadPublicVideos for anybody, Watch\ReadVideos for who is signed in. "Published
 * but the doctor is away" stands in no table: it is asked each time, so it is never wrong because a job did not run.
 *
 * What comes back holds what a page shows: never a status, an uploader, a reviewer, a note or a count. The ids of files and of the doctor
 * in find() are for the addresses of the page.
 *
 * @phpstan-type Card array{id: string, title: string, seconds: int, publishedOn: string, publisher: array{name: string, bmdcNumber: string|null}, topic: array{key: string, name: string}|null, cover: list<array{width: int, bytes: int}>}
 * @phpstan-type Found array{id: string, title: string, seconds: int, publishedOn: string, publisher: array{name: string, bmdcNumber: string|null}, topic: array{key: string, name: string}|null, cover: list<array{width: int, bytes: int}>, description: string|null, files: array{standard: array{id: string, bytes: int}, low_data: array{id: string, bytes: int}}, captionsId: string|null, doctorId: string|null, language: string}
 */
abstract class ShowableVideo
{
    private const array LANGUAGES = ['bn', 'en'];

    public function __construct(
        private readonly SettingsService $settings,
        private readonly Clock $clock,
        private readonly VideoDoctors $doctors,
    ) {}

    /**
     * What this audience needs besides, as a condition over `health_videos` under the alias `v`. Written as the index has it: a bound
     * value would hide it from the planner.
     *
     * @return literal-string
     */
    abstract protected function audience(): string;

    public function enabled(): bool
    {
        return $this->settings->bool('videos.enabled');
    }

    /** Is there one video in this language? */
    public function any(string $locale): bool
    {
        return $this->enabled() && $this->newest($this->shown($locale))->limit(1)->select('v.id')->exists();
    }

    /**
     * One page of the list, newest first. `older` is the cursor of the next page: the public id of the last video here, or
     * null at the end (lead decision T1).
     *
     * @param  string|null  $topic  the key of a topic of topics()
     * @param  string|null  $q  words of the title, taken as they are
     * @return array{videos: list<Card>, older: string|null}
     *
     * @throws InvalidListQuery the cursor names no video of this very list (any more), or nothing is left behind it
     */
    public function list(string $locale, ?string $topic, ?string $q, ?string $cursor, int $limit): array
    {
        if (! $this->enabled()) {
            return ['videos' => [], 'older' => null];
        }

        $query = $this->newest($this->shown($locale));
        if ($topic !== null) {
            $query->where('t.key', $topic);
        }
        if ($q !== null) {
            // One normal form for both: the Bangla letters with a dot can be typed as one sign or as two.
            $query->whereRaw('normalize(v.title, NFC) ILIKE normalize(?, NFC)', ['%'.addcslashes($q, '\\%_').'%']);
        }

        if ($cursor === null) {
            return $this->page(array_values($query->limit($limit + 1)->get()->all()), $locale, $limit);
        }
        if (! Str::isUuid($cursor)) {
            throw InvalidListQuery::field('cursor', 'This place in the list does not exist.');
        }

        // The page begins at the video of the cursor: it comes first when it is still in this very list.
        $rows = array_values($query
            ->whereRaw('(v.published_at, v.id) <= ((SELECT c.published_at FROM health_videos c WHERE c.id = ?), ?::uuid)', [$cursor, $cursor])
            ->limit($limit + 2)->get()->all());
        $at = array_shift($rows);
        if ($at?->id !== strtolower($cursor) || $rows === []) {
            throw InvalidListQuery::field('cursor', 'This place in the list does not exist.');
        }

        return $this->page($rows, $locale, $limit);
    }

    /**
     * The active topics that have a video in this language, in the order of the admin.
     *
     * @return list<array{key: string, name: string}>
     */
    public function topics(string $locale): array
    {
        if (! $this->enabled()) {
            return [];
        }

        return array_values(DB::table('health_video_topics as own')
            ->where('own.is_active', true)
            ->whereExists($this->shown($locale)->whereColumn('v.topic_id', 'own.id')->select(DB::raw('1')))
            ->orderBy('own.sort')->orderBy('own.key')
            ->get(['own.key', 'own.name_bn', 'own.name_en'])
            ->map(fn (stdClass $topic): array => ['key' => $topic->key, 'name' => $locale === 'bn' ? $topic->name_bn : $topic->name_en])
            ->all());
    }

    /**
     * One video, or null: private, taken off, unknown, of a doctor who is away and in another language are the same.
     *
     * @param  string|null  $language  only a video in this language
     * @return Found|null
     */
    protected function one(string $id, ?string $language, string $locale): ?array
    {
        // The copies of its cover come in the same read: the page and every press begin here (plan-WP-10 decision 35).
        $row = $this->enabled() && Str::isUuid($id) ? $this->shown($language)->where('v.id', $id)->selectRaw(
            <<<'SQL'
                (SELECT json_agg(json_build_object('width', substr(split_part(k.object_key, '/', 3), 2)::int, 'bytes', k.size_bytes)
                                 ORDER BY substr(split_part(k.object_key, '/', 3), 2)::int)
                   FROM files k
                  WHERE k.bucket = ? AND k.deleted_at IS NULL
                    AND k.object_key COLLATE "C" >= 'video-cover-variants/' || c.id || '/w'
                    AND k.object_key COLLATE "C" < 'video-cover-variants/' || c.id || '/x') AS copies
                SQL,
            [Bucket::PublicMedia->value],
        )->first() : null;
        if ($row === null) {
            return null;
        }
        /** @var list<array{width: int, bytes: int}> $copies */
        $copies = json_decode($row->copies ?? '[]', true, flags: JSON_THROW_ON_ERROR);

        return [
            ...$this->card($row, $locale, $copies, $this->named([$row], $locale)),
            'description' => $row->description,
            'files' => [
                'standard' => ['id' => $row->standard_id, 'bytes' => (int) $row->standard_bytes],
                'low_data' => ['id' => $row->low_data_id, 'bytes' => (int) $row->low_data_bytes],
            ],
            'captionsId' => $row->caption_file_id,
            'doctorId' => $row->doctor_id,
            'language' => $row->language,
        ];
    }

    /**
     * Other videos for the page of one: its topic first, then the newest.
     *
     * @return list<Card>
     */
    public function more(string $id, string $locale, int $limit): array
    {
        if ($limit < 1 || ! $this->enabled() || ! Str::isUuid($id)) {
            return [];
        }

        $query = $this->shown($locale)
            ->where('v.id', '<>', $id)
            ->orderByRaw('(v.topic_id = (SELECT c.topic_id FROM health_videos c WHERE c.id = ?)) DESC NULLS LAST', [$id]);

        return $this->cards(array_values($this->newest($query)->limit($limit)->get()->all()), $locale);
    }

    /** May this file be played now? Only a stream of a video that is shown: never its source. Asked again for every piece. */
    public function playable(string $fileId): bool
    {
        return $this->enabled() && Str::isUuid($fileId) && $this->shown()
            ->whereIn('v.id', DB::table('health_video_renditions')->where('file_id', $fileId)->select('video_id'))
            ->exists();
    }

    /** May the cover and the subtitles of this video be seen now? */
    public function isShown(string $videoId): bool
    {
        return $this->enabled() && Str::isUuid($videoId) && $this->shown()->where('v.id', $videoId)->exists();
    }

    /** The live subtitles of a video. Whether they may be seen is isShown(). */
    public function captionsOf(string $videoId): ?StoredFile
    {
        return Str::isUuid($videoId)
            ? StoredFile::query()->whereNull('deleted_at')->whereIn('id', DB::table('health_videos')->where('id', $videoId)->select('caption_file_id'))->first()
            : null;
    }

    /** The rule. Every query of this class begins here; without a language only where one id is asked for. */
    final protected function shown(?string $language = null): Builder
    {
        [$isBookable, $values] = $this->doctors->visible();
        $query = DB::table('health_videos as v')
            ->whereRaw($this->audience())
            ->where('v.published_at', '<=', $this->clock->now()->format('Y-m-d H:i:s.uP'))
            ->where(fn (Builder $by) => $by->where('v.publisher_type', 'company')->orWhereExists(fn (Builder $doctor) => $doctor
                ->selectRaw('1')->from('doctors as d')->whereColumn('d.id', 'v.doctor_id')->whereRaw($isBookable, $values)))
            ->whereNotNull('v.duration_seconds')
            ->leftJoin('health_video_topics as t', fn ($join) => $join->on('t.id', '=', 'v.topic_id')->where('t.is_active', true))
            ->leftJoin('files as c', fn ($join) => $join->on('c.id', '=', 'v.cover_file_id')->whereNull('c.deleted_at'))
            ->select([
                'v.id', 'v.title', 'v.description', 'v.language', 'v.duration_seconds', 'v.published_at', 'v.doctor_id', 'v.caption_file_id',
                't.key as topic_key', 't.name_bn as topic_name_bn', 't.name_en as topic_name_en', 'c.id as cover_id',
                'standard.id as standard_id', 'standard.size_bytes as standard_bytes',
                'low_data.id as low_data_id', 'low_data.size_bytes as low_data_bytes',
            ]);
        if ($language !== null) {
            $query->where('v.language', in_array($language, self::LANGUAGES, true) ? $language : '');
        }
        foreach (['standard', 'low_data'] as $kind) {
            $query
                ->join("health_video_renditions as {$kind}_stream", fn ($join) => $join->on("{$kind}_stream.video_id", '=', 'v.id')
                    ->where("{$kind}_stream.kind", $kind)->where("{$kind}_stream.status", 'ready'))
                ->join("files as {$kind}", fn ($join) => $join->on("{$kind}.id", '=', "{$kind}_stream.file_id")
                    ->whereNull("{$kind}.deleted_at")->where("{$kind}.bucket", Bucket::HealthVideos->value)->where("{$kind}.mime", HealthVideo::STREAM_MIME));
        }

        return $query;
    }

    final protected function newest(Builder $query): Builder
    {
        return $query->orderByDesc('v.published_at')->orderByDesc('v.id');
    }

    /**
     * @param  list<stdClass>  $rows  one more than fits, when an older page exists
     * @return array{videos: list<Card>, older: string|null}
     */
    private function page(array $rows, string $locale, int $limit): array
    {
        $shown = array_slice($rows, 0, $limit);

        return [
            'videos' => $this->cards($shown, $locale),
            'older' => count($rows) > $limit ? array_last($shown)?->id : null,
        ];
    }

    /**
     * @param  list<stdClass>  $rows
     * @return list<Card>
     */
    private function cards(array $rows, string $locale): array
    {
        $copies = $this->copies(array_values(array_filter(array_column($rows, 'cover_id'))));

        $doctors = $this->named($rows, $locale);

        return array_map(fn (stdClass $row): array => $this->card($row, $locale, $copies[$row->cover_id ?? ''] ?? [], $doctors), $rows);
    }

    /**
     * @param  list<array{width: int, bytes: int}>  $copies  of its cover, small to large
     * @param  array<string, VideoDoctor>  $doctors  of named()
     * @return Card
     */
    private function card(stdClass $row, string $locale, array $copies, array $doctors): array
    {
        $doctor = $doctors[$row->doctor_id ?? ''] ?? null;

        return [
            'id' => $row->id,
            'title' => $row->title,
            'seconds' => (int) $row->duration_seconds,
            'publishedOn' => self::day($row->published_at),
            'publisher' => $row->doctor_id === null
                ? ['name' => $this->company($row->language), 'bmdcNumber' => null]
                : ['name' => trim("{$doctor?->title} {$doctor?->name}"), 'bmdcNumber' => $doctor?->bmdcNumber],
            'topic' => $row->topic_key === null ? null : [
                'key' => $row->topic_key, 'name' => $locale === 'bn' ? $row->topic_name_bn : $row->topic_name_en,
            ],
            'cover' => $copies,
        ];
    }

    /**
     * The small copies of these covers in one query: cover file id => its copies, small to large. LATERAL with OFFSET 0: one look into the
     * index for each cover (as CmsImageCopies).
     *
     * @param  list<string>  $coverIds  ids from the database
     * @return array<string, list<array{width: int, bytes: int}>>
     */
    private function copies(array $coverIds): array
    {
        if ($coverIds === []) {
            return [];
        }

        $rows = DB::select(
            <<<'SQL'
                SELECT c.id AS cover_id, substr(split_part(k.object_key, '/', 3), 2)::int AS width, k.size_bytes
                FROM unnest(?::uuid[]) c (id)
                CROSS JOIN LATERAL (SELECT f.object_key, f.size_bytes FROM files f WHERE f.bucket = ? AND f.deleted_at IS NULL
                    AND f.object_key COLLATE "C" >= 'video-cover-variants/' || c.id || '/w'
                    AND f.object_key COLLATE "C" < 'video-cover-variants/' || c.id || '/x' OFFSET 0) k
                ORDER BY width
                SQL,
            ['{'.implode(',', array_unique($coverIds)).'}', Bucket::PublicMedia->value],
        );

        $copies = [];
        foreach ($rows as $row) {
            $copies[$row->cover_id][] = ['width' => (int) $row->width, 'bytes' => (int) $row->size_bytes];
        }

        return $copies;
    }

    /**
     * The doctors of these videos, in one read; none is asked for when the company made them all.
     *
     * @param  list<stdClass>  $rows
     * @return array<string, VideoDoctor>
     */
    private function named(array $rows, string $locale): array
    {
        return $this->doctors->named(array_values(array_unique(array_filter(array_column($rows, 'doctor_id')))), $locale);
    }

    /** The company in the language of the video; without a Bangla name it goes by the English one (spec/08). */
    private function company(string $language): string
    {
        $bangla = $language === 'bn' ? $this->settings->string('brand.name_bn') : '';

        return $bangla !== '' ? $bangla : $this->settings->string('brand.name_en');
    }

    final protected static function day(string $moment): string
    {
        return DhakaTime::date(CarbonImmutable::parse($moment));
    }
}
