<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Actions\Caregivers\EndCaregiverLink;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PrivacyRule;
use App\Modules\Calls\Actions\Recording\SettleRecording;
use App\Modules\Calls\Actions\Room\EndCall;
use App\Modules\Calls\Jobs\BringBackupInJob;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Models\RecordingTrack;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BookingFixtures;
use Tests\Support\CallScene;
use Tests\Support\ClearTracks;
use Tests\Support\ContentFixtures;
use Tests\Support\FakeRecorder;
use Tests\Support\NoticeFixtures;

uses(RefreshDatabase::class);

/* "Your recording is ready" (plan-WP-16, "Notices"): to whoever may watch it, once, and it leads to the recording. */

beforeEach(function (): void {
    $this->scene = CallScene::booked();
    FakeRecorder::bind($this->scene->server);
    $this->consult = Consult::query()->findOrFail($this->scene->consultId);
    $this->person = Person::query()->findOrFail($this->consult->person_id);
    $this->told = fn (User $user): int => DB::table('notifications')->where('user_id', $user->id)->where('template_key', 'recording.ready')->count();
    $this->over = function (int $pieces = PHP_INT_MAX): void {
        // Long enough for a consult: a shorter one waits for the two to come back, and nothing is settled.
        $this->scene->talking(330);
        app()->forgetScopedInstances();
        app(EndCall::class)->byDoctor($this->scene->consultId, $this->scene->doctorLogin);
        $this->scene->look();
        RecordingTrack::query()->orderBy('id')->limit($pieces)->get()->each(fn (RecordingTrack $one) => ClearTracks::arrive($one, $one->kind === 'audio' ? ClearTracks::sound(900_000) : null));
        $this->scene->clock->advance('1 minute');
        app()->forgetScopedInstances();
        BringBackupInJob::dispatchSync();
    };
});
afterEach(fn () => ContentFixtures::removeObjects());

/** The notice as it stands on the page of this login, in whichever language they read. @return array<string, mixed> */
function notice16_shown(User $user): array
{
    app()->forgetScopedInstances();

    return collect(NoticeFixtures::page($user)['list']['data'])->sole(fn (array $row): bool => in_array($row['title'], ['কলের রেকর্ড তৈরি', 'The recording of your call is ready'], true));
}

it('tells the patient and a caregiver with the right, once, and nobody else', function (): void {
    $may = BookingFixtures::caregiver($this->person, ['consults', 'recordings']);
    $mayNot = BookingFixtures::caregiver($this->person, ['consults']);
    $hiddenFrom = BookingFixtures::caregiver($this->person, ['consults', 'recordings']);
    PrivacyRule::factory()->create(['person_id' => $this->person->id, 'item_type' => 'consult', 'item_id' => $this->consult->id, 'hidden_from_user_id' => $hiddenFrom->id]);
    ($this->over)();
    expect(array_map($this->told, [$this->scene->patient, $may, $mayNot, $hiddenFrom, $this->scene->doctorLogin]))->toBe([1, 1, 0, 0, 0]);

    app()->forgetScopedInstances();
    app(SettleRecording::class)->handle($this->consult->id);
    expect(($this->told)($this->scene->patient))->toBe(1);
});

it('says nothing while a piece is still missing', function (): void {
    ($this->over)(1);

    expect(($this->told)($this->scene->patient))->toBe(0);
});

it('leads to the recording as long as the reader has the right, and shows the title alone afterwards', function (): void {
    $son = BookingFixtures::caregiver($this->person, ['consults', 'recordings']);
    ($this->over)();
    $address = "/app/people/{$this->person->id}/consults/{$this->consult->id}/recording";
    expect(notice16_shown($this->scene->patient)['href'])->toBe($address)
        ->and(notice16_shown($son)['href'])->toBe($address);

    app()->forgetScopedInstances();
    app(EndCaregiverLink::class)->handle($this->scene->patient, (string) DB::table('caregiver_links')->where('caregiver_user_id', $son->id)->value('id'));
    expect(notice16_shown($son))->toMatchArray(['body' => null, 'href' => null])
        ->and(notice16_shown($this->scene->patient)['href'])->toBe($address);
});
