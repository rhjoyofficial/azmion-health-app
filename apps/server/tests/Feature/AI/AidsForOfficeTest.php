<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Models\User;
use App\Modules\Admin\Models\Incident;
use App\Modules\Admin\Models\QualityReview;
use App\Modules\Admin\Models\RecordingRequest;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use App\Modules\Support\Models\Complaint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplyFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\IncidentFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\RightsFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\TalkFixtures;
use Tests\Support\VisitAiFixtures;

/*
 * The medical lead looks at what the AI wrote about one consult: with a written reason, every look in both logs, never
 * for a consult of their own side, and what was said only by the rule of the recording (plan-WP-20 decision 24).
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

/** @param  array<string, string>  $case */
function aids20_ask(string $at, array $case = []): TestResponse
{
    app()->forgetScopedInstances();

    return test()->postJson($at, ['reason' => 'A complaint about this consult', ...$case]);
}

/**
 * @param  array<string, string>  $case
 * @return array<string, mixed> what the lead gets for a good reason
 */
function aids20_open(string $at, array $case = []): array
{
    return aids20_ask($at, $case)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json();
}

/** The drafts are there, and no sentence of the talk anywhere in the answer. */
function aids20_isShut(string $at): void
{
    $answer = aids20_open($at);
    expect($answer['talk'])->toBeNull()->and($answer['ai']['drafts']['soap']['items'][0]['text'])->toBe(TalkFixtures::NOTE)
        ->and(json_encode($answer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))->not->toContain(TalkFixtures::SAID);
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

it('shows what was said by the rule of the recording: an open case of this consult that this reader works on', function (string $kind): void {
    $lead = AccessFixtures::staff(['ML']);
    OfficeFixtures::signIn($lead);
    aids20_isShut($this->at);
    $case = match ($kind) {
        'quality_sample' => QualityReview::factory()->create(['consult_id' => $this->talk->consultId, 'reviewer_id' => $lead->id]),
        'complaint' => Complaint::factory()->create(['consult_id' => $this->talk->consultId, 'category' => 'doctor_conduct', 'assigned_to' => $lead->id]),
        'incident' => IncidentFixtures::taken($lead, ['consult_id' => $this->talk->consultId]),
    };
    // The case has to be named: that there is one opens nothing.
    aids20_isShut($this->at);
    $open = aids20_open($this->at, ['case' => $kind, 'case_id' => $case->id]);
    $line = DB::table('audit_logs')->where('action', 'ai.aids_read')->orderByDesc('occurred_at')->orderByDesc('id')->first();

    expect($open['talk']['data'][0]['text'])->toBe(TalkFixtures::SAID)->and($open['ai']['drafts']['soap']['items'][0]['lines'][0]['text'])->toBe(TalkFixtures::SAID)
        ->and(json_decode((string) $line->after, true))->toMatchArray(['consult_id' => $this->talk->consultId, 'has_talk' => true, 'case_kind' => $kind, 'case_id' => $case->id])
        ->and($line->reason)->toBe('A complaint about this consult')
        // The patient sees in the list of their own record who it was.
        ->and(DB::table('access_logs')->where('person_id', $this->person->id)->where('user_id', $lead->id)->where('basis', 'staff_permission')->count())->toBe(3);
})->with(['quality_sample', 'complaint', 'incident']);

it('opens it by no case of somebody else, of another consult, that is closed, or that the reader wrote down themselves', function (string $why): void {
    $lead = AccessFixtures::staff(['ML']);
    $consultId = $this->talk->consultId;
    [$kind, $case] = match ($why) {
        'the review of another reader' => ['quality_sample', QualityReview::factory()->create(['consult_id' => $consultId, 'reviewer_id' => AccessFixtures::staff(['ML'])->id])],
        'a review that is done' => ['quality_sample', QualityReview::factory()->done()->create(['consult_id' => $consultId, 'reviewer_id' => $lead->id])],
        'the complaint of another handler' => ['complaint', Complaint::factory()->create(['consult_id' => $consultId, 'category' => 'doctor_conduct', 'assigned_to' => AccessFixtures::staff(['ML'])->id])],
        'a closed incident' => ['incident', IncidentFixtures::closed($lead, ['consult_id' => $consultId])],
        'an incident of another consult' => ['incident', IncidentFixtures::taken($lead, ['consult_id' => Consult::factory()->create()->id])],
        'an incident that nobody has taken' => ['incident', Incident::factory()->create(['consult_id' => $consultId])],
        'their own incident' => ['incident', IncidentFixtures::taken($lead, ['consult_id' => $consultId, 'reported_by' => $lead->id])],
        'an incident of their other login' => ['incident', IncidentFixtures::taken($lead, ['consult_id' => $consultId, 'reported_by' => ($other = User::factory()->kind('doctor')->create())->id])],
        'a request of the patient' => ['recording_request', RecordingRequest::factory()->approved()->create(['recording_id' => DB::table('recordings')->where('consult_id', $consultId)->value('id')])],
    };
    if ($why === 'an incident of their other login') {
        $lead->forceFill(['phone_enc' => '+8801712000999', 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, '+8801712000999')])->save();
        $other->forceFill(['phone_enc' => $lead->phone_enc, 'phone_hash' => $lead->phone_hash])->save();
    }
    OfficeFixtures::signIn($lead);

    aids20_ask($this->at, ['case' => $kind, 'case_id' => $case->id])->assertUnprocessable()->assertJsonPath('code', 'case_unknown');
    expect(DB::table('audit_logs')->where('action', 'ai.aids_read_refused')->sole())->reason->toBeNull()->after->toContain($case->id)->toContain('case_unknown')
        ->and(DB::table('access_logs')->where('person_id', $this->person->id)->count())->toBe(0);
})->with(['the review of another reader', 'a review that is done', 'the complaint of another handler', 'a closed incident', 'an incident of another consult', 'an incident that nobody has taken', 'their own incident', 'an incident of their other login', 'a request of the patient']);

it('opens nothing for the office because the patient may watch again', function (): void {
    OfficeFixtures::signIn(AccessFixtures::staff(['ML']));
    RecordingRequest::factory()->delivered()->create(['recording_id' => DB::table('recordings')->where('consult_id', $this->talk->consultId)->value('id'), 'delivered_at' => $this->clock->now()]);

    aids20_isShut($this->at);
});

it('follows the same rule where there is a text and the recording is gone, and is shut when the consent was taken back in the call', function (): void {
    $lead = AccessFixtures::staff(['ML']);
    OfficeFixtures::signIn($lead);
    $case = ['case' => 'quality_sample', 'case_id' => QualityReview::factory()->create(['consult_id' => $this->talk->consultId, 'reviewer_id' => $lead->id])->id];
    DB::table('recordings')->where('consult_id', $this->talk->consultId)->update(['status' => 'deleted', 'deleted_at' => $this->clock->now()]);
    expect(aids20_open($this->at, $case)['talk']['data'][0]['text'])->toBe(TalkFixtures::SAID);
    DB::table('call_sessions')->where('id', $this->talk->session->id)->update(['end_reason' => 'consent_withdrawn']);

    aids20_ask($this->at, $case)->assertUnprocessable()->assertJsonPath('code', 'case_unknown');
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
    $login->phone_hash ?? $login->forceFill(['phone_enc' => '+8801712000998', 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, '+8801712000998')])->save();
    $lead = AccessFixtures::staff(['ML']);
    $lead->forceFill(['phone_enc' => $login->phone_enc, 'phone_hash' => $login->phone_hash])->save();
    OfficeFixtures::signIn($lead);
    app()->forgetScopedInstances();

    $this->postJson("/admin/consults/{$consult->id}/ai", ['reason' => 'I would like to know what they said'])->assertForbidden()->assertJsonPath('code', 'own_consult');
    $refused = DB::table('audit_logs')->where('action', 'ai.aids_read_refused')->sole();

    expect($refused->reason)->toBeNull()->and(collect((array) $refused)->except('row_hash')->toJson())->toContain($consult->id)->not->toContain('what they said')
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
