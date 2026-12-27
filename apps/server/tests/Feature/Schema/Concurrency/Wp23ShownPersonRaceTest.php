<?php

declare(strict_types=1);

use App\Core\Http\ETag;
use App\Models\User;
use App\Modules\Education\Actions\Staff\MarkShownPerson;
use App\Modules\Education\Jobs\RemoveShownFilmsJob;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Support\FilmRemoval;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CommittedChild;

/*
 * Staff mark a video (plan-WP-23 decision 31) at the moment the clean-up of unused videos takes its files (decision 26), on two real
 * connections with committed rows, in both orders. The clean-up job itself comes with WP-23b: here stands its core, FilmRemoval, with
 * the question the job asks under the lock. Who may mark is VideoPolicyTest; the door is open here.
 */

beforeEach(function (): void {
    Queue::fake();
    Gate::before(fn (): bool => true);
    $this->folder = sys_get_temp_dir().'/wp23-shown-'.bin2hex(random_bytes(6));
    $this->marker = CommittedChild::marker();
    $this->ids = CommittedChild::run($this->folder, fn (): array => DB::transaction(fn (): array => [
        'video' => HealthVideo::factory()->at('unpublished')->create()->id,
        'staff' => User::factory()->kind('staff')->create()->id,
        'doctors' => DB::table('doctors')->pluck('id')->all(),
    ]));
    $this->default = DB::getDefaultConnection();
    foreach (['wp23_mark', 'wp23_clean'] as $name) {
        config(["database.connections.{$name}" => config("database.connections.{$this->default}")]);
        DB::purge($name);
        DB::connection($name)->statement("SET lock_timeout = '300ms'");
    }
    $this->version = ETag::of('health_videos', $this->ids['video'], 'wp23_mark');

    $this->on = function (string $connection, Closure $work): mixed {
        DB::setDefaultConnection($connection);
        try {
            return $work();
        } finally {
            DB::setDefaultConnection($this->default);
        }
    };
    $this->mark = fn (): mixed => ($this->on)('wp23_mark', fn () => app(MarkShownPerson::class)
        ->handle(User::query()->findOrFail($this->ids['staff']), $this->ids['video'], 'A patient is in the picture.', $this->version));
    // As the job of the unused videos asks it: a marked video is not its business.
    $this->clean = fn (): bool => ($this->on)('wp23_clean', fn (): bool => app(FilmRemoval::class)
        ->remove($this->ids['video'], 'unused', fn (HealthVideo $video): bool => $video->person_shown_at === null && $video->status === 'unpublished'));
    $this->row = fn (): object => DB::connection('wp23_mark')->table('health_videos')->where('id', $this->ids['video'])->first();
    $this->removals = fn (): int => DB::connection('wp23_mark')->table('audit_logs')->where('subject_id', $this->ids['video'])->where('action', 'video.files_removed')->count();
});

afterEach(function (): void {
    foreach (['wp23_mark', 'wp23_clean'] as $name) {
        DB::connection($name)->rollBack(0);
    }
    // The public id is random, so the marker does not find it.
    CommittedChild::rawChange('DELETE FROM health_video_renditions WHERE video_id = ?', [$this->ids['video']]);
    CommittedChild::rawChange('DELETE FROM health_videos WHERE id = ?', [$this->ids['video']]);
    foreach ($this->ids['doctors'] as $id) {
        CommittedChild::rawChange('DELETE FROM doctors WHERE id = ?', [$id]);
    }
    CommittedChild::cleanUp($this->marker, $this->folder);
    DB::purge('wp23_mark');
    DB::purge('wp23_clean');
});

it('lets the mark wait for the clean-up, and marks the video then, with the page as it was', function (): void {
    DB::connection('wp23_clean')->beginTransaction();
    expect(($this->clean)())->toBeTrue()
        ->and($this->mark)->toThrow(QueryException::class, 'lock timeout');
    DB::connection('wp23_clean')->commit();

    ($this->mark)();

    $row = ($this->row)();
    expect($row->person_shown_at)->not->toBeNull()
        ->and($row->files_removed_at)->not->toBeNull()
        ->and($row->status)->toBe('unpublished')
        ->and(($this->removals)())->toBe(1);
});

it('lets the clean-up wait for the mark, and leaves the film to the job of the marked ones', function (): void {
    DB::connection('wp23_mark')->beginTransaction();
    ($this->mark)();
    expect($this->clean)->toThrow(QueryException::class, 'lock timeout');
    DB::connection('wp23_mark')->commit();

    expect(($this->clean)())->toBeFalse()
        ->and(($this->row)()->files_removed_at)->toBeNull();

    ($this->on)('wp23_clean', fn () => app()->call([new RemoveShownFilmsJob, 'handle']));
    expect(($this->row)()->person_shown_at)->not->toBeNull()
        ->and(($this->row)()->files_removed_at)->not->toBeNull()
        ->and(($this->removals)())->toBe(1);
});
