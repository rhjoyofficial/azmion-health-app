<?php

declare(strict_types=1);

use App\Core\Notify\Models\Notification;
use App\Models\User;
use App\Modules\Accounts\Actions\DataRights\AnswerCorrection;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Support\Actions\Notices\NoticeAddresses;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsPagesContract;
use Tests\Support\DeletionFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\RxFixtures;

/*
 * "Please correct my record" about a signed note or prescription (plan-WP-19 decision 27, plan-WP-08 decision 32): operations give it to the
 * doctor who signed, by the number on the paper; that doctor signs a next version and says so, or says no with the reason. The request itself
 * is the one of WP-08: its steps, its notice and its history.
 */

const CORRECTION_ASKED = 'The paper says left knee, it was the right one.';

/** The doctor who is signed in writes the note of this consult and closes it, which signs the note. */
function correction_signed(string $consultId): void
{
    test()->putJson("/console/consults/{$consultId}/notes", ['version' => null, 'subjective' => 'Left knee', 'objective' => '', 'assessment' => '', 'plan' => ''])->assertOk();
    RxFixtures::post("/console/consults/{$consultId}/close", ['kind' => 'no_prescription', 'reason' => 'The talk was enough for her'])->assertOk();
}

beforeEach(function (): void {
    $this->withoutVite();
    $this->clock = RxFixtures::bootWithRoles();
    [$this->consult, $this->doctor] = RxFixtures::writing();
    $this->person = Person::query()->findOrFail($this->consult->person_id);
    $this->user = User::query()->findOrFail($this->person->user_id);
    correction_signed($this->consult->id);
    $this->number = (string) DB::table('bookings')->where('id', $this->consult->booking_id)->value('number');
    $this->ops = AccessFixtures::staff(['OPS'], 'Ops One');
    $this->clock->advance('1 hour');
    $this->request = DataRightsRequest::factory()->create(['person_id' => $this->person->id, 'requested_by' => $this->user->id, 'type' => 'correction', 'details_enc' => CORRECTION_ASKED,
        'due_at' => CarbonImmutable::now()->addDays(30), 'created_at' => CarbonImmutable::now()]);
    $this->in = function (User $who, Surface $surface): void {
        app()->forgetScopedInstances();
        OfficeFixtures::signIn($who->refresh(), $surface);
    };
    $this->give = function (?User $by = null, ?string $number = null, ?DataRightsRequest $request = null): int {
        ($this->in)($by ?? $this->ops, Surface::Admin);

        return $this->patchJson('/admin/data-requests/'.($request ?? $this->request)->id, ['doctor_of' => $number ?? $this->number])->status();
    };
    $this->queue = function (User $who): array {
        ($this->in)($who, Surface::Console);
        $page = json_decode((string) json_encode(OfficeFixtures::visit('/console/corrections')->assertOk()->viewData('page')), true);

        return $page['props']['requests']['data'];
    };
    $this->answer = function (User $who, string $answer, string $words = 'I wrote the right knee now.'): int {
        ($this->in)($who, Surface::Console);
        $this->said = $this->postJson("/console/corrections/{$this->request->id}", ['answer' => $answer, 'words' => $words]);

        return $this->said->status();
    };
    $this->correct = function (): void {
        ($this->in)($this->doctor, Surface::Console);
        $notes = $this->getJson("/console/consults/{$this->consult->id}/notes")->assertOk()->json();
        RxFixtures::post("/console/consults/{$this->consult->id}/notes/correct", ['version' => $notes['version'], 'subjective' => 'Right knee', 'objective' => '', 'assessment' => '', 'plan' => '', 'reason' => 'It was the right knee, not the left'])->assertOk();
    };
});

it('goes from operations to the doctor who signed, who reads it with the way to the consult, and leaves a line for each reading', function (): void {
    expect(($this->queue)($this->doctor))->toBe([])->and(($this->give)())->toBe(303);
    expect($this->request->refresh()->only(['assigned_to', 'status']))->toBe(['assigned_to' => $this->doctor->id, 'status' => 'in_progress'])
        ->and(DB::table('audit_logs')->where('action', 'data_request.assigned')->where('subject_id', $this->request->id)->count())->toBe(1);

    $rows = ($this->queue)($this->doctor);
    expect($rows)->toHaveCount(1)->and($rows[0])->toMatchArray(['requestId' => $this->request->id, 'patient' => $this->person->display_name, 'details' => CORRECTION_ASKED,
        'answerUrl' => url("/console/corrections/{$this->request->id}")])
        ->and(array_column($rows[0]['papers'], 'url'))->toBe(["/console/consults/{$this->consult->id}/work"])
        ->and(DB::table('access_logs')->where('user_id', $this->doctor->id)->where('subject_id', $this->request->id)->count())->toBe(1);
});

it('tells the doctor in the app, once, without a word of the patient or of what is wrong', function (): void {
    ($this->give)();
    ($this->give)();
    $told = Notification::query()->where('template_key', 'accounts.correction_to_answer')->get();

    expect($told)->toHaveCount(1)->and($told[0]->user_id)->toBe($this->doctor->id)
        ->and(app(NoticeAddresses::class)->of('console', [$told[0]]))->toBe([$told[0]->id => '/console/corrections'])
        ->and(DB::table('message_logs')->where('template_key', 'accounts.correction_to_answer')->where('channel', 'sms')->count())->toBe(0);
});

it('sends the page as its contract says', function (): void {
    ($this->give)();
    ($this->in)($this->doctor, Surface::Console);
    $page = json_decode((string) json_encode(OfficeFixtures::visit('/console/corrections')->assertOk()->viewData('page')), true);

    expect($page['component'])->toBe('console/corrections/index')->and(AccountsPagesContract::typeMismatches('CorrectionsPage', ['requests' => $page['props']['requests']]))->toBe([]);
});

it('is done only after a correction was signed, and the patient reads the words', function (): void {
    ($this->give)();
    expect(($this->answer)($this->doctor, 'corrected'))->toBe(409)->and($this->said->json('code'))->toBe('correction_not_made')
        ->and($this->request->refresh()->status)->toBe('in_progress');

    ($this->correct)();
    expect(($this->answer)($this->doctor, 'corrected'))->toBe(303)
        ->and($this->request->refresh()->only(['status', 'outcome_enc']))->toBe(['status' => 'done', 'outcome_enc' => 'I wrote the right knee now.'])
        ->and(DB::table('consult_notes')->where('consult_id', $this->consult->id)->count())->toBe(2)
        ->and(DB::table('notifications')->where('user_id', $this->user->id)->where('template_key', 'like', '%data_request%')->count())->toBeGreaterThan(0);
    // Answered once.
    expect(($this->answer)($this->doctor, 'refused'))->toBe(409)->and(($this->queue)($this->doctor))->toBe([]);
});

it('does not count a correction from before the patient asked', function (): void {
    ($this->correct)();
    $this->clock->advance('1 hour');
    $this->request->forceFill(['created_at' => CarbonImmutable::now()])->save();
    ($this->give)();

    expect(($this->answer)($this->doctor, 'corrected'))->toBe(409);
});

it('takes a no with the reason, and none without', function (): void {
    ($this->give)();
    expect(($this->answer)($this->doctor, 'refused', 'No.'))->toBe(422)->and(($this->answer)($this->doctor, 'refused', 'We talked about the left knee, I have read it again.'))->toBe(303)
        ->and($this->request->refresh()->status)->toBe('refused');
});

it('is nobody else\'s to read or to answer', function (Closure $who): void {
    ($this->give)();
    $user = $who->call($this);
    ($this->in)($user, Surface::Console);
    $page = OfficeFixtures::visit('/console/corrections');
    expect($page->isOk() ? $page->viewData('page')['props']['requests']['data'] : [])->toBe([])
        ->and(($this->answer)($user, 'refused', 'We talked about the left knee, I have read it again.'))->toBeIn([302, 303, 403, 404])
        ->and($this->request->refresh()->status)->toBe('in_progress');
})->with([
    'another doctor' => [fn (): User => RxFixtures::writing()[1]],
    'the doctor, suspended since' => [function (): User {
        DB::table('doctors')->where('user_id', $this->doctor->id)->update(['status' => 'suspended', 'is_bookable' => false]);

        return $this->doctor;
    }],
    'operations' => [fn (): User => $this->ops],
    'the patient' => [fn (): User => $this->user],
]);

it('asks in the step itself whose request it is, and whether they may still work', function (Closure $who): void {
    ($this->give)();
    $user = $who->call($this);
    app()->forgetScopedInstances();
    $this->actingAs($user);

    expect(fn () => app(AnswerCorrection::class)->handle($user, $this->request->id, false, 'We talked about the left knee, I have read it again.'))->toThrow(NotFoundHttpException::class)
        ->and($this->request->refresh()->status)->toBe('in_progress');
})->with([
    'another doctor' => [fn (): User => RxFixtures::writing()[1]],
    'the doctor, suspended since' => [function (): User {
        DB::table('doctors')->where('user_id', $this->doctor->id)->update(['status' => 'suspended', 'is_bookable' => false]);

        return $this->doctor;
    }],
]);

it('is given by operations only, for a correction, and by a number of this patient', function (): void {
    [$other] = RxFixtures::writing();
    correction_signed($other->id);
    $foreign = (string) DB::table('bookings')->where('id', $other->booking_id)->value('number');
    expect([($this->give)(number: 'BK-0000-000000'), ($this->give)(number: $foreign)])->toBe([422, 422]);

    $lead = AccessFixtures::staff(['ML'], 'Lead One');
    $this->request->forceFill(['assigned_to' => $lead->id])->save();
    expect(($this->give)($lead))->toBe(403)->and($this->request->refresh()->assigned_to)->toBe($lead->id);

    $export = DataRightsRequest::factory()->create(['person_id' => $this->person->id, 'requested_by' => $this->user->id, 'type' => 'deletion', 'due_at' => CarbonImmutable::now()->addDays(30)]);
    expect(($this->give)(request: $export))->toBe(422);
    DB::table('doctors')->where('user_id', $this->doctor->id)->update(['status' => 'left', 'is_bookable' => false]);
    expect(($this->give)())->toBe(409);
});

it('rests while the patient has switched the account off', function (): void {
    ($this->give)();
    DeletionFixtures::off($this->person);

    expect(($this->queue)($this->doctor)[0]['answerUrl'])->toBeNull()->and(($this->answer)($this->doctor, 'refused', 'We talked about the left knee, I have read it again.'))->toBe(409);
});
