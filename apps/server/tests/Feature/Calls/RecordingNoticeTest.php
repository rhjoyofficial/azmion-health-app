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
        $this->scene->talking(60);
        app()->forgetScopedInstances();
        app(EndCall::class)->byDoctor($this->scene->consultId, $this->scene->doctorLogin);
        $this->scene->look();
        RecordingTrack::query()->orderBy('id')->limit($pieces)->get()->each(fn (RecordingTrack $one) => ClearTracks::arrive($one));
        $this->scene->clock->advance('1 minute');
        app()->forgetScopedInstances();
        BringBackupInJob::dispatchSync();
    };
});
afterEach(fn () => ContentFixtures::removeObjects());

it('tells the patient and a caregiver with the right, once, and nobody else', function (): void {
    $may = BookingFixtures::caregiver($this->person, ['consults', 'recordings']);
    $mayNot = BookingFixtures::caregiver($this->person, ['consults']);
    $hiddenFrom = BookingFixtures::caregiver($this->person, ['consults', 'recordings']);
    PrivacyRule::factory()->create(['person_id' => $this->person->id, 'item_type' => 'consult', 'item_id' => $this->consult->id, 'hidden_from_user_id' => $hiddenFrom->id]);
    ($this->over)();
    expect(($this->told)($this->scene->patient))->toBe(1)->and(($this->told)($may))->toBe(1)->and(($this->told)($mayNot))->toBe(0)->and(($this->told)($hiddenFrom))->toBe(0)
        ->and(($this->told)($this->scene->doctorLogin))->toBe(0);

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
    expect(NoticeFixtures::shown($this->scene->patient, 'recording.ready')['href'])->toBe($address)
        ->and(NoticeFixtures::shown($son, 'recording.ready')['href'])->toBe($address);

    app()->forgetScopedInstances();
    app(EndCaregiverLink::class)->handle($this->scene->patient, (string) DB::table('caregiver_links')->where('caregiver_user_id', $son->id)->value('id'));
    expect(NoticeFixtures::shown($son, 'recording.ready'))->toMatchArray(['body' => null, 'href' => null])
        ->and(NoticeFixtures::shown($this->scene->patient, 'recording.ready')['href'])->toBe($address);
});
