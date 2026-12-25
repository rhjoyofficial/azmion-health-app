<?php

declare(strict_types=1);

use App\Core\Directory\DoctorIdentityCheck;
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

    expect(videoPolicyMay($this->own, $this->video))->toBe(['viewOwn', 'watchOwn', 'changeOwn'])
        ->and(videoPolicyMay($this->own, $other))->toBe([])
        ->and(videoPolicyMay($this->own, $this->company))->toBe([]);
});

it('lets a suspended doctor look and take off, but not change or send', function (): void {
    DB::table('doctors')->where('id', $this->doctor->id)->update(['status' => 'suspended', 'is_bookable' => false]);

    expect(videoPolicyMay($this->own, $this->video))->toBe(['viewOwn', 'watchOwn'])
        ->and(VideoFixtures::refusal(fn () => $this->rows->assertMayPublish($this->own)))->toBe('doctor_suspended');
});

it('knows no videos of a doctor who has left, or was never approved', function (string $status): void {
    DB::statement('ALTER TABLE doctors DISABLE TRIGGER USER');
    DB::table('doctors')->where('id', $this->doctor->id)->update(['status' => $status, 'is_bookable' => false, 'submitted_at' => now()]);
    DB::statement('ALTER TABLE doctors ENABLE TRIGGER USER');

    expect(videoPolicyMay($this->own, $this->video))->toBe([])
        ->and(fn () => $this->rows->doctorId($this->own))->toThrow(ModelNotFoundException::class);
})->with(['left', 'applied']);

it('gives each member of staff what the role has', function (string $role, array $doctors, array $companys): void {
    $user = AccessFixtures::staff([$role]);

    expect(videoPolicyMay($user, $this->video))->toBe($doctors)
        ->and(videoPolicyMay($user, $this->company))->toBe($companys);
})->with([
    // The history of a doctor's video names who judged: only who decides reads it, and never the doctor (decision 32).
    'the medical lead' => ['ML', ['view', 'readContent', 'readHistory', 'seeCover', 'moderate', 'decide', 'watch'], ['view', 'readContent', 'readHistory', 'seeCover', 'changeCompany', 'moderate', 'watch']],
    'an admin' => ['ADM', ['view', 'readContent', 'readHistory', 'seeCover', 'moderate', 'decide', 'watch'], ['view', 'readContent', 'readHistory', 'seeCover', 'changeCompany', 'moderate', 'watch']],
    'a content editor' => ['CE', ['view', 'readContent'], ['view', 'readContent', 'readHistory', 'seeCover', 'changeCompany', 'moderate', 'watch']],
    'operations' => ['OPS', [], []],
]);

/** The stand-in says that this login is, or is not, the doctor. */
function videoPolicyIsTheDoctor(bool $isSelf): void
{
    app()->instance(DoctorIdentityCheck::class, new class($isSelf) implements DoctorIdentityCheck
    {
        public function __construct(private readonly bool $isSelf) {}

        public function isSelf(User $user, string $doctorId): bool
        {
            return $this->isSelf;
        }
    });
}

it('opens what is in a video of a doctor to staff only when it was sent', function (string $state, bool $isSent, bool $isPublished): void {
    videoPolicyIsTheDoctor(false);
    $video = VideoFixtures::video($this->doctor, $state);
    $lead = AccessFixtures::staff(['ML']);
    $editor = AccessFixtures::staff(['CE']);

    // That it is there, and "try again" and "give up", in every state.
    expect(videoPolicyMay($lead, $video))->toBe($isSent
        ? ['view', 'readContent', 'readHistory', 'seeCover', 'moderate', 'decide', 'watch'] : ['view', 'moderate', 'decide'])
        ->and(videoPolicyMay($editor, $video))->toBe(match (true) {
            $isPublished => ['view', 'readContent', 'seeCover'], $isSent => ['view', 'readContent'], default => ['view'],
        })
        // The list asks the same question in its query.
        ->and(HealthVideo::query()->openToStaff()->whereKey($video->id)->exists())->toBe($isSent)
        ->and($this->own->can('watchOwn', $video))->toBeTrue();
})->with([
    ['draft', false, false], ['processing', false, false], ['failed', false, false], ['ready', false, false],
    ['in_review', true, false], ['rejected', true, false], ['published', true, true], ['unpublished', true, false],
]);

it('closes a video again that the doctor took back', function (): void {
    videoPolicyIsTheDoctor(false);
    $this->video->update(['status' => 'ready']);

    expect(videoPolicyMay(AccessFixtures::staff(['ML']), $this->video))->toBe(['view', 'moderate', 'decide']);
});

it('opens every company video to whoever reads the library', function (string $state): void {
    $video = VideoFixtures::company($state);

    expect(videoPolicyMay(AccessFixtures::staff(['CE']), $video))
        ->toBe(['view', 'readContent', 'readHistory', 'seeCover', 'changeCompany', 'moderate', 'watch'])
        ->and(HealthVideo::query()->openToStaff()->whereKey($video->id)->exists())->toBeTrue();
})->with(['draft', 'processing', 'failed', 'published', 'unpublished']);

it('shows nobody the history of an own video: it names who judged', function (): void {
    videoPolicyIsTheDoctor(true);
    $lead = AccessFixtures::staff(['ML']);

    expect($lead->can('readHistory', $this->video))->toBeFalse()
        ->and($lead->can('readContent', $this->video))->toBeTrue()
        ->and($lead->can('readHistory', $this->company))->toBeTrue();
});

it('meets no doctor who holds a staff role on the same login: the database refuses the role', function (): void {
    schemaRefuses(fn () => UserRole::factory()->code('ML')->create(['user_id' => $this->own->id]), 'role ML needs a staff account');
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
    // TOPICS is a list of two of them.
    $keys = collect((new ReflectionClass(VideoKeys::class))->getConstants())->flatten()->unique()->values()->all();

    expect($keys)->not->toBe([])
        ->and(DB::table('permissions')->whereIn('key', $keys)->count())->toBe(count($keys));
});
