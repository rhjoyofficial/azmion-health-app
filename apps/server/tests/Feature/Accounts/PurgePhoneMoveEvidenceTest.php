<?php

declare(strict_types=1);

use App\Core\Files\Bucket;
use App\Core\Files\Models\StoredFile;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Accounts\Jobs\PurgePhoneMoveEvidenceJob;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\PhoneChangeEvidence;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AccessFixtures;
use Tests\Support\ContentFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MoveFixtures;
use Tests\Support\PeopleFixtures;

// The end of the ID photos of a lost-number request (plan-WP-08 decision 37, NFR-10), and of the completed moves of erased
// accounts (decision 33). Real storage: the object itself must be gone.

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->days = app(SettingsService::class)->int('accounts.phone_move_evidence_days');
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

function purgeRun(): void
{
    app()->call([new PurgePhoneMoveEvidenceJob, 'handle']);
}

/** Is the object of this evidence still in the bucket? */
function purgeObjectExists(StoredFile $file): bool
{
    $base = config('filesystems.disks.'.config('core.files.disks.vault'));

    return Storage::build(['bucket' => Bucket::Vault->s3Name(), 'throw' => false] + (is_array($base) ? $base : []))->exists($file->object_key);
}

/** A closed request with its photo. @return array{0: PhoneChangeRequest, 1: PhoneChangeEvidence, 2: StoredFile, 3: User} */
function purgeClosed(string $status = 'rejected'): array
{
    [$user] = PeopleFixtures::patient();
    $request = MoveFixtures::request($user);
    if ($status === 'completed') {
        $request->forceFill(['status' => 'verified', 'checked_by' => AccessFixtures::staff(['OPS'], 'Ops One')->id] + MoveFixtures::facts())->save();
        $request->forceFill(['approved_by' => AccessFixtures::staff(['OPS'], 'Ops Two')->id, 'completed_at' => test()->clock->now()]);
    }
    $request->forceFill(['status' => $status, 'new_phone_enc' => null])->save();
    $evidence = PhoneChangeEvidence::query()->where('request_id', $request->id)->sole();

    return [$request, $evidence, StoredFile::query()->findOrFail($evidence->file_id), $user];
}

it('deletes the photo of a closed request when its days are over, not a minute before, with one log row', function (string $status): void {
    [$request, $evidence, $file] = purgeClosed($status);
    $this->clock->advance("{$this->days} days")->advance('-1 minute');
    purgeRun();
    expect(PhoneChangeEvidence::query()->count())->toBe(1)
        ->and(purgeObjectExists($file))->toBeTrue();

    $this->clock->advance('1 minute');
    purgeRun();

    $log = DB::table('deletion_logs')->sole();
    expect(PhoneChangeEvidence::query()->count())->toBe(0)
        ->and(purgeObjectExists($file))->toBeFalse()
        ->and($file->refresh()->isDeleted())->toBeTrue()
        ->and($request->refresh()->status)->toBe($status)
        ->and([$log->data_type, $log->record_id, $log->method, $log->trigger, $log->rule_key, $log->rule_value, $log->files_deleted, $log->person_id])
        ->toBe(['phone_change_evidence', $evidence->id, 'deleted', 'retention', 'accounts.phone_move_evidence_days', (string) $this->days, 1, null]);
})->with(['rejected', 'completed']);

it('deletes a photo that matched no account the same number of days after it was sent', function (): void {
    [$user] = PeopleFixtures::patient();
    MoveFixtures::submit('api', MoveFixtures::ticket(FlowsFixtures::phone()), MoveFixtures::form($user, ['old_phone' => FlowsFixtures::phone()]))->assertStatus(202);
    $file = StoredFile::query()->sole();
    $this->clock->advance("{$this->days} days")->advance('-1 minute');
    purgeRun();
    expect(PhoneChangeEvidence::query()->count())->toBe(1);

    $this->clock->advance('1 minute');
    purgeRun();

    expect(PhoneChangeEvidence::query()->count())->toBe(0)
        ->and(purgeObjectExists($file))->toBeFalse()
        ->and(DB::table('deletion_logs')->count())->toBe(1);
});

it('keeps the photo of a request that is still open, however old', function (string $status): void {
    [$user] = PeopleFixtures::patient();
    MoveFixtures::request($user)->forceFill(['status' => $status] + MoveFixtures::facts())->save();
    $this->clock->advance(($this->days + 1).' days');

    purgeRun();

    expect(PhoneChangeEvidence::query()->count())->toBe(1)
        ->and(DB::table('deletion_logs')->count())->toBe(0);
})->with(['pending', 'verified']);

it('keeps the photo about a person under a legal hold, and deletes it once the hold is released', function (): void {
    [, , $file, $user] = purgeClosed();
    $hold = LegalHold::factory()->create(['person_id' => DB::table('persons')->where('user_id', $user->id)->value('id')]);
    $this->clock->advance(($this->days + 1).' days');
    purgeRun();
    expect(PhoneChangeEvidence::query()->count())->toBe(1)
        ->and(purgeObjectExists($file))->toBeTrue()
        ->and(DB::table('deletion_logs')->count())->toBe(0);

    $hold->forceFill(['released_at' => $this->clock->now(), 'release_reason' => 'The case is closed', 'released_by' => AccessFixtures::staff(['ADM'], 'Admin One')->id])->save();
    purgeRun();

    expect(PhoneChangeEvidence::query()->count())->toBe(0);
});

it('writes one run id on every row of a run, and a second run finds nothing', function (): void {
    purgeClosed();
    purgeClosed('completed');
    $this->clock->advance(($this->days + 1).' days');

    purgeRun();
    purgeRun();

    $runs = DB::table('deletion_logs')->pluck('job_run_id');
    expect($runs)->toHaveCount(2)
        ->and($runs->unique())->toHaveCount(1);
});

it('reports a photo the storage cannot delete, keeps its row, and still deletes the others', function (): void {
    [, $broken, $brokenFile] = purgeClosed();
    [, $fine] = purgeClosed();
    Exceptions::fake();
    // The storage breaks at this one file, inside FileStore::delete().
    DB::listen(function (QueryExecuted $query) use ($brokenFile): void {
        if (str_starts_with($query->sql, 'update "files"') && in_array($brokenFile->id, $query->bindings, true)) {
            throw new RuntimeException('the storage is down');
        }
    });
    $this->clock->advance(($this->days + 1).' days');

    purgeRun();

    expect(PhoneChangeEvidence::query()->pluck('id')->all())->toBe([$broken->id])
        ->and(DB::table('deletion_logs')->pluck('record_id')->all())->toBe([$fine->id])
        ->and(StoredFile::query()->findOrFail($brokenFile->id)->isDeleted())->toBeFalse();
    Exceptions::assertReported(fn (RuntimeException $failed): bool => $failed->getMessage() === 'the storage is down');
});

it('deletes the completed moves of an erased account when the reuse block of the number has ended, no others', function (): void {
    $block = app(SettingsService::class)->int('accounts.number_reuse_block_days');
    $make = fn (User $user, string $status): PhoneChangeRequest => PhoneChangeRequest::factory()->create([
        'user_id' => $user->id, 'status' => $status, 'completed_at' => $status === 'completed' ? $this->clock->now() : null,
    ]);
    [$erased] = PeopleFixtures::patient();
    [$living] = PeopleFixtures::patient('Karima Khatun');
    $gone = $make($erased, 'completed');
    $rejected = $make($erased, 'rejected');
    $kept = $make($living, 'completed');
    DB::table('users')->where('id', $erased->id)->update(['status' => 'erased', 'phone_enc' => null, 'phone_hash' => null, 'email' => null, 'pin_hash' => null, 'erased_at' => $this->clock->now()]);

    $this->clock->advance("{$block} days")->advance('-1 minute');
    purgeRun();
    expect(PhoneChangeRequest::query()->count())->toBe(3);
    $this->clock->advance('1 minute');
    purgeRun();

    $log = DB::table('deletion_logs')->sole();
    expect(PhoneChangeRequest::query()->pluck('id')->all())->toEqualCanonicalizing([$rejected->id, $kept->id])
        ->and([$log->data_type, $log->record_id, $log->rule_key, $log->rule_value, $log->files_deleted])
        ->toBe(['phone_change_requests', $gone->id, 'accounts.number_reuse_block_days', (string) $block, 0]);
});

it('runs once a day in Dhaka time, never twice at once', function (): void {
    $event = collect(app(Schedule::class)->events())->first(fn (Event $event): bool => $event->description === PurgePhoneMoveEvidenceJob::class);

    expect($event)->not->toBeNull()
        ->and($event?->expression)->toBe('45 3 * * *')
        ->and($event?->timezone)->toBe('Asia/Dhaka')
        ->and($event?->withoutOverlapping)->toBeTrue();
});
