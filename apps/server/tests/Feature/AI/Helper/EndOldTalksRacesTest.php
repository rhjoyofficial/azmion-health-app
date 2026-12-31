<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\PermissionLookup;
use App\Models\User;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountPermissions;
use App\Modules\Accounts\Support\DataRequests;
use App\Modules\AI\Actions\Helper\OpenTalk;
use App\Modules\AI\Actions\Helper\SendHelperMessage;
use App\Modules\AI\Jobs\EndOldTalksJob;
use App\Modules\Support\Actions\Complaints\FileComplaint;
use App\Modules\Support\Models\Complaint;
use Database\Factories\Support\ComplaintFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\HelperScene;
use Tests\Support\RacePair;

/*
 * The night that lets an old talk go, against whoever begins to need it in the same second (plan-WP-21 decision 24): a legal hold on the person or
 * on the writer, a complaint of the writer that is filed, one that is opened again. The night waits for them, and then it leaves the talk.
 */

beforeEach(function (): void {
    $this->pair = new RacePair;
    // Roles are not what is raced, and this database holds none that are committed (Wp16RaceTest).
    app()->bind(PermissionLookup::class, fn (): PermissionLookup => new class implements PermissionLookup
    {
        public function permissionsFor(User $user): array
        {
            return [AccountPermissions::ACTING_FOR];
        }
    });
    [$this->scene, $this->writer, $this->talkId] = $this->pair->committed(function (): array {
        $scene = HelperScene::forARace();
        $writer = BookingFixtures::caregiver($scene->person, ['act_for']);
        app()->forgetScopedInstances();
        $talkId = app(OpenTalk::class)->handle($writer, $scene->person->id)->id;
        app(SendHelperMessage::class)->handle($writer, $talkId, (string) Str::uuid7(), 'Which dose would be right?');
        HelperScene::grownOld($talkId, '400 days');

        return [$scene, $writer, $talkId];
    });
    $this->night = function (): int {
        app()->forgetScopedInstances();
        $job = new EndOldTalksJob;
        app()->call($job->handle(...));

        return $job->gone;
    };
    $this->isThere = fn (): bool => $this->pair->on(fn (): bool => DB::table('ai_chat_messages')->where('session_id', $this->talkId)->exists());
});

afterEach(function (): void {
    $this->pair->down();
    $this->pair->committed(fn () => DB::table('ai_usage_days')->delete());
});

it('waits for a legal hold that is being placed, and leaves the talk', function (string $level, string $on): void {
    $personId = $on === 'writer' ? $this->pair->on(fn (): string => Person::query()->where('user_id', $this->writer->id)->sole()->id) : $this->scene->person->id;
    $answer = $this->pair->raceThenAgain($level, function () use ($personId): void {
        app(DataRequests::class)->lockPerson($personId);
        LegalHold::factory()->create(['person_id' => $personId, 'placed_by' => $this->scene->user->id]);
    }, $this->night);

    expect([$answer['waited'], $answer['error'], $answer['value']])->toBe([true, null, 0])->and(($this->isThere)())->toBeTrue();
})->with(RacePair::LEVELS)->with(['person', 'writer']);

it('waits for a complaint that is being filed, and leaves the talk', function (string $level): void {
    $answer = $this->pair->raceThenAgain($level, fn () => app(FileComplaint::class)->handle(User::query()->findOrFail($this->writer->id), 'other', 'The helper said something wrong.', false, null), $this->night);

    expect([$answer['waited'], $answer['error'], $answer['value']])->toBe([true, null, 0])->and(($this->isThere)())->toBeTrue();
})->with(RacePair::LEVELS);

it('waits for a complaint that is opened again, and leaves the talk', function (string $level): void {
    $id = $this->pair->committed(fn (): string => tap(Complaint::factory()->create(['person_id' => null, 'raised_by' => $this->writer->id]), function (Complaint $one): void {
        $staff = User::factory()->kind('staff')->create()->id;
        $one->update(['status' => 'resolved', 'resolution_enc' => 'Explained.', 'resolved_at' => now()]);
        ComplaintFactory::line($one, 'open', 'resolved', $staff, ['answer'], 'Explained.');
    })->id);
    $answer = $this->pair->raceThenAgain($level, function () use ($id): void {
        Complaint::query()->whereKey($id)->update(['status' => 'investigating', 'reopened_count' => 1, 'resolved_at' => null]);
        ComplaintFactory::line(Complaint::query()->findOrFail($id), 'resolved', 'investigating', $this->writer->id, [], 'It is not solved.');
    }, $this->night);

    expect([$answer['waited'], $answer['error'], $answer['value']])->toBe([true, null, 0])->and(($this->isThere)())->toBeTrue();
})->with(RacePair::LEVELS);

it('takes the two people always in the same order, whoever wrote about whom', function (): void {
    $taken = $this->pair->on(function (): array {
        $taken = [];
        DB::listen(function ($query) use (&$taken): void {
            if (str_starts_with($query->sql, 'UPDATE persons')) {
                $taken[] = $query->bindings[0];
            }
        });
        ($this->night)();

        return $taken;
    });
    $sorted = $taken;
    sort($sorted);

    expect($taken)->toHaveCount(2)->toBe($sorted);
});
