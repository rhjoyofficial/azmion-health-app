<?php

declare(strict_types=1);

use App\Core\Files\Models\StoredFile;
use App\Models\User;
use App\Modules\Doctors\Http\Middleware\OneUploadAtATime;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Support\DoctorProblem;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Tests\Support\ApplyFixtures;

/*
 * One upload at a time for a person (W11-A2). Checking a made PDF can hold a web worker for seconds, and the limit per
 * hour says nothing about uploads at the same moment. The upload that "runs" here is the middleware itself with the
 * second one inside it, so no test knows the name of the lock. Runs against the test buckets.
 */

beforeEach(function (): void {
    ApplyFixtures::boot();
});

afterEach(fn () => ApplyFixtures::forgetObjects());

/** An upload of $user that runs while $meanwhile happens. It has no session, so it is never the session of the second one. */
function wp11a2_running(User $user, Closure $meanwhile): void
{
    $request = Request::create('/console/credentials', 'POST');
    $request->setUserResolver(fn (): User => $user);
    app(OneUploadAtATime::class)->handle($request, function () use ($meanwhile): Response {
        $meanwhile();

        return new Response;
    }, 'files');
}

/** True when an upload of this person may start now. */
function wp11a2_free(User $user): bool
{
    try {
        wp11a2_running($user, fn () => null);
    } catch (DoctorProblem $problem) {
        expect([$problem->problem, $problem->status])->toBe(['upload_running', 409]);

        return false;
    }

    return true;
}

dataset('uploads', [
    'the photo of an application' => ['draft', '/console/application/photo', fn (): array => ['photo' => ApplyFixtures::upload(ApplyFixtures::picture())], 'photo'],
    'a document of an application' => ['draft', '/console/application/credentials', fn (): array => ['type' => 'degree_certificate', 'files' => [ApplyFixtures::upload(ApplyFixtures::pdf())]], 'files'],
    'a document after the approval' => ['approved', '/console/credentials', fn (): array => ['type' => 'degree_certificate', 'files' => [ApplyFixtures::upload(ApplyFixtures::pdf())]], 'files'],
    'a change of the profile' => ['approved', '/console/profile/change', fn (): array => ['photo' => ApplyFixtures::upload(ApplyFixtures::picture())], 'photo'],
]);

it('refuses a second upload while one runs, says so on the field, keeps nothing, and takes it afterwards', function (string $status, string $url, Closure $data, string $field): void {
    $doctor = $status === 'draft' ? ApplyFixtures::applicant() : ApplyFixtures::doctor();
    ApplyFixtures::signIn($doctor);
    $before = StoredFile::query()->count();

    wp11a2_running($doctor->user, function () use ($url, $data, $field, $before): void {
        ApplyFixtures::send('POST', $url, $data())->assertStatus(303);
        expect(ApplyFixtures::errors())->toBe([$field => ApplyFixtures::words('upload_running')])
            ->and(ApplyFixtures::words('upload_running'))->not->toBe('doctors.problem.upload_running')
            ->and(StoredFile::query()->count())->toBe($before);

        $this->postJson($url, $data())->assertStatus(409)->assertJsonPath('code', 'upload_running');
        expect(StoredFile::query()->count())->toBe($before);
    });

    ApplyFixtures::send('POST', $url, $data())->assertStatus(303);
    expect(ApplyFixtures::errors())->toBe([])->and(StoredFile::query()->count())->toBeGreaterThan($before);
})->with('uploads');

it('does not hold up another doctor, nor the pages and the other forms of the same one', function (): void {
    $doctor = ApplyFixtures::applicant();
    ApplyFixtures::signIn($doctor);

    wp11a2_running($doctor->user, fn () => ApplyFixtures::props('/console/application', 'console/application/form'));
    $before = StoredFile::query()->count();
    wp11a2_running(ApplyFixtures::applicant()->user, function () use ($before): void {
        ApplyFixtures::send('POST', '/console/application/photo', ['photo' => ApplyFixtures::upload(ApplyFixtures::picture())])->assertStatus(303);
        expect(ApplyFixtures::errors())->toBe([])->and(StoredFile::query()->count())->toBe($before + 2);
    });
});

it('is free again after a refused file, a refused form and an error', function (): void {
    $doctor = ApplyFixtures::applicant();
    ApplyFixtures::signIn($doctor);

    foreach ([['files' => [ApplyFixtures::upload(ApplyFixtures::heic())]], []] as $data) {
        ApplyFixtures::send('POST', '/console/application/credentials', ['type' => 'degree_certificate', ...$data])->assertStatus(303);
        expect(ApplyFixtures::errors())->not->toBe([])->and(wp11a2_free($doctor->user))->toBeTrue();
    }

    expect(fn () => wp11a2_running($doctor->user, fn () => throw new RuntimeException('the store is away')))->toThrow(RuntimeException::class, 'the store is away');
    expect(wp11a2_free($doctor->user))->toBeTrue();
});

it('ends by itself when a worker died, and a late first one never frees the second', function (): void {
    $user = Doctor::factory()->create()->user;
    $runs = fn (): Fiber => new Fiber(fn () => wp11a2_running($user, fn () => Fiber::suspend()));
    [$first, $second] = [$runs(), $runs()];

    $first->start();
    $this->travel(OneUploadAtATime::SECONDS - 1)->seconds();
    expect(wp11a2_free($user))->toBeFalse();

    $this->travel(2)->seconds();
    $second->start();
    $first->resume();
    expect($first->isTerminated())->toBeTrue()->and(wp11a2_free($user))->toBeFalse();

    $second->resume();
    expect(wp11a2_free($user))->toBeTrue();
});

it('stands on every upload address of the doctors module, behind the right to use it', function (): void {
    $uploads = collect(Route::getRoutes()->getRoutes())->filter(fn (RoutingRoute $route): bool => str_starts_with($route->getActionName(), 'App\\Modules\\Doctors\\')
        && in_array('throttle:upload', $route->gatherMiddleware(), true));

    expect($uploads->map(fn (RoutingRoute $route): string => $route->uri())->sort()->values()->all())
        ->toBe(['console/application/credentials', 'console/application/photo', 'console/credentials', 'console/profile/change']);
    foreach ($uploads as $route) {
        $stack = array_values($route->gatherMiddleware());
        expect(end($stack))->toStartWith(OneUploadAtATime::class.':');
    }
});
