<?php

declare(strict_types=1);

/*
 * Puts the test clip into the database of a served local app, as one public Bangla video (plan-WP-10 decision 24b), and prints
 * its address: 3 minutes of a moving pattern with a running clock and a tone, large enough that a player must ask for many
 * pieces. For the video journey and the try on a real phone. Run it in the container, after `php artisan sample:seed`:
 *   php tests/site/test-clip.php
 * It refuses to run unless APP_ENV is local. `sample:reset` takes the video away again, as every sample row.
 */

use App\Core\Files\FileStore;
use App\Core\Files\ObjectPath;
use App\Core\Ids\SystemActor;
use App\Core\Time\Clock;
use App\Modules\Education\Models\HealthVideo;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (config('app.env') !== 'local') {
    fwrite(STDERR, "REFUSED: the test clip is for a local app only.\n");
    exit(1);
}

// The handler of the app prints an error and ends with 0: the journey must see that no clip was made.
set_exception_handler(function (Throwable $error): never {
    fwrite(STDERR, $error->getMessage()."\n");
    exit(1);
});

const TEST_CLIP_TITLE = 'নমুনা: পরীক্ষার ভিডিও, ঘড়ি চলে';
const TEST_CLIP_SECONDS = 180;

$id = DB::table('health_videos')->where('title', TEST_CLIP_TITLE)->value('id');
if (! is_string($id)) {
    $id = (string) Str::uuid();
    DB::transaction(function () use ($id): void {
        $files = app(FileStore::class);
        $store = function (ObjectPath $path, string $kind) use ($files): array {
            $bytes = file_get_contents(__DIR__."/../Fixtures/videos/test-clip-{$kind}.mp4");
            if (! is_string($bytes)) {
                throw new RuntimeException('The test clip is missing: run scripts/make-sample-videos.ps1.');
            }

            return [$files->storeGenerated($path, $bytes, HealthVideo::STREAM_MIME, createdBy: SystemActor::ID)->id, intdiv(strlen($bytes) * 8, TEST_CLIP_SECONDS * 1000)];
        };

        DB::table('health_videos')->insert([
            'id' => $id, 'publisher_type' => 'company', 'uploaded_by' => SystemActor::ID, 'language' => 'bn',
            'topic_id' => DB::table('health_video_topics')->where('is_active', true)->orderBy('key')->value('id'),
            'title' => TEST_CLIP_TITLE, 'description' => 'পরীক্ষার ছবি: রঙিন নকশা আর একটি চলন্ত ঘড়ি। শুধু একটি সুর শোনা যায়, কোনো কথা নেই।',
            'source_file_id' => $store(ObjectPath::healthVideoSource($id), 'low_data')[0],
            'duration_seconds' => TEST_CLIP_SECONDS, 'status' => 'draft', 'is_sample' => true, 'has_speech' => false,
        ]);
        foreach (['standard' => 720, 'low_data' => 360] as $kind => $height) {
            [$fileId, $kbps] = $store(ObjectPath::healthVideoRendition($id, $kind), $kind);
            DB::table('health_video_renditions')->insert([
                'video_id' => $id, 'kind' => $kind, 'status' => 'ready', 'height' => $height, 'bitrate_kbps' => $kbps, 'file_id' => $fileId,
            ]);
        }
        DB::table('health_videos')->where('id', $id)->update(['status' => 'processing']);
        DB::table('health_videos')->where('id', $id)->update(['status' => 'published', 'published_at' => app(Clock::class)->now()]);
        DB::table('health_videos')->where('id', $id)->update(['is_public' => true]);
    });
}

echo "/bn/videos/{$id}\n";
