<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Booking\Actions\Booking\GiveBookingConsent;
use App\Modules\Booking\Actions\Queue\TakePatientBack;
use App\Modules\Booking\Jobs\TickInstantQueueJob;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Actions\Numbers\SumUpNumbers;
use App\Modules\Calls\Actions\Room\EndCall;
use App\Modules\Calls\Models\CallInvite;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallQualityStat;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\BookingFixtures;
use Tests\Support\CallPagesContract;
use Tests\Support\CallScene;
use Tests\Support\DutyFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\QueueFixtures;
use Tests\Support\RosterFixtures;

uses(RefreshDatabase::class);

/*
 * What stands beside the call of "a doctor now" (plan-WP-16 with plan-WP-12b): there is no slot, the doctor comes with their yes and may
 * lose the patient to the next one. The lines, the papers and the numbers follow the doctor of the moment; the office sees both.
 */

beforeEach(function (): void {
    Queue::fake([TickInstantQueueJob::class]);
    $this->scene = CallScene::fromTheLine();
    $this->side = "/app/people/{$this->scene->person->id}/consults/{$this->scene->consultId}/call";
    $this->desk = "/console/consults/{$this->scene->consultId}/call";
});

/** @param  array<string, mixed>|null  $body  null: a question */
function beside16_line(User $user, string $url, ?array $body = null): TestResponse
{
    app()->forgetScopedInstances();
    OfficeFixtures::signIn($user, str_starts_with($url, '/console') ? Surface::Console : Surface::PatientWeb);

    return $body === null ? test()->flushHeaders()->getJson($url) : test()->flushHeaders()->postJson($url, $body);
}

/** The supervisor puts the patient back into the line. */
function beside16_back(CallScene $scene): void
{
    app(TakePatientBack::class)->intoTheLine(DutyFixtures::leader($scene->shift), QueueFixtures::entry(Booking::query()->findOrFail($scene->bookingId))->id, DutyFixtures::REASON);
}

/** They go back into the line, and the next doctor takes them. */
function beside16_next(CallScene $scene, bool $isBack = false): User
{
    $next = RosterFixtures::doctor(['DUT'], 'Karim Uddin');
    DB::table('duty_shift_members')->insert([
        'duty_shift_id' => $scene->shift->id, 'doctor_id' => $next->id, 'role' => 'duty_doctor', 'availability' => 'available', 'created_at' => now(), 'updated_at' => now(),
    ]);
    if (! $isBack) {
        beside16_back($scene);
    }
    $scene->clock->advance('5 seconds');
    QueueFixtures::tick();
    QueueFixtures::taken(Booking::query()->findOrFail($scene->bookingId), $next);

    return RosterFixtures::login($next);
}

it('opens the lines with the yes of the doctor, and closes them for a doctor whose patient went on', function (): void {
    beside16_line($this->scene->patient, "{$this->side}/messages", ['body' => 'I have a fever'])->assertCreated();
    expect(array_column(beside16_line($this->scene->doctorLogin, "{$this->desk}/messages")->assertOk()->json('messages'), 'body'))->toBe(['I have a fever']);
    beside16_line($this->scene->doctorLogin, "{$this->desk}/messages", ['body' => 'Since when?'])->assertCreated();
    $next = beside16_next($this->scene);

    beside16_line($this->scene->doctorLogin, "{$this->desk}/messages")->assertNotFound();
    beside16_line($this->scene->doctorLogin, "{$this->desk}/messages", ['body' => 'Are you there?'])->assertNotFound();
    beside16_line($this->scene->doctorLogin, "{$this->desk}/papers")->assertNotFound();
    // The patient agreed to a doctor of the line: whoever takes them reads what stands there.
    expect(array_column(beside16_line($next, "{$this->desk}/messages")->assertOk()->json('messages'), 'body'))->toBe(['I have a fever', 'Since when?']);
});

it('tells everybody in the call but the doctor that another one has taken over, and since when', function (): void {
    $over = fn (User $user, string $url): mixed => beside16_line($user, $url)->assertOk()->json('takenOver');
    $guest = PeopleFixtures::patient('Uncle Kamal')[0];
    CallInvite::factory()->create(['consult_id' => $this->scene->consultId, 'invited_user_id' => $guest->id, 'accepted_at' => $this->scene->clock->now(), 'terms_version' => 1, 'invited_by' => $this->scene->patient->id]);
    $listener = BookingFixtures::caregiver($this->scene->person, ['consults']);
    $theirs = "/app/calls/{$this->scene->consultId}/call/messages";
    expect($over($this->scene->patient, "{$this->side}/messages"))->toBeNull()->and($over($guest, $theirs))->toBeNull();

    // Back in the line there is nobody who could see it.
    beside16_back($this->scene);
    expect($over($this->scene->patient, "{$this->side}/messages"))->toBeNull()->and($over($guest, $theirs))->toBeNull();

    $next = beside16_next($this->scene, isBack: true);
    $at = $this->scene->consultRow()->doctor_changed_at?->toIso8601ZuluString();
    $seen = beside16_line($this->scene->patient, "{$this->side}/messages")->assertOk();
    expect($at)->not->toBeNull()->and($seen->json('takenOver'))->toBe(['name' => 'Dr. Karim Uddin', 'at' => $at])
        ->and(CallPagesContract::mismatches('CallMessages', $seen->json()))->toBe([])
        ->and($over($next, "{$this->desk}/messages"))->toBeNull()
        ->and($over($guest, $theirs))->toBe($seen->json('takenOver'))
        ->and($over($listener, "{$this->side}/messages"))->toBe($seen->json('takenOver'));
});

it('tells a guest nothing of a change of doctors from before their own yes', function (): void {
    beside16_next($this->scene);
    $this->scene->clock->advance('1 minute');
    $guest = PeopleFixtures::patient('Uncle Kamal')[0];
    CallInvite::factory()->create(['consult_id' => $this->scene->consultId, 'invited_user_id' => $guest->id, 'accepted_at' => $this->scene->clock->now(), 'terms_version' => 1, 'invited_by' => $this->scene->patient->id]);

    expect(beside16_line($guest, "/app/calls/{$this->scene->consultId}/call/messages")->assertOk()->json('takenOver'))->toBeNull();
});

it('says nothing of the next doctor of a passed booking before the patient has said yes to them', function (): void {
    $scene = CallScene::booked();
    $url = "/app/people/{$scene->person->id}/consults/{$scene->consultId}/call/messages";
    $scene->passTo(RosterFixtures::doctor(['DUT'], 'Nasrin Jahan'));
    // WP-19 passes a booking on and will write this moment; the rule is the same for both ways.
    DB::table('consults')->where('id', $scene->consultId)->update(['doctor_changed_at' => $scene->clock->now()]);
    expect(beside16_line($scene->patient, $url)->assertOk()->json('takenOver'))->toBeNull();

    app(GiveBookingConsent::class)->handle($scene->patient, $scene->person->id, $scene->bookingId, 1, 'en');
    expect(beside16_line($scene->patient, $url)->assertOk()->json('takenOver.name'))->toBe('Dr. Nasrin Jahan');
});

it('has no lines to write while no doctor has said yes', function (): void {
    $waiting = CallScene::fromTheLine(taken: false);
    $url = "/app/people/{$waiting->person->id}/consults/{$waiting->consultId}/call/messages";

    beside16_line($waiting->patient, $url, ['body' => 'Hello?'])->assertStatus(409);
    expect(beside16_line($waiting->patient, $url)->assertOk()->json('isOpen'))->toBeFalse();
});

it('shows the office the call on its day, and which doctor the patient left', function (): void {
    $this->scene->enter($this->scene->doctorLogin);
    $this->scene->run(15);
    beside16_next($this->scene);
    $office = OfficeFixtures::office();
    OfficeFixtures::signIn($office);
    $props = fn (string $url): array => json_decode((string) json_encode(OfficeFixtures::visit($url)->assertOk()->viewData('page')), true)['props'];
    $row = $props('/admin/consults')['consults']['data'][0];
    $page = $props("/admin/consults/{$this->scene->consultId}/call");
    $people = $page['rooms'][0]['people'];
    $came = QueueFixtures::entry($this->scene->bookingRow())->assigned_at?->toIso8601ZuluString();

    expect([$row['number'], $row['doctorName']])->toBe([$this->scene->bookingRow()->number, 'Dr. Karim Uddin'])
        ->and($came)->not->toBeNull()->and([$row['startsAt'], $page['startsAt']])->toBe([$came, $came])
        ->and($props('/admin/consults?filter[day]=2027-01-20')['consults']['data'])->toBe([])
        ->and($people)->toHaveCount(1)
        ->and([$people[0]['role'], $people[0]['isReplaced'], $people[0]['leftAt'] !== null])->toBe(['doctor', true, true]);
});

it('keeps the call on its day while the patient is back in the line, without a beginning, and pages over both kinds', function (): void {
    $booked = CallScene::booked();
    beside16_back($this->scene);
    OfficeFixtures::signIn(OfficeFixtures::office());
    $list = fn (string $url): array => json_decode((string) json_encode(OfficeFixtures::visit($url)->assertOk()->viewData('page')), true)['props']['consults'];
    $all = $list('/admin/consults')['data'];
    $first = $list('/admin/consults?limit=1');
    $second = $list('/admin/consults?limit=1&cursor='.$first['meta']['next_cursor']);

    expect(array_column($all, 'number'))->toEqualCanonicalizing([$this->scene->bookingRow()->number, $booked->bookingRow()->number])
        ->and(array_column($all, 'startsAt', 'number')[$this->scene->bookingRow()->number])->toBeNull()
        ->and(array_column([...$first['data'], ...$second['data']], 'number'))->toBe(array_column($all, 'number'))
        ->and($second['meta']['has_more'])->toBeFalse();
});

it('leaves the minutes of a doctor the patient left out of the sum of the call', function (): void {
    // Long enough that the end needs no answer.
    $this->scene->talking(400);
    $minute = $this->scene->clock->now()->utc()->startOfMinute();
    $before = CallParticipant::factory()->create([
        'call_session_id' => $this->scene->session()->id, 'user_id' => RosterFixtures::login(RosterFixtures::doctor(['DUT'], 'Karim Uddin'))->id, 'role' => 'doctor',
        'joined_at' => $minute, 'removed_at' => $minute, 'removed_reason' => CallParticipant::OTHER_DOCTOR,
    ]);
    CallQualityStat::factory()->create(['call_participant_id' => $before->id, 'consult_id' => $this->scene->consultId, 'minute' => $minute, 'bitrate_kbps' => 20, 'packet_loss_pm' => 900, 'quality' => 'lost', 'video_on' => false]);
    CallQualityStat::factory()->create(['call_participant_id' => $this->scene->place($this->scene->patient)->id, 'consult_id' => $this->scene->consultId, 'minute' => $minute, 'bitrate_kbps' => 600, 'packet_loss_pm' => 5, 'quality' => 'good', 'video_on' => true]);
    app()->forgetScopedInstances();
    app(EndCall::class)->byDoctor($this->scene->consultId, $this->scene->doctorLogin);
    app()->forgetScopedInstances();
    app(SumUpNumbers::class)->handle($this->scene->consultId);

    expect($this->scene->consultRow()->quality_summary)->toMatchArray(['minutes' => 1, 'kbps' => 600, 'quality' => 'good', 'sound_only_seconds' => 0]);
});
