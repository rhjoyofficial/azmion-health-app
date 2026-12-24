<?php

declare(strict_types=1);

use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Policies\HealthVideoPolicy;
use App\Modules\Education\Support\VideoKeys;
use App\Modules\Education\Support\VideoRows;
use App\Modules\Foundation\Models\UserRole;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\VideoFixtures;

/*
 * Who may do what with which video (plan-WP-23 "Routes" and "Threat model"): a doctor with the own ones, staff by their key, a
 * content editor only with the company's. A video somebody may not have is not there: 404, never 403.
 */

beforeEach(function (): void {
    VideoFixtures::boot();
    $this->doctor = VideoFixtures::doctor();
    $this->own = VideoFixtures::login($this->doctor);
    $this->video = VideoFixtures::video($this->doctor, 'in_review');
    $this->company = VideoFixtures::company('published');
    $this->rows = app(VideoRows::class);
});

afterEach(function (): void {
    File::deleteDirectory(config()->string('core.films.folder'));
});

/** @return list<string> what this person may do with this video */
function videoPolicyMay(User $user, HealthVideo $video): array
{
    return array_values(array_filter(HealthVideoPolicy::ABILITIES, fn (string $ability): bool => $user->can($ability, $video)));
}

it('gives the doctor of the video the own one and nothing of others', function (): void {
    $other = VideoFixtures::video(VideoFixtures::doctor(), 'ready');

    expect(videoPolicyMay($this->own, $this->video))->toBe(['viewOwn', 'changeOwn'])
        ->and(videoPolicyMay($this->own, $other))->toBe([])
        ->and(videoPolicyMay($this->own, $this->company))->toBe([]);
});

it('lets a suspended doctor look and take off, but not change or send', function (): void {
    DB::table('doctors')->where('id', $this->doctor->id)->update(['status' => 'suspended', 'is_bookable' => false]);

    expect(videoPolicyMay($this->own, $this->video))->toBe(['viewOwn'])
        ->and(VideoFixtures::refusal(fn () => $this->rows->assertMayPublish($this->own)))->toBe('doctor_suspended');
});

it('knows no videos of a doctor who has left, or was never approved', function (string $status): void {
    DB::statement('ALTER TABLE doctors DISABLE TRIGGER USER');
    DB::table('doctors')->where('id', $this->doctor->id)->update(['status' => $status, 'is_bookable' => false]);
    DB::statement('ALTER TABLE doctors ENABLE TRIGGER USER');

    expect(videoPolicyMay($this->own, $this->video))->toBe([])
        ->and(fn () => $this->rows->doctorId($this->own))->toThrow(ModelNotFoundException::class);
})->with(['left', 'applied']);

it('gives each member of staff what the role has', function (string $role, array $doctors, array $companys): void {
    $user = AccessFixtures::staff([$role]);

    expect(videoPolicyMay($user, $this->video))->toBe($doctors)
        ->and(videoPolicyMay($user, $this->company))->toBe($companys);
})->with([
    'the medical lead' => ['ML', ['view', 'moderate', 'decide', 'watch'], ['view', 'changeCompany', 'moderate', 'watch']],
    'an admin' => ['ADM', ['view', 'moderate', 'decide', 'watch'], ['view', 'changeCompany', 'moderate', 'watch']],
    'a content editor' => ['CE', ['view'], ['view', 'changeCompany', 'moderate', 'watch']],
    'operations' => ['OPS', [], []],
]);

it('gives nothing to a doctor who holds a staff role on the same login', function (): void {
    UserRole::factory()->code('ML')->create(['user_id' => $this->own->id]);

    expect(array_intersect(videoPolicyMay($this->own->refresh(), $this->video), ['view', 'moderate', 'decide']))->toBe([]);
});

it('finds a video for whoever may have it, and is not there for everybody else', function (): void {
    $lead = AccessFixtures::staff(['ML']);

    expect($this->rows->find($this->own, $this->video->id, 'viewOwn')->id)->toBe($this->video->id)
        ->and($this->rows->find($lead, strtoupper($this->video->id), 'decide')->id)->toBe($this->video->id);
    foreach ([
        [$this->own, $this->company->id, 'viewOwn'], [$lead, $this->video->id, 'viewOwn'], [$lead, $this->company->id, 'decide'],
        [FactorsFixtures::user(['PAT']), $this->video->id, 'viewOwn'], [$lead, (string) Str::uuid(), 'view'], [$lead, 'no-id', 'view'],
    ] as [$user, $id, $ability]) {
        expect(fn () => $this->rows->find($user, $id, $ability))->toThrow(ModelNotFoundException::class);
    }
});

it('takes the row for a change: not there before stale, stale before anything else', function (): void {
    $version = VideoFixtures::version($this->video);
    $locked = DB::transaction(fn (): HealthVideo => $this->rows->lock($this->own, $this->video->id, 'changeOwn', $version));
    expect($locked->id)->toBe($this->video->id);

    DB::table('health_videos')->where('id', $this->company->id)->update(['title' => 'Other words']);
    $editor = AccessFixtures::staff(['CE']);
    expect(fn () => DB::transaction(fn () => $this->rows->lock($editor, $this->company->id, 'changeCompany', $version)))->toThrow(StaleWrite::class)
        ->and(fn () => DB::transaction(fn () => $this->rows->lock($editor, $this->company->id, 'changeCompany', null)))->toThrow(StaleWrite::class)
        ->and(fn () => DB::transaction(fn () => $this->rows->lock($editor, $this->video->id, 'changeCompany', 'old')))->toThrow(ModelNotFoundException::class);

    // A button that carries no version (take back, withdraw) still waits for a change in flight and reads what it left.
    expect(DB::transaction(fn (): HealthVideo => $this->rows->lockWithoutVersion($editor, $this->company->id, 'moderate'))->title)->toBe('Other words');
});

it('uses keys that stand in the catalogue', function (): void {
    $keys = (new ReflectionClass(VideoKeys::class))->getConstants();

    expect($keys)->not->toBe([])
        ->and(DB::table('permissions')->whereIn('key', $keys)->count())->toBe(count($keys));
});
