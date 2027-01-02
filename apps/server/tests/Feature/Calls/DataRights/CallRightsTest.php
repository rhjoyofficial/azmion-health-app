<?php

declare(strict_types=1);

use App\Core\DataRights\PersonDataRegistry;
use App\Models\User;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\Export\FhirShape;
use App\Modules\Admin\Actions\Quality\FinishReview;
use App\Modules\Admin\Actions\Recordings\RecordingRequests;
use App\Modules\Admin\Models\QualityReview;
use App\Modules\Admin\Models\RecordingRequest;
use App\Modules\Admin\Support\ReviewRefused;
use App\Modules\Calls\DataRights\ForgetWishes;
use App\Modules\Calls\Models\CallInvite;
use App\Modules\Calls\Models\CallMessage;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Models\RecordingAccessLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\CallScene;
use Tests\Support\DeletionFixtures;
use Tests\Support\ErasureFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

uses(RefreshDatabase::class);

/*
 * plan-WP-16, data rights: the consults of a person with what was written beside them stand in the copy of their data, a deletion keeps
 * them as a part of the health record and takes the numbers of those who were invited, and nobody is deleted out of a call that runs or
 * waits for the word of the office.
 */

beforeEach(function (): void {
    $this->scene = CallScene::booked();
    DB::table('persons')->where('id', $this->scene->person->id)->update(['preferred_language' => 'en']);
});

afterEach(fn () => RightsFixtures::cleanFiles());

/** @return array{0: list<string>, 1: list<array<string, mixed>>, 2: string} the lines of the page, the resources, all as one text */
function rights16_copy(User $user, Person $person): array
{
    app()->forgetScopedInstances();
    DB::table('persons')->where('id', $person->id)->update(['preferred_language' => 'en']);
    [, $job] = RightsFixtures::export($user, $person);
    expect($job->status)->toBe('ready');
    $zip = RightsFixtures::zip((string) $job->file_id);
    preg_match_all('/<dt>(.*?)<\/dt><dd>(.*?)<\/dd>/', $zip['summary.html'], $lines, PREG_SET_ORDER);

    return [
        array_map(fn (array $line): string => html_entity_decode($line[1].': '.$line[2], ENT_QUOTES | ENT_HTML5), $lines),
        array_column(json_decode($zip['data.json'], true, flags: JSON_THROW_ON_ERROR)['entry'], 'resource'),
        implode("\n", $zip),
    ];
}

/** Over, and answered: nothing of it waits for anybody. */
function rights16_over(CallScene $scene): void
{
    $scene->talking(15);
    $now = $scene->clock->now();
    DB::table('call_sessions')->where('consult_id', $scene->consultId)->update(['ended_at' => $now, 'closed_at' => $now, 'end_reason' => 'normal']);
    DB::table('consults')->where('id', $scene->consultId)->update(['status' => 'ended', 'ended_at' => $now, 'service_outcome' => 'enough']);
    DB::table('bookings')->where('id', $scene->bookingId)->update(['status' => 'in_call']);
    DB::table('bookings')->where('id', $scene->bookingId)->update(['status' => 'completed']);
}

it('holds the consult, who was in it and every line beside it', function (): void {
    rights16_over($this->scene);
    foreach ([[$this->scene->patient, 'The tablet is called Metformin'], [$this->scene->doctorLogin, 'Take it after dinner']] as [$sender, $line]) {
        $this->scene->clock->advance('1 second');
        CallMessage::factory()->create(['consult_id' => $this->scene->consultId, 'sender_user_id' => $sender->id, 'body_enc' => $line, 'sent_at' => $this->scene->clock->now()]);
    }
    [$lines, $resources] = rights16_copy($this->scene->patient, $this->scene->person);
    $has = fn (string ...$parts): bool => array_any($lines, fn (string $line): bool => array_all($parts, fn (string $part): bool => str_contains($line, $part)));

    expect($has('Video consult', 'Dr. Farhana Haque', $this->scene->bookingRow()->number))->toBeTrue()
        ->and($has('In the call', 'me'))->toBeTrue()->and($has('In the call', 'Dr. Farhana Haque', 'the doctor'))->toBeTrue()
        ->and($has('Message in the consult', 'me', 'The tablet is called Metformin'))->toBeTrue()
        ->and($has('Message in the consult', 'Dr. Farhana Haque', 'Take it after dinner'))->toBeTrue()
        ->and(array_column(array_filter($resources, fn (array $one): bool => $one['resourceType'] === 'Encounter'), 'id'))->toBe([$this->scene->consultId])
        ->and(count(array_filter($resources, fn (array $one): bool => $one['resourceType'] === 'Communication')))->toBe(2);
});

it('names the recording, until when we keep it, and what the patient wrote to see it again', function (): void {
    rights16_over($this->scene);
    $recording = Recording::factory()->create(['consult_id' => $this->scene->consultId, 'status' => 'ready', 'mode' => 'audio_video', 'retention_until' => '2032-01-15 12:00:00+00']);
    RecordingRequest::factory()->create(['recording_id' => $recording->id, 'requested_by' => $this->scene->patient->id, 'reason_enc' => 'I forgot the name of the tablet']);
    [$lines, , $all] = rights16_copy($this->scene->patient, $this->scene->person);
    expect(array_values(array_filter($lines, fn (string $line): bool => str_starts_with($line, 'Recording of the consult: '))))->toBe(['Recording of the consult: sound and picture · kept until · 2032-01-15'])
        ->and(implode($lines))->toContain('I forgot the name of the tablet')->and($all)->not->toContain((string) $recording->id);
});

it('keeps the recording at a deletion for its own years, and says so', function (): void {
    DeletionFixtures::everythingIsBuilt();
    rights16_over($this->scene);
    $recording = Recording::factory()->create(['consult_id' => $this->scene->consultId, 'status' => 'ready']);
    RecordingAccessLog::factory()->create(['recording_id' => $recording->id, 'user_id' => $this->scene->patient->id]);
    $outcome = ErasureFixtures::outcome(ErasureFixtures::run(ErasureFixtures::due($this->scene->clock, $this->scene->person)));
    $why = '1 kept (evidence of the consult, retention.recordings.years, plan-WP-16 decision 29)';
    expect($outcome['recordings'])->toBe([$why])->and($outcome['recording_access_logs'][0])->toStartWith('1 kept')->and($recording->refresh()->deleted_at)->toBeNull();
});

it('keeps who opened a recording and the reason they typed, says so, and counts what others opened too', function (): void {
    DeletionFixtures::everythingIsBuilt();
    rights16_over($this->scene);
    $recording = Recording::factory()->create(['consult_id' => $this->scene->consultId, 'status' => 'ready']);
    RecordingAccessLog::factory()->create(['recording_id' => $recording->id, 'user_id' => $this->scene->patient->id]);
    $byStaff = RecordingAccessLog::factory()->create(['recording_id' => $recording->id, 'role' => 'medical_lead', 'purpose' => 'complaint', 'reason' => 'Rahima says the dose was wrong',
        'basis_type' => 'complaint', 'basis_id' => (string) Str::uuid7()]);
    RecordingAccessLog::factory()->create(['recording_id' => Recording::factory()->create()->id]);

    $outcome = ErasureFixtures::outcome(ErasureFixtures::run(ErasureFixtures::due($this->scene->clock, $this->scene->person)));

    expect($outcome['recording_access_logs'])->toBe(['2 kept (who opened a recording and why, the reasons staff typed stay as typed, retention.recordings.years, plan-WP-16 decision 29)'])
        ->and($byStaff->refresh()->reason)->toBe('Rahima says the dose was wrong');
});

it('gives nobody the words of somebody else about a recording, and each their own', function (): void {
    rights16_over($this->scene);
    $recording = Recording::factory()->create(['consult_id' => $this->scene->consultId, 'status' => 'ready']);
    [$helper, $helperPerson] = PeopleFixtures::patient('Karim Uddin');
    RecordingRequest::factory()->create(['recording_id' => $recording->id, 'requested_by' => $helper->id, 'reason_enc' => 'My father does not take his pills']);

    [$lines, , $all] = rights16_copy($this->scene->patient, $this->scene->person);
    expect(implode("\n", $lines))->toContain('Asked to see the recording again: ', 'somebody of your side')
        ->and($all)->not->toContain('My father does not take his pills');

    [$theirs, , $whole] = rights16_copy($helper, $helperPerson);
    expect(implode("\n", $theirs))->toContain('a consult you may see', 'My father does not take his pills')
        ->and($whole)->not->toContain($this->scene->consultId, (string) $this->scene->bookingRow()->number);
});

it('takes the free words about a recording at a deletion, and keeps the rows and the words of others', function (): void {
    DeletionFixtures::everythingIsBuilt();
    rights16_over($this->scene);
    $recording = Recording::factory()->create(['consult_id' => $this->scene->consultId, 'status' => 'ready']);
    [$helper] = PeopleFixtures::patient('Karim Uddin');
    $ofOthers = RecordingRequest::factory()->create(['reason_enc' => 'My own consult']);
    $about = RecordingRequest::factory()->create(['recording_id' => $recording->id, 'requested_by' => $helper->id, 'reason_enc' => 'Rahima forgets her pills',
        'status' => 'rejected', 'decision_reason' => 'Rahima heard it already']);
    $own = RecordingRequest::factory()->create(['requested_by' => $this->scene->patient->id, 'reason_enc' => 'I was in the call of my mother', 'status' => 'rejected', 'decision_reason' => 'Their mother agrees']);
    $review = QualityReview::factory()->done()->create(['consult_id' => $this->scene->consultId, 'comments_enc' => 'Rahima was not asked about allergies']);

    $request = ErasureFixtures::run(ErasureFixtures::due($this->scene->clock, $this->scene->person));
    $outcome = ErasureFixtures::outcome($request);

    expect($outcome['recording_requests'])->toBe(['1 anonymised (reason_enc,decision_reason)', '1 anonymised (reason_enc)', '1 kept (evidence of the consult, retention.recordings.years, plan-WP-16 decision 29)'])
        ->and($outcome['quality_reviews'][0])->toBe('1 anonymised (comments_enc)')
        ->and($about->refresh()->only(['reason_enc', 'decision_reason', 'status']))->toBe(['reason_enc' => null, 'decision_reason' => null, 'status' => 'rejected'])
        ->and($own->refresh()->reason_enc)->toBeNull()
        // What the office wrote there belongs to the case of the other patient.
        ->and($own->decision_reason)->toBe('Their mother agrees')
        ->and($ofOthers->refresh()->reason_enc)->toBe('My own consult')
        ->and($review->refresh()->comments_enc)->toBeNull()->and($review->status)->toBe('done')->and($review->total_score)->not->toBeNull()
        ->and(DB::table('deletion_logs')->where('data_type', 'recording_requests')->pluck('record_id')->sort()->values()->all())->toBe(collect([$about->id, $own->id])->sort()->values()->all())
        ->and(json_encode(DB::table('audit_logs')->get(['reason', 'before', 'after']), JSON_THROW_ON_ERROR))->not->toContain('Rahima heard');

    // The helper's copy afterwards: that they asked, and no word.
    [$theirs] = rights16_copy($helper, Person::query()->where('user_id', $helper->id)->sole());
    expect(implode("\n", $theirs))->toContain('a consult you may see');
});

it('keeps the words of the deleted one about a consult under a legal hold, and takes them when the hold ends', function (): void {
    DeletionFixtures::everythingIsBuilt();
    rights16_over($this->scene);
    $request = RecordingRequest::factory()->create(['requested_by' => $this->scene->patient->id, 'reason_enc' => 'I was in the call of my mother']);
    $consultId = (string) DB::table('recordings')->where('id', $request->recording_id)->value('consult_id');
    $hold = LegalHold::factory()->onConsult($consultId)->create();

    $outcome = ErasureFixtures::outcome(ErasureFixtures::run(ErasureFixtures::due($this->scene->clock, $this->scene->person)));
    expect($outcome['recording_requests'][0])->toBe('1 kept (a legal hold on the patient of that consult)')
        ->and(app(ForgetWishes::class)->afterHolds())->toBe(0)->and($request->refresh()->reason_enc)->toBe('I was in the call of my mother');

    DB::table('legal_holds')->where('id', $hold->id)->update(['released_at' => now(), 'released_by' => $hold->placed_by, 'release_reason' => 'The court has closed the case for good']);
    expect(app(ForgetWishes::class)->afterHolds())->toBe(1)->and($request->refresh()->reason_enc)->toBeNull()
        ->and(DB::table('deletion_logs')->where('record_id', $request->id)->value('method'))->toBe('anonymised')
        ->and(app(ForgetWishes::class)->afterHolds())->toBe(0);
});

it('writes no word about somebody whose data is deleted, and closes what was open', function (): void {
    DeletionFixtures::everythingIsBuilt();
    rights16_over($this->scene);
    $recording = Recording::factory()->create(['consult_id' => $this->scene->consultId, 'status' => 'ready']);
    [$helper] = PeopleFixtures::patient('Karim Uddin');
    $wish = RecordingRequest::factory()->create(['recording_id' => $recording->id, 'requested_by' => $helper->id]);
    $lead = AccessFixtures::staff(['ML']);
    $review = QualityReview::factory()->create(['consult_id' => $this->scene->consultId, 'reviewer_id' => $lead->id]);
    ErasureFixtures::run(ErasureFixtures::due($this->scene->clock, $this->scene->person));
    expect($wish->refresh()->status)->toBe('rejected');

    // One that is open all the same.
    $late = RecordingRequest::factory()->create(['recording_id' => $recording->id, 'requested_by' => $helper->id]);
    AccessFixtures::signIn($lead);
    $code = null;
    try {
        app(RecordingRequests::class)->decide($lead, $late->id, true, 'Rahima wants to hear it');
    } catch (ReviewRefused $refused) {
        $code = $refused->problem;
    }
    expect($code)->toBe('already_decided')->and($late->refresh()->only(['status', 'reason_enc', 'decision_reason', 'approved_by']))
        ->toBe(['status' => 'rejected', 'reason_enc' => null, 'decision_reason' => null, 'approved_by' => null]);

    app(FinishReview::class)->handle($lead, $review->id, array_fill_keys($review->criteria, 'yes'), 'Rahima was not asked');
    expect($review->refresh()->status)->toBe('done')->and($review->comments_enc)->toBeNull();
});

it('says how the consult ended, and not the words that the doctor wrote for the office about it', function (array $end, string $told, array $inside): void {
    rights16_over($this->scene);
    $now = $this->scene->clock->now();
    $closed = ['status' => 'closed', 'closed_at' => $now, 'checklist_done_at' => $now, 'closed_by' => $this->scene->doctorLogin->id];
    if (isset($end['close_reason_enc'])) {
        $end['close_reason_enc'] = Crypt::encryptString($end['close_reason_enc']);
    }
    DB::table('consults')->where('id', $this->scene->consultId)->update([...(isset($end['close_kind']) ? $closed : []), ...$end]);
    [$lines, $resources, $all] = rights16_copy($this->scene->patient, $this->scene->person);
    $consult = array_values(array_filter($resources, fn (array $one): bool => $one['resourceType'] === 'Encounter'))[0];

    expect(array_values(array_filter($lines, fn (string $line): bool => str_starts_with($line, 'How the consult ended: '))))->toBe(["How the consult ended: {$told}"])
        ->and(array_column(array_slice($consult['extension'], 1), 'valueString', 'url'))->toBe($inside)
        // plan-WP-17 decision 24: a reason is for us and the doctor.
        ->and($all)->not->toContain('The line broke')->not->toContain('She would not say');
})->with([
    'enough' => [['service_outcome' => 'enough'], 'it was enough', ['urn:dorodi:call-outcome' => 'enough']],
    'nobody has said yet' => [['service_outcome' => null], 'our office has not decided yet whether it was enough', []],
    'not enough, closed without a prescription' => [
        ['service_outcome' => 'not_enough', 'service_outcome_note' => 'The line broke', 'close_kind' => 'unable_to_complete', 'close_reason_enc' => 'She would not say'],
        'it was not enough · closed without a prescription', ['urn:dorodi:call-outcome' => 'not_enough', 'urn:dorodi:consult-closed' => 'without_prescription'],
    ],
    'with a prescription' => [
        ['service_outcome' => 'enough', 'close_kind' => 'signed'], 'it was enough · closed with a prescription',
        ['urn:dorodi:call-outcome' => 'enough', 'urn:dorodi:consult-closed' => 'with_prescription'],
    ],
]);

it('takes a consult and a line only of the one person of the file, with what each of them must say', function (): void {
    $check = fn (array ...$resources): array => FhirShape::check(['resourceType' => 'Bundle', 'type' => 'collection', 'entry' => array_map(fn (array $one): array => ['resource' => $one],
        [['resourceType' => 'Patient', 'id' => 'p1', 'name' => [['text' => 'Rahima']]], ...$resources])])['errors'];
    $consult = ['resourceType' => 'Encounter', 'id' => 'e1', 'status' => 'finished', 'class' => ['code' => 'VR'], 'subject' => ['reference' => 'Patient/p1'], 'period' => ['start' => '2027-01-15T06:00:00Z']];
    $line = ['resourceType' => 'Communication', 'id' => 'm1', 'status' => 'completed', 'subject' => ['reference' => 'Patient/p1'], 'sent' => '2027-01-15T06:01:00Z', 'payload' => [['contentString' => 'Hello']]];
    $paper = array_diff_key($line, ['payload' => true]);

    expect($check($consult, $line, $paper))->toBe([])
        ->and($check([...$consult, 'status' => 'over', 'class' => [], 'subject' => ['reference' => 'Patient/p2'], 'period' => ['start' => 'today']]))
        ->toEqualCanonicalizing(['Encounter/e1: subject.reference', 'Encounter/e1: status', 'Encounter/e1: class', 'Encounter/e1: period'])
        ->and($check([...$line, 'status' => 'sent', 'subject' => ['reference' => 'Patient/p2'], 'sent' => 'today', 'payload' => [[]]]))
        ->toEqualCanonicalizing(['Communication/m1: subject.reference', 'Communication/m1: status', 'Communication/m1: sent', 'Communication/m1: payload']);
});

it('tells a guest only when they were in a call, and nothing of it', function (): void {
    [$guest, $own] = PeopleFixtures::patient('Uncle Kamal');
    DB::table('persons')->where('id', $own->id)->update(['preferred_language' => 'en']);
    $this->scene->talking(15);
    CallInvite::factory()->create(['consult_id' => $this->scene->consultId, 'invited_user_id' => $guest->id, 'accepted_at' => $this->scene->clock->now(), 'terms_version' => 1, 'invited_by' => $this->scene->patient->id]);
    CallParticipant::factory()->create(['call_session_id' => $this->scene->session()->id, 'user_id' => $guest->id, 'role' => 'invitee', 'joined_at' => $this->scene->clock->now()]);
    CallMessage::factory()->create(['consult_id' => $this->scene->consultId, 'sender_user_id' => $guest->id, 'body_enc' => 'She has fever', 'sent_at' => $this->scene->clock->now()]);
    [$lines, , $all] = rights16_copy($guest, $own);

    expect(array_filter($lines, fn (string $line): bool => str_starts_with($line, 'Guest in a call of somebody else')))->toHaveCount(1)
        ->and($all)->not->toContain('fever')->not->toContain('Rahima')->not->toContain('Farhana')->not->toContain($this->scene->consultId);
});

/** Somebody else's consult, and an invitation out of it. @param array<string, mixed> $over */
function rights16_asked(CallScene $scene, array $over): CallInvite
{
    return CallInvite::factory()->create(['consult_id' => $scene->consultId, 'invited_by' => $scene->patient->id, 'invited_user_id' => null, 'accepted_at' => null, ...$over]);
}

it('tells whoever was asked into a call by their number when that was and how it ended, and nothing of the call', function (): void {
    [$asked, $own] = PeopleFixtures::patient('Uncle Kamal');
    DB::table('persons')->where('id', $own->id)->update(['preferred_language' => 'en']);
    $now = $this->scene->clock->now();
    $mine = ['phone_hash' => $asked->refresh()->phone_hash, 'phone_last3' => '321'];
    rights16_asked($this->scene, [...$mine, 'revoked_at' => $now, 'expires_at' => $now->addMinutes(30)]);
    rights16_asked($this->scene, [...$mine, 'expires_at' => $now->subMinute()]);
    rights16_asked($this->scene, ['phone_hash' => random_bytes(32), 'phone_last3' => '777', 'expires_at' => $now->addMinutes(30)]);
    [$lines, , $all] = rights16_copy($asked, $own);
    $told = array_values(array_filter($lines, fn (string $line): bool => str_starts_with($line, 'Invited into a call of somebody else')));

    expect($told)->toHaveCount(2)->and(implode(' ', $told))->toContain('cancelled')->toContain('expired')
        // Three digits are looked for in these lines alone: an id or a number of their own may hold the same three.
        ->not->toContain('777')->not->toContain('321')
        ->and($all)->not->toContain('Rahima')->not->toContain('Farhana')->not->toContain($this->scene->consultId);
});

it('takes the number of the person who is deleted out of every invitation others sent to it', function (): void {
    DeletionFixtures::everythingIsBuilt();
    [$asked, $own] = PeopleFixtures::patient('Uncle Kamal');
    $before = PeopleFixtures::patient('Karim Ali')[0];
    $now = $this->scene->clock->now();
    $mine = ['phone_hash' => $asked->refresh()->phone_hash, 'phone_last3' => '321'];
    $waits = rights16_asked($this->scene, $mine);
    $back = rights16_asked($this->scene, [...$mine, 'revoked_at' => $now]);
    // Somebody had this number before, and came with it.
    $taken = rights16_asked($this->scene, [...$mine, 'invited_user_id' => $before->id, 'accepted_at' => $now, 'terms_version' => 1, 'revoked_at' => $now]);
    $other = rights16_asked($this->scene, ['phone_hash' => random_bytes(32), 'phone_last3' => '777']);

    $outcome = ErasureFixtures::outcome(ErasureFixtures::run(ErasureFixtures::due($this->scene->clock, $own)));

    expect($outcome['call_invites'])->toBe(['2 deleted', '1 anonymised (phone_hash,phone_last3)'])
        ->and(CallInvite::query()->whereKey([$waits->id, $back->id])->exists())->toBeFalse()
        ->and($taken->refresh())->phone_hash->toBeNull()->phone_last3->toBeNull()
        ->and($other->refresh())->phone_hash->not->toBeNull()->phone_last3->toBe('777');
});

it('says at a deletion that the consult and what was written beside it stay, and why', function (): void {
    DeletionFixtures::everythingIsBuilt();
    rights16_over($this->scene);
    foreach ([$this->scene->patient, $this->scene->doctorLogin] as $sender) {
        CallMessage::factory()->create(['consult_id' => $this->scene->consultId, 'sender_user_id' => $sender->id, 'body_enc' => 'Metformin', 'sent_at' => $this->scene->clock->now()]);
    }
    $in = CallParticipant::query()->where('call_session_id', $this->scene->session()->id)->count();
    $why = 'kept (part of the health record, retention.health_records.years_after_last_activity, plan-WP-12 decision 48)';

    $request = ErasureFixtures::run(ErasureFixtures::due($this->scene->clock, $this->scene->person));
    $outcome = ErasureFixtures::outcome($request);

    expect($in)->toBeGreaterThan(0)
        ->and($outcome['consults'])->toBe(["1 {$why}"])
        ->and($outcome['call_messages'])->toBe(["2 {$why}"])
        ->and($outcome['call_participants'])->toBe(["{$in} {$why}"])
        // The words themselves stay sealed with the record, and are not in the outcome.
        ->and(CallMessage::query()->pluck('body_enc')->all())->toBe(['Metformin', 'Metformin'])
        ->and((string) $request->outcome_enc)->not->toContain('Metformin');
});

it('stops a deletion while a call runs and while the office has not answered', function (): void {
    $words = fn (): array => array_values(array_intersect(app(PersonDataRegistry::class)->blockersFor($this->scene->person->id), ['open_call']));
    expect($words())->toBe([]);
    $this->scene->talking(15);
    expect($words())->toBe(['open_call']);
    $now = $this->scene->clock->now();
    DB::table('consults')->where('id', $this->scene->consultId)->update(['status' => 'ended', 'ended_at' => $now]);
    expect($words())->toBe(['open_call']);
    // Closing the consult answers nothing about the call.
    DB::table('consults')->where('id', $this->scene->consultId)->update(['status' => 'closed', 'closed_at' => $now, 'checklist_done_at' => $now, 'close_kind' => 'no_prescription', 'closed_by' => $this->scene->doctorLogin->id, 'close_reason_enc' => Crypt::encryptString('Advice was enough')]);
    expect($words())->toBe(['open_call']);
    DB::table('consults')->where('id', $this->scene->consultId)->update(['service_outcome' => 'enough']);

    expect($words())->toBe([]);
});

it('keeps the consult and its lines at a deletion, and takes the numbers of those who were invited', function (): void {
    DeletionFixtures::everythingIsBuilt();
    rights16_over($this->scene);
    CallMessage::factory()->create(['consult_id' => $this->scene->consultId, 'sender_user_id' => $this->scene->patient->id, 'body_enc' => 'Hello', 'sent_at' => $this->scene->clock->now()]);
    $guest = PeopleFixtures::patient('Uncle Kamal')[0];
    $number = ['phone_hash' => random_bytes(32), 'phone_last3' => '123', 'consult_id' => $this->scene->consultId, 'invited_by' => $this->scene->patient->id];
    $came = CallInvite::factory()->create([...$number, 'invited_user_id' => $guest->id, 'accepted_at' => $this->scene->clock->now(), 'terms_version' => 1]);
    CallInvite::factory()->create([...$number, 'phone_hash' => random_bytes(32), 'invited_user_id' => null]);

    $outcome = ErasureFixtures::outcome(ErasureFixtures::run(ErasureFixtures::due($this->scene->clock, $this->scene->person)));
    $kept = '1 kept (part of the health record, retention.health_records.years_after_last_activity, plan-WP-12 decision 48)';

    expect($outcome['consults'])->toBe([$kept])->and($outcome['call_messages'])->toBe([$kept])
        ->and($outcome['call_invites'])->toBe(['1 deleted', '1 anonymised (phone_hash,phone_last3)'])
        ->and(DB::table('call_invites')->pluck('id')->all())->toBe([$came->id])
        ->and((array) DB::table('call_invites')->first(['phone_hash', 'phone_last3']))->toBe(['phone_hash' => null, 'phone_last3' => null])
        ->and(DB::table('call_messages')->count())->toBe(1);
});
