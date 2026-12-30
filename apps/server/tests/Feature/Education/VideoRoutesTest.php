<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Core\Http\Middleware\SignedPlayAddress;
use App\Modules\Education\EducationServiceProvider;
use App\Modules\Education\Support\VideoKeys;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;

/*
 * The routes of "making a video" as data (plan-WP-23 "Routes"): who may call each one, its limiter and its middleware, in the
 * order they run. A route that is missing here, or has another guard, is red.
 */

const VIDEO_CONSOLE = ['web', 'auth', 'device-session', 'surface:console', 'idle', 'auth-page', 'can:education.videos.manage_own'];

const VIDEO_ADMIN = ['web', 'auth', 'device-session', 'surface:admin', 'idle', 'auth-page'];

/** Method and address => what stands after VIDEO_CONSOLE. */
const VIDEO_CONSOLE_ROUTES = [
    'GET console/videos' => ['throttle:api'],
    'GET console/videos/{video}' => ['throttle:api'],
    'POST console/videos' => ['throttle:api', Idempotency::class],
    'PATCH console/videos/{video}' => ['throttle:api'],
    'DELETE console/videos/{video}' => ['throttle:api'],
    'POST console/videos/{video}/upload' => ['throttle:upload'],
    'GET console/videos/{video}/upload' => ['throttle:api'],
    'DELETE console/videos/{video}/upload' => ['throttle:api'],
    'PUT console/videos/{video}/upload/{number}' => ['throttle:video_upload'],
    'POST console/videos/{video}/upload/complete' => ['throttle:api'],
    'POST console/videos/{video}/another-film' => ['throttle:api'],
    'POST console/videos/{video}/cover' => ['throttle:upload'],
    'POST console/videos/{video}/captions' => ['throttle:upload'],
    'DELETE console/videos/{video}/cover' => ['throttle:api'],
    'DELETE console/videos/{video}/captions' => ['throttle:api'],
    'PUT console/videos/{video}/public-allowed' => ['throttle:api'],
    'GET console/videos/{video}/public-allowed' => ['throttle:api'],
    'POST console/videos/{video}/play' => ['throttle:video_play'],
    'POST console/videos/{video}/submit' => ['throttle:api', Idempotency::class],
    'POST console/videos/{video}/take-back' => ['throttle:api'],
    'POST console/videos/{video}/withdraw' => ['throttle:api'],
    'GET console/media/videos/{file}' => [SignedPlayAddress::class, 'throttle:video_play'],
    'GET console/media/video-captions/{video}' => ['throttle:video_play'],
    'GET console/media/video-covers/{video}/{width}' => ['throttle:media'],
];

/** Both keys: the medical lead holds the first one for the safety text only (spec/03 M16, note "ML A*"), and never the second. */
const VIDEO_TOPIC_KEYS = ['can:education.topics.manage', 'can:admin.web_pages.edit'];

/** Method and address => what stands after VIDEO_ADMIN. */
const VIDEO_ADMIN_ROUTES = [
    'GET admin/videos' => ['can:education.reports.read', 'throttle:api'],
    'GET admin/videos/{video}' => ['can:education.reports.read', 'throttle:api'],
    'GET admin/videos/{video}/history' => ['can:education.reports.read', 'throttle:api'],
    'POST admin/videos' => ['can:education.company_videos.upload', 'throttle:api', Idempotency::class],
    'PATCH admin/videos/{video}' => ['can:education.company_videos.upload', 'throttle:api'],
    'DELETE admin/videos/{video}' => ['can:education.company_videos.upload', 'throttle:api'],
    'POST admin/videos/{video}/upload' => ['can:education.company_videos.upload', 'throttle:upload'],
    'GET admin/videos/{video}/upload' => ['can:education.company_videos.upload', 'throttle:api'],
    'DELETE admin/videos/{video}/upload' => ['can:education.company_videos.upload', 'throttle:api'],
    'PUT admin/videos/{video}/upload/{number}' => ['can:education.company_videos.upload', 'throttle:video_upload'],
    'POST admin/videos/{video}/upload/complete' => ['can:education.company_videos.upload', 'throttle:api'],
    'POST admin/videos/{video}/another-film' => ['can:education.company_videos.upload', 'throttle:api'],
    'POST admin/videos/{video}/cover' => ['can:education.company_videos.upload', 'throttle:upload'],
    'POST admin/videos/{video}/captions' => ['can:education.company_videos.upload', 'throttle:upload'],
    'DELETE admin/videos/{video}/cover' => ['can:education.company_videos.upload', 'throttle:api'],
    'DELETE admin/videos/{video}/captions' => ['can:education.company_videos.upload', 'throttle:api'],
    'PUT admin/videos/{video}/public' => ['can:admin.web_pages.edit', 'throttle:api'],
    'GET admin/videos/reports' => ['can:education.reports.read', 'throttle:api'],
    'POST admin/videos/{video}/reports/answer' => ['can:education.videos.moderate', 'throttle:api', Idempotency::class],
    'POST admin/videos/{video}/play' => ['can_any:education.company_videos.upload,education.doctor_videos.decide', 'throttle:video_play'],
    'POST admin/videos/{video}/run/try-again' => ['can:education.videos.moderate', 'throttle:api'],
    'POST admin/videos/{video}/run/give-up' => ['can:education.videos.moderate', 'throttle:api'],
    'GET admin/videos/review' => ['can:education.doctor_videos.decide', 'throttle:api'],
    'POST admin/videos/{video}/review' => ['can:education.doctor_videos.decide', 'throttle:api', Idempotency::class],
    'POST admin/videos/{video}/unpublish' => ['can:education.videos.moderate', 'throttle:api'],
    'POST admin/videos/{video}/person-shown' => ['can:education.videos.moderate', 'throttle:api'],
    'POST admin/videos/{video}/publish-again' => ['can:education.videos.moderate', 'throttle:api'],
    'GET admin/videos/topics' => [...VIDEO_TOPIC_KEYS, 'throttle:api'],
    'POST admin/videos/topics' => [...VIDEO_TOPIC_KEYS, 'throttle:api'],
    'PATCH admin/videos/topics/{topic}' => [...VIDEO_TOPIC_KEYS, 'throttle:api'],
    'GET admin/media/videos/{file}' => ['can_any:education.company_videos.upload,education.doctor_videos.decide', SignedPlayAddress::class, 'throttle:video_play'],
    'GET admin/media/video-captions/{video}' => ['can_any:education.company_videos.upload,education.doctor_videos.decide', 'throttle:video_play'],
    'GET admin/media/video-covers/{video}/{width}' => ['can:education.reports.read', 'throttle:media'],
];

const VIDEO_APP = ['web', 'auth', 'device-session', 'surface:app', 'idle', 'consent-current', 'auth-page', 'can:education.videos.watch'];

/** Method and address => what stands after VIDEO_APP. */
const VIDEO_APP_ROUTES = [
    'GET app/videos' => ['throttle:api'],
    'GET app/videos/{video}' => ['throttle:api'],
    'POST app/videos/{video}/play' => ['throttle:video_play'],
    'POST app/videos/{video}/complete' => ['throttle:api'],
    'POST app/videos/{video}/reports' => ['can:education.videos.report', 'throttle:video_reports', Idempotency::class],
    'GET app/media/videos/{file}' => [SignedPlayAddress::class, 'throttle:video_play'],
    'GET app/media/video-captions/{video}' => ['throttle:video_play'],
    'GET app/media/video-covers/{video}/{width}' => ['throttle:media'],
];

const VIDEO_API = ['api', 'auth:sanctum', 'token-fresh', CheckForAnyAbility::class.':app:patient', 'consent-current', 'auth-page', 'can:education.videos.watch'];

/** Method and address => what stands after VIDEO_API. */
const VIDEO_API_ROUTES = [
    'GET api/v1/videos' => ['throttle:api'],
    'GET api/v1/videos/topics' => ['throttle:api'],
    'GET api/v1/videos/{video}' => ['throttle:api'],
    'GET api/v1/videos/{video}/stream' => ['throttle:video_play'],
    'POST api/v1/videos/{video}/events' => ['throttle:api'],
    'POST api/v1/videos/{video}/reports' => ['can:education.videos.report', 'throttle:video_reports', Idempotency::class],
    'GET api/v1/media/videos/{file}' => [SignedPlayAddress::class, 'throttle:video_play'],
    'GET api/v1/media/video-captions/{video}' => ['throttle:video_play'],
    'GET api/v1/media/video-covers/{video}/{width}' => ['throttle:media'],
];

/** @return array<string, RoutingRoute> the app, console, admin and patient routes of the health videos, by method and address */
function videoRoutes(): array
{
    $found = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (preg_match('#^(console|admin|app|api/v1)/(videos|media/video)#', $route->uri()) === 1) {
            $found[implode('|', array_diff($route->methods(), ['HEAD'])).' '.$route->uri()] = $route;
        }
    }
    ksort($found);

    return $found;
}

it('has exactly these routes, each with its key, its limiter and its middleware in this order', function (): void {
    $want = [
        ...array_map(fn (array $own): array => [...VIDEO_CONSOLE, ...$own], VIDEO_CONSOLE_ROUTES),
        ...array_map(fn (array $own): array => [...VIDEO_ADMIN, ...$own], VIDEO_ADMIN_ROUTES),
        ...array_map(fn (array $own): array => [...VIDEO_APP, ...$own], VIDEO_APP_ROUTES),
        ...array_map(fn (array $own): array => [...VIDEO_API, ...$own], VIDEO_API_ROUTES),
    ];
    ksort($want);

    expect(array_map(fn (RoutingRoute $route): array => $route->gatherMiddleware(), videoRoutes()))->toBe($want);
});

it('takes ids only where an address holds one, and names every route after its surface', function (): void {
    foreach (videoRoutes() as $address => $route) {
        foreach ($route->parameterNames() as $name) {
            $good = ['number' => '12', 'width' => '480'][$name] ?? '0194b3a0-0000-7000-8000-0000000000aa';
            $rule = '/^'.($route->wheres[$name] ?? '.*').'$/';
            expect(preg_match($rule, $good))->toBe(1, "{$address} {$name}")
                ->and(preg_match($rule, '..'))->toBe(0, "{$address} {$name}")
                ->and(preg_match($rule, '12345678901'))->toBe(0, "{$address} {$name}");
        }
        $surface = strtok($route->uri(), '/');
        expect($route->getName())->toStartWith("{$surface}.")
            // The API has no pages: its answers never lead to a sign-in of one.
            ->and($route->defaults['surface'] ?? null)->toBe($surface === 'api' ? null : $surface);
    }
});

it('asks no route for a key that is not one of the module', function (): void {
    $keys = (new ReflectionClass(VideoKeys::class))->getConstants();
    foreach (videoRoutes() as $address => $route) {
        $asked = preg_grep('/^can(_any)?:/', $route->gatherMiddleware());
        expect($asked)->not->toBeEmpty($address);
        foreach ($asked as $middleware) {
            foreach (explode(',', explode(':', $middleware)[1]) as $key) {
                expect($keys)->toContain($key);
            }
        }
    }
});

it('is the only provider of these addresses', function (): void {
    foreach (videoRoutes() as $address => $route) {
        expect($route->getControllerClass())->toStartWith((new ReflectionClass(EducationServiceProvider::class))->getNamespaceName(), $address);
    }
});
