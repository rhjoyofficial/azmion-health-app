<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Booking\Actions\Queue\TakePatientBack;
use App\Modules\Booking\Jobs\TickInstantQueueJob;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Actions\GiveConsultDoctor;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\CallScene;
use Tests\Support\ContentFixtures;
use Tests\Support\DutyFixtures as Duty;
use Tests\Support\OfficeFixtures;
use Tests\Support\QueueFixtures as Q;
use Tests\Support\RosterFixtures;
use Tests\Support\UploadPictures;

uses(RefreshDatabase::class);

/*
 * Another doctor takes over the consult (decision of 30 Dec 2026): the next one sees what the patient has sent, the first one nothing of it
 * from that moment, and the access log says who saw what.
 */

const TAKEN16_LINE = 'My chest hurts since Monday';

const TAKEN16_ANSWER = 'Please send me the old ECG';

beforeEach(function (): void {
    $this->withoutVite();
    Queue::fake([TickInstantQueueJob::class]);
    $this->scene = CallScene::fromTheLine();
    $this->side = "/app/people/{$this->scene->person->id}/consults/{$this->scene->consultId}/call";
    $this->desk = "/console/consults/{$this->scene->consultId}/call";
    $this->next = RosterFixtures::doctor(['DUT'], 'Karim Uddin');
});

afterEach(fn () => ContentFixtures::removeObjects());

/** @param  array<string, mixed>|null  $body  null: only read */
function taken16(User $user, string $url, ?array $body = null): TestResponse
{
    app()->forgetScopedInstances();
    OfficeFixtures::signIn($user, str_contains($url, '/console/') ? Surface::Console : Surface::PatientWeb);
    test()->flushHeaders();

    return $body === null ? test()->getJson($url) : test()->post($url, $body, ['Accept' => 'application/json']);
}

/** The next doctor has the patient without a step between: the booking first, and the consult follows it. */
function taken16_directly(CallScene $scene, Doctor $next): void
{
    DB::transaction(function () use ($scene, $next): void {
        DB::table('bookings')->where('id', $scene->bookingId)->update(['doctor_id' => $next->id]);
        app(GiveConsultDoctor::class)->handle($scene->bookingId, $next->id, $scene->shift->id, 'first');
    });
}

function taken16_back(CallScene $scene): void
{
    app(TakePatientBack::class)->intoTheLine(Duty::leader($scene->shift), Q::entry(Booking::query()->findOrFail($scene->bookingId))->id, Duty::REASON);
}

/** @return array{0: string, 1: string} the links to the paper the first doctor and the patient got */
function taken16_talk(): array
{
    $test = test();
    taken16($test->scene->patient, "{$test->side}/messages", ['body' => TAKEN16_LINE])->assertCreated();
    taken16($test->scene->doctorLogin, "{$test->desk}/messages", ['body' => TAKEN16_ANSWER])->assertCreated();
    taken16($test->scene->patient, "{$test->side}/papers", ['file' => UploadPictures::upload(UploadPictures::plainJpeg(900, 1200), 'ecg.jpg')])->assertCreated();
    $links = [taken16($test->scene->doctorLogin, "{$test->desk}/papers")->json('papers.0.url'), taken16($test->scene->patient, "{$test->side}/papers")->json('papers.0.url')];
    taken16($test->scene->doctorLogin, $links[0])->assertOk();

    return $links;
}

it('shows the first doctor nothing any more from the moment the patient leaves them, also not by an old link', function (string $how): void {
    $links = taken16_talk();
    $first = $this->scene->doctorLogin;
    $before = OfficeFixtures::reads($first);
    $isShut = function () use ($links, $first, $before): void {
        foreach (['', '/state', '/messages', '/papers'] as $page) {
            taken16($first, $this->desk.$page)->assertNotFound();
        }
        taken16($first, $links[0])->assertNotFound();
        // The link of the patient's page: a login of a doctor does not even come to that door.
        taken16($first, $links[1])->assertForbidden();
        taken16($first, "{$this->desk}/messages", ['body' => 'Still here'])->assertNotFound();
        taken16($first, "{$this->desk}/papers", ['file' => UploadPictures::upload(UploadPictures::plainJpeg(900, 1200), 'x.jpg')])->assertNotFound();
        // Nothing was shown, so nothing new was read.
        expect(OfficeFixtures::reads($first))->toBe($before);
    };

    if ($how === 'directly') {
        taken16_directly($this->scene, $this->next);
    } else {
        taken16_back($this->scene);
        $isShut();
        DB::table('duty_shift_members')->insert([
            'duty_shift_id' => $this->scene->shift->id, 'doctor_id' => $this->next->id, 'role' => 'duty_doctor', 'availability' => 'available', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->scene->clock->advance('5 seconds');
        Q::tick();
        Q::taken(Booking::query()->findOrFail($this->scene->bookingId), $this->next);
    }
    $isShut();
})->with(['over the line', 'directly']);

it('shows the next doctor what was sent before, and the log says which doctor saw what', function (): void {
    taken16_talk();
    taken16_directly($this->scene, $this->next);
    $login = RosterFixtures::login($this->next);
    $lines = taken16($login, "{$this->desk}/messages")->assertOk()->json('messages');
    $link = taken16($login, "{$this->desk}/papers")->assertOk()->json('papers.0.url');
    $this->scene->clock->advance('1 second');
    taken16($login, $link)->assertOk();

    // What the first doctor wrote stays, with their own name; so the patient sees it too.
    expect(array_column($lines, 'body'))->toBe([TAKEN16_LINE, TAKEN16_ANSWER])
        ->and($lines[1])->name->toContain('Farhana Haque')->isDoctor->toBeTrue()->isMe->toBeFalse()
        ->and(taken16($this->scene->patient, "{$this->side}/messages")->json('messages.1.name'))->toContain('Farhana Haque')
        ->and(OfficeFixtures::reads($login))->toHaveCount(2)
        ->and(OfficeFixtures::reads($login))->toEqual(OfficeFixtures::reads($this->scene->doctorLogin));
});

it('remembers since when another doctor has the patient, and only then', function (): void {
    $since = fn (): ?string => DB::table('consults')->where('id', $this->scene->consultId)->value('doctor_changed_at');
    expect($since())->toBeNull();

    $this->scene->enter($this->scene->doctorLogin);
    taken16_directly($this->scene, $this->scene->doctor);
    expect($since())->toBeNull();

    $this->scene->clock->advance('1 minute');
    taken16_directly($this->scene, $this->next);
    expect($this->scene->consultRow()->doctor_changed_at?->equalTo($this->scene->clock->now()))->toBeTrue();
});

it('counts the time from the next doctor and not from the way back into the line', function (): void {
    taken16_back($this->scene);
    $back = $this->scene->consultRow()->doctor_changed_at;
    $this->scene->clock->advance('2 minutes');
    taken16_directly($this->scene, $this->next);

    expect($back)->not->toBeNull()->and($this->scene->consultRow()->doctor_changed_at?->equalTo($this->scene->clock->now()))->toBeTrue();
});
