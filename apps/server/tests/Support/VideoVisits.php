<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Files\FileStore;
use App\Core\Files\ObjectPath;
use App\Core\Http\Middleware\Idempotency;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Support\ReviewChecks;
use App\Modules\Education\Support\VideoPromises;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/** Visits to the pages of the health videos as a browser makes them (plan-WP-23, group C "own and review"). */
final class VideoVisits
{
    private const array SHARED = ['errors', 'brand', 'prefs', 'auth', 'sampleMode', 'sidebar', 'sessionTimeout', 'notices', 'stepUp', 'problem', 'pickedPerson', 'menuCounts'];

    /**
     * The props of the page itself, held against its type; no answer may be kept by anybody.
     *
     * @return array<string, mixed>
     */
    public static function open(string $url, string $component): array
    {
        $response = self::visit($url)->assertOk();
        $own = array_diff_key($response->json('props'), array_flip(self::SHARED));

        expect($response->json('component'))->toBe($component)
            ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store')
            ->and(VideoPagesContract::mismatches($component, $own))->toBe([]);

        return $own;
    }

    /** @return TestResponse<Response> */
    public static function visit(string $url): TestResponse
    {
        $response = test()->withHeaders([...SettingsFixtures::inertia(), 'Accept-Language' => 'en'])->get($url);
        test()->flushHeaders();

        return $response;
    }

    /**
     * A form as the page posts it: a refusal comes back as a 303 with its words in the session.
     *
     * @param  array<string, mixed>  $body
     * @return TestResponse<Response>
     */
    public static function form(string $method, string $url, array $body = []): TestResponse
    {
        $response = test()->withHeaders(SettingsFixtures::inertia('http://localhost/console/videos'))
            ->json($method, $url, $body, ['Accept' => 'text/html', Idempotency::HEADER => (string) Str::uuid()]);
        test()->flushHeaders();

        return $response;
    }

    /**
     * A multipart form with one file, answered as JSON.
     *
     * @return TestResponse<Response>
     */
    public static function file(string $url, string $field, string $bytes, ?string $version, string $name = 'any.bin'): TestResponse
    {
        return test()->post($url, array_filter([$field => UploadedFile::fake()->createWithContent($name, $bytes), 'version' => $version]),
            ['Accept' => 'application/json', 'Accept-Language' => 'en']);
    }

    /** @return array{promises: array<string, bool>, wording_version: string, public_allowed: bool, version: string} what "send" posts */
    public static function promises(HealthVideo $video, bool $isPublicAllowed = false): array
    {
        return ['promises' => array_fill_keys(VideoPromises::KEYS, true), 'wording_version' => VideoPromises::VERSION,
            'public_allowed' => $isPublicAllowed, 'version' => VideoFixtures::version($video)];
    }

    /**
     * @param  array<string, mixed>  $over
     * @return array<string, mixed> what an approval posts
     */
    public static function approval(HealthVideo $video, array $over = []): array
    {
        return ['decision' => 'approved', 'checks' => array_fill_keys(ReviewChecks::KEYS, true), 'note' => null, 'person_shown' => false,
            'version' => VideoFixtures::version($video), ...$over];
    }

    /** Puts a real object behind both versions. @return array{standard: string, low_data: string} the ids of the files */
    public static function realVersions(HealthVideo $video): array
    {
        $ids = [];
        foreach (['standard' => 's', 'low_data' => 'l'] as $kind => $byte) {
            $ids[$kind] = app(FileStore::class)->storeGenerated(ObjectPath::healthVideoRendition($video->id, $kind), str_repeat($byte, 100), HealthVideo::STREAM_MIME)->id;
        }
        self::unguarded('health_video_renditions', function () use ($video, $ids): void {
            foreach ($ids as $kind => $id) {
                DB::table('health_video_renditions')->where('video_id', $video->id)->where('kind', $kind)->update(['file_id' => $id]);
            }
        });

        return $ids;
    }

    /** Writes behind the guards of one table: a state no Action could make on its own. */
    public static function unguarded(string $table, callable $write): void
    {
        // PostgreSQL alters no table that still has a question open for the commit.
        self::commitChecks();
        DB::statement("ALTER TABLE {$table} DISABLE TRIGGER USER");
        $write();
        DB::statement("ALTER TABLE {$table} ENABLE TRIGGER USER");
    }

    /** @return list<string> the actions of the audit rows of this record, oldest first */
    public static function audits(string $subjectId): array
    {
        return array_values(DB::table('audit_logs')->where('subject_id', $subjectId)->orderBy('occurred_at')->orderBy('id')->pluck('action')->all());
    }

    /** The guards that ask at the commit, which a test never reaches. */
    public static function commitChecks(): void
    {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
    }
}
