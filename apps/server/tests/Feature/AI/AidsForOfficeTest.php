<?php

declare(strict_types=1);

use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Admin\Models\RecordingRequest;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplyFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\RightsFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\TalkFixtures;
use Tests\Support\VisitAiFixtures;

/*
 * The medical lead looks at what the AI wrote about one consult: with a written reason, every look in both logs, never
 * for a consult of their own side, and what was said only behind a delivered request for the recording (plan-WP-20 decision 24).
 */

beforeEach(function (): void {
    $this->withoutVite();
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    TalkFixtures::writes(VisitAiFixtures::service());
    [$user, $this->person] = BookingFixtures::signedUp();
    $this->talk = TalkFixtures::on(VisitAiFixtures::visit($user, $this->person->id, ($this->doctor = RosterFixtures::doctor(['DUT'], 'Farhana Haque'))->id));
    $this->talk->piece('doctor');
    $this->talk->over();
    app()->forgetScopedInstances();
    $this->at = "/admin/consults/{$this->talk->consultId}/ai";
});

afterEach(fn () => ApplyFixtures::forgetObjects());

/** @return array<string, mixed> what the lead gets for a good reason */
function aids20_open(string $at): array
{
    app()->forgetScopedInstances();

    return test()->postJson($at, ['reason' => 'A complaint about this consult'])->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json();
}

it('shows nothing before there is a reason, then the drafts, and writes down who looked and why', function (): void {
    OfficeFixtures::signIn(AccessFixtures::staff(['ML']));
    expect(OfficeFixtures::visit($this->at)->assertOk()->getContent())->not->toContain(TalkFixtures::NOTE);
    $this->postJson($this->at, ['reason' => 'too short'])->assertUnprocessable();
    expect(DB::table('access_logs')->where('person_id', $this->person->id)->count())->toBe(0);

    $answer = aids20_open($this->at);

    expect($answer['ai']['mayDecide'])->toBeFalse()->and($answer['ai']['drafts']['soap']['items'][0]['text'])->toBe(TalkFixtures::NOTE)
        ->and(DB::table('access_logs')->where('person_id', $this->person->id)->pluck('basis')->all())->toBe(['staff_permission'])
        ->and(DB::table('audit_logs')->where('action', 'ai.aids_read')->value('reason'))->toBe('A complaint about this consult');
});

it('shows what was said only while a request for the recording is delivered, never for a reason alone', function (): void {
    OfficeFixtures::signIn(AccessFixtures::staff(['ML']));
    $recordingId = DB::table('recordings')->where('consult_id', $this->talk->consultId)->value('id');
    $isShut = function (): void {
        $answer = aids20_open($this->at);
        expect($answer['talk'])->toBeNull()->and(json_encode($answer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))->not->toContain(TalkFixtures::SAID);
    };
    $isShut();
    RecordingRequest::factory()->create(['recording_id' => $recordingId]);
    $isShut();
    RecordingRequest::query()->delete();
    RecordingRequest::factory()->approved()->create(['recording_id' => $recordingId]);
    $isShut();
    RecordingRequest::query()->delete();
    RecordingRequest::factory()->delivered()->create(['recording_id' => $recordingId, 'delivered_at' => $this->clock->now()]);
    $open = aids20_open($this->at);

    expect($open['talk']['data'][0]['text'])->toBe(TalkFixtures::SAID)->and($open['ai']['drafts']['soap']['items'][0]['lines'][0]['text'])->toBe(TalkFixtures::SAID)
        ->and(DB::table('audit_logs')->where('action', 'ai.aids_read')->orderByDesc('occurred_at')->orderByDesc('id')->value('after'))->toContain('"with_talk":true');
    $this->clock->advance(app(SettingsService::class)->int('recordings.request_days').' days');
    OfficeFixtures::signIn(AccessFixtures::staff(['ML']));
    $isShut();
});

it('refuses the lead a consult of their own side, before anything is read, and writes that down without the reason', function (string $side): void {
    [$holder, , , $child] = RightsFixtures::family();
    $consult = $side === 'doctor' ? Consult::query()->findOrFail($this->talk->consultId) : Consult::factory()->closed()->create(['booking_id' => Booking::factory()->create([
        'person_id' => $side === 'family manager' ? $child->id : $this->person->id, 'status' => 'completed',
    ])->id]);
    // The same human with another login: what counts is the number of the phone, as with money.
    $login = match ($side) {
        'doctor' => User::query()->findOrFail($this->doctor->user_id),
        'patient' => User::query()->findOrFail($this->person->user_id),
        'family manager' => $holder,
        'caregiver' => RightsFixtures::caregiver($this->person),
    };
    expect($login->phone_hash)->not->toBeNull();
    $lead = AccessFixtures::staff(['ML']);
    $lead->forceFill(['phone_enc' => $login->phone_enc, 'phone_hash' => $login->phone_hash])->save();
    OfficeFixtures::signIn($lead);
    app()->forgetScopedInstances();

    $this->postJson("/admin/consults/{$consult->id}/ai", ['reason' => 'I would like to know what they said'])->assertForbidden()->assertJsonPath('code', 'own_consult');
    $refused = DB::table('audit_logs')->where('action', 'ai.aids_read_refused')->sole();

    expect($refused->reason)->toBeNull()->and(json_encode($refused, JSON_THROW_ON_ERROR))->toContain($consult->id)->not->toContain('what they said')
        ->and(DB::table('audit_logs')->where('action', 'ai.aids_read')->count())->toBe(0)
        ->and(DB::table('access_logs')->where('subject_id', $consult->id)->count())->toBe(0);
})->with(['doctor', 'patient', 'family manager', 'caregiver']);

it('is closed to every other role, and the same 404 for a consult that is not there', function (): void {
    foreach (['OPS', 'FIN', 'CE'] as $role) {
        OfficeFixtures::signIn(AccessFixtures::staff([$role]));
        $this->postJson($this->at, ['reason' => 'A complaint about this consult'])->assertForbidden();
    }
    OfficeFixtures::signIn(AccessFixtures::staff(['ML']));
    $this->postJson('/admin/consults/'.Str::uuid().'/ai', ['reason' => 'A complaint about this consult'])->assertNotFound();
});
