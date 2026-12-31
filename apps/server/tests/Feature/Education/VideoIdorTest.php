<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\VideoFixtures;

/*
 * Every route that carries the id of a video answers 404 for a video the caller may not have, whatever else is wrong with the
 * request: with an empty body too, so no 422 and no 409 tells a stranger that the video exists (plan-WP-23 "Threat model").
 */

beforeEach(fn () => VideoFixtures::boot());

afterEach(fn () => File::deleteDirectory(config()->string('core.films.folder')));

/** @return list<string> "METHOD address" of every route of this surface with a video in its address */
function videoIdorRoutes(string $surface): array
{
    $found = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (preg_match("#^{$surface}/(videos|media/video-(captions|covers))/.*\\{video\\}|^{$surface}/videos/\\{video\\}#", $route->uri()) === 1) {
            $found[] = videoIdorMethod($route).' '.$route->uri();
        }
    }

    return $found;
}

function videoIdorMethod(RoutingRoute $route): string
{
    return array_values(array_diff($route->methods(), ['HEAD']))[0];
}

function videoIdorStatus(string $address, string $id): int
{
    [$method, $uri] = explode(' ', $address);

    return VideoFixtures::send($method, '/'.strtr($uri, ['{video}' => $id, '{number}' => '1', '{width}' => '480']))->getStatusCode();
}

it('answers 404 to a doctor for the video of another doctor, a company video and an id of nothing', function (): void {
    $strange = [VideoFixtures::video(VideoFixtures::doctor(), 'ready')->id, VideoFixtures::company('published')->id, (string) Str::uuid()];
    VideoFixtures::onConsole(VideoFixtures::doctor());
    $routes = videoIdorRoutes('console');

    expect(count($routes))->toBeGreaterThan(15);
    foreach ($routes as $address) {
        foreach ($strange as $id) {
            expect([$address, videoIdorStatus($address, $id)])->toBe([$address, 404]);
        }
    }
});

it('answers 404 or 403 to a content editor for the video of a doctor, on every route that is not reading', function (): void {
    $video = VideoFixtures::video(VideoFixtures::doctor(), 'ready');
    VideoFixtures::onAdmin('CE');
    // Of a video that was not sent there is only the page that says it is there (decision 32).
    $reading = ['GET admin/videos/{video}'];
    // No key at all: the route itself says no, the same for every id.
    $noKey = ['POST admin/videos/{video}/review'];

    foreach (array_diff(videoIdorRoutes('admin'), $reading) as $address) {
        expect([$address, videoIdorStatus($address, $video->id)])->toBe([$address, in_array($address, $noKey, true) ? 403 : 404]);
    }
});

it('answers 404 to the medical lead for an id of nothing on every route', function (): void {
    VideoFixtures::onAdmin('ML');
    // The website is for the content editor: the route itself says no, the same for every id.
    $noKey = ['PUT admin/videos/{video}/public'];
    foreach (videoIdorRoutes('admin') as $address) {
        expect([$address, videoIdorStatus($address, (string) Str::uuid())])->toBe([$address, in_array($address, $noKey, true) ? 403 : 404]);
    }
});

it('gives a piece of a film to nobody but its doctor, also with a good address', function (string $route, bool $isStaff): void {
    $doctor = VideoFixtures::doctor();
    $video = VideoFixtures::video($doctor, 'ready');
    $file = app(FileStore::class)->storeGenerated(ObjectPath::healthVideoRendition($video->id, 'low_data'), str_repeat('x', 100), 'video/mp4');
    DB::statement('ALTER TABLE health_video_renditions DISABLE TRIGGER USER');
    DB::table('health_video_renditions')->where('video_id', $video->id)->where('kind', 'low_data')->update(['file_id' => $file->id]);
    DB::statement('ALTER TABLE health_video_renditions ENABLE TRIGGER USER');
    $address = app(FileStore::class)->playLink(StoredFile::query()->findOrFail($file->id), $route, 60);

    $isStaff ? VideoFixtures::onAdmin('CE') : VideoFixtures::onConsole(VideoFixtures::doctor());
    test()->get($address, ['Range' => 'bytes=0-9'])->assertNotFound();
    // Without the signature nothing is asked at all.
    test()->get(strtok($address, '?'), ['Range' => 'bytes=0-9'])->assertForbidden();
    app(FileStore::class)->delete($file);
})->with([['console.media.videos.play', false], ['admin.media.videos.play', true]]);

it('lets no patient, no guest and nobody of the other surface in', function (): void {
    $video = VideoFixtures::video(VideoFixtures::doctor(), 'ready');
    VideoFixtures::send('GET', "/console/videos/{$video->id}")->assertUnauthorized();

    test()->actingAs($patient = FactorsFixtures::user(['PAT']))->withSession(FlowsFixtures::webSession($patient, Surface::PatientWeb));
    foreach (['/console/videos', '/admin/videos'] as $address) {
        expect(VideoFixtures::send('GET', $address)->getStatusCode())->toBeGreaterThanOrEqual(400);
    }
    expect(HealthVideo::query()->count())->toBe(1);
});

it('answers 404 to a patient for a video that is not shown and an id of nothing, and to a guest nothing at all', function (): void {
    $strange = [VideoFixtures::video(VideoFixtures::doctor(), 'in_review')->id, VideoFixtures::company('unpublished')->id, (string) Str::uuid()];
    $routes = videoIdorRoutes('app');
    VideoFixtures::onApp();

    expect(count($routes))->toBeGreaterThanOrEqual(5);
    foreach ($routes as $address) {
        foreach ($strange as $id) {
            expect(videoIdorStatus($address, $id))->toBe(404, "{$address} {$id}");
        }
    }
    auth()->logout();
    foreach ($routes as $address) {
        expect(videoIdorStatus($address, $strange[1]))->toBe(401, $address);
    }
});
