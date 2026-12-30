<?php

declare(strict_types=1);

use App\Core\Http\ListQuery;
use App\Core\Notify\Models\Notification;
use App\Models\User;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\PrivacyRule;
use App\Modules\DoctorPortal\Models\DoctorChat;
use App\Modules\DoctorPortal\Models\DoctorChatMessage;
use App\Modules\Prescriptions\Reads\WaitingReports;
use Database\Factories\Prescriptions\IngredientFactory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ActingFor;
use Tests\Support\MessageFixtures;
use Tests\Support\PagesContract;
use Tests\Support\PeopleFixtures;
use Tests\Support\RxFixtures;
use Tests\Support\VaultFixtures;

/*
 * A report after a consult (plan-WP-17 decision 39): free, until the window of the consult ends, papers of the record and a note; the doctor of
 * that consult answers once in writing or offers a visit. Nobody else learns of it, and nothing is booked or paid.
 */

beforeEach(function (): void {
    $this->clock = RxFixtures::bootWithRoles();
    Queue::fake();
    RxFixtures::rules(['paracetamol']);
    IngredientFactory::named('paracetamol');
    [$this->user, $this->person] = PeopleFixtures::patient();
    [$this->consult, $this->doctor] = RxFixtures::writing(person: $this->person);
    $this->paper = RxFixtures::signed($this->consult);
    $this->consult->refresh();
    $this->report = VaultFixtures::item($this->person, ['title' => 'Blood test of Friday']);
    $this->address = "/app/consults/{$this->consult->id}/report";
    $this->send = function (User $who, array $papers, ?string $note = null, ?string $key = null) {
        PeopleFixtures::web($who);

        return RxFixtures::post($this->address, ['papers' => $papers, 'note' => $note], $key);
    };
    $this->answer = function (User $doctor, array $data) {
        RxFixtures::freshLogin($doctor);

        return RxFixtures::post('/console/reports/'.DoctorChat::query()->sole()->id.'/answer', $data);
    };
    $this->desk = function (User $doctor, string $below = '') {
        RxFixtures::freshLogin($doctor);

        return test()->get('/console/reports'.$below);
    };
    $this->told = fn (string $key): array => Notification::query()->where('template_key', $key)->orderBy('id')->pluck('user_id')->all();
});

it('sends papers and a note to the doctor of the consult, for nothing, open to that doctor until the window ends', function (): void {
    $sent = ($this->send)($this->user, [$this->report->id], 'The fever is back')->assertCreated();
    $chat = DoctorChat::query()->sole();
    $grant = AccessGrant::query()->where('item_id', $this->report->id)->sole();

    expect($sent->json('url'))->toBe("/app/reports/{$chat->id}")
        ->and($chat->only(['person_id', 'origin', 'consult_id', 'fee_taka', 'status', 'assigned_doctor_id', 'checkout_id']))->toBe([
            'person_id' => $this->person->id, 'origin' => 'report_followup', 'consult_id' => $this->consult->id, 'fee_taka' => 0, 'status' => 'assigned',
            'assigned_doctor_id' => $this->consult->doctor_id, 'checkout_id' => null,
        ])
        ->and($chat->sla_due_at->diffInHours($chat->created_at, true))->toEqual(48.0)
        ->and(DoctorChatMessage::query()->whereNotNull('file_id')->pluck('file_id')->all())->toBe([$this->report->file_id])
        ->and($grant->valid_until->equalTo($this->consult->followup_window_until))->toBeTrue()
        ->and(($this->told)('prescription.report_sent'))->toBe([$this->doctor->id])
        // One notice, not a second one that papers were shared.
        ->and(Notification::query()->where('user_id', $this->doctor->id)->count())->toBe(1)
        ->and(DB::table('checkouts')->count())->toBe(0);
});

it('shows the doctor the papers and the note, and the patient the answer with name and number', function (): void {
    ($this->send)($this->user, [$this->report->id], 'The fever is back')->assertCreated();
    $id = DoctorChat::query()->sole()->id;
    $contract = new PagesContract(['types/prescriptions-report.d.ts']);

    $list = ($this->desk)($this->doctor)->assertOk()->viewData('page')['props']['reports'];
    $list = json_decode((string) json_encode($list), true)['data'];
    $page = json_decode((string) json_encode(($this->desk)($this->doctor, "/{$id}")->assertOk()->viewData('page')), true)['props'];
    expect(array_column($list, 'name'))->toBe([$this->person->display_name])
        ->and($contract->mismatches('RxWaitingReport', $list[0]))->toBe([])
        ->and($contract->mismatches('RxReport', $page['report']))->toBe([])
        ->and(array_column($page['report']['papers'], 'title'))->toBe(['Blood test of Friday'])
        ->and(array_column($page['report']['notes'], 'text'))->toBe(['The fever is back'])
        ->and($page['answerUrl'])->toBe("/console/reports/{$id}/answer");
    $this->get($page['report']['papers'][0]['url'])->assertOk();

    ($this->answer)($this->doctor, ['text' => 'The blood is fine. Go on as before.', 'offersVisit' => false])->assertNoContent();
    PeopleFixtures::web($this->user);
    [, $own] = PeopleFixtures::page("/app/reports/{$id}");
    $doctor = DB::table('doctors')->where('id', $this->consult->doctor_id)->first();
    expect($contract->mismatches('RxReport', $own['report']))->toBe([])
        ->and($own['report']['answer'])->toBe(['text' => 'The blood is fine. Go on as before.', 'doctor' => trim("{$doctor->title} {$doctor->full_name}"), 'number' => $doctor->bmdc_number])
        ->and([$own['report']['offersVisit'], $own['moreUrl']])->toBe([false, null])
        ->and(($this->told)('prescription.report_answered'))->toBe([$this->user->id]);
});

it('offers a visit without a word, books nothing, and takes one answer only', function (): void {
    ($this->send)($this->user, [$this->report->id])->assertCreated();
    $bookings = DB::table('bookings')->count();
    ($this->answer)($this->doctor, ['text' => null, 'offersVisit' => false])->assertUnprocessable();
    ($this->answer)($this->doctor, ['text' => null, 'offersVisit' => true])->assertNoContent();
    ($this->answer)($this->doctor, ['text' => 'Something else', 'offersVisit' => false])->assertConflict();

    PeopleFixtures::web($this->user);
    [, $own] = PeopleFixtures::page('/app/reports/'.DoctorChat::query()->sole()->id);
    expect([$own['report']['answer'], $own['report']['offersVisit']])->toBe([null, true])
        ->and(DB::table('bookings')->count())->toBe($bookings);
});

it('takes more papers until the answer, in the same report, and never the same paper twice', function (): void {
    ($this->send)($this->user, [$this->report->id])->assertCreated();
    $second = VaultFixtures::item($this->person, ['title' => 'X-ray']);
    ($this->send)($this->user, [$this->report->id, $second->id])->assertCreated();
    // All of it was sent before: nobody is told a third time.
    ($this->send)($this->user, [$second->id])->assertCreated();

    expect(DoctorChat::query()->count())->toBe(1)
        ->and(DoctorChatMessage::query()->pluck('file_id')->sort()->values()->all())->toBe(collect([$this->report->file_id, $second->file_id])->sort()->values()->all())
        ->and(($this->told)('prescription.report_sent'))->toBe([$this->doctor->id, $this->doctor->id]);

    ($this->answer)($this->doctor, ['text' => 'Fine', 'offersVisit' => false])->assertNoContent();
    ($this->send)($this->user, [VaultFixtures::item($this->person)->id])->assertConflict();
    expect(DoctorChatMessage::query()->whereNotNull('file_id')->count())->toBe(2);
});

it('writes nothing when a paper cannot be shared, and no paper is no report', function (): void {
    $stranger = VaultFixtures::item(PeopleFixtures::patient('Kamal Hossain')[1]);
    expect(($this->send)($this->user, [$this->report->id, $stranger->id])->status())->toBeGreaterThanOrEqual(400);
    ($this->send)($this->user, [])->assertUnprocessable();

    expect([DoctorChat::query()->count(), DoctorChatMessage::query()->count(), AccessGrant::query()->where('item_id', $this->report->id)->count()])->toBe([0, 0, 0]);
});

it('ends with the window of the consult, to the second', function (): void {
    $left = (int) $this->clock->now()->diffInSeconds($this->consult->followup_window_until, true);
    $this->clock->advance(($left - 60).' seconds');
    PeopleFixtures::web($this->user);
    [, $page] = PeopleFixtures::page($this->address);
    expect($page['until'])->not->toBeNull();

    $this->clock->advance('61 seconds');
    PeopleFixtures::web($this->user);
    [, $page] = PeopleFixtures::page($this->address);
    [, $paper] = PeopleFixtures::page("/app/prescriptions/{$this->paper->id}");
    expect([$page['until'], $paper['reportUrl']])->toBe([null, null]);
    ($this->send)($this->user, [$this->report->id])->assertConflict();
    expect(DoctorChat::query()->count())->toBe(0);
});

it('does not move a window that has begun when the setting changes', function (): void {
    $until = $this->consult->followup_window_until;
    MessageFixtures::setting('followup.report_window_days', 3);
    $this->clock->advance('5 days');
    ($this->send)($this->user, [$this->report->id])->assertCreated();

    expect($this->consult->fresh()->followup_window_until->equalTo($until))->toBeTrue()
        ->and(AccessGrant::query()->where('item_id', $this->report->id)->sole()->valid_until->equalTo($until))->toBeTrue();
});

it('is there for a manager of the family, and a 404 for everybody else', function (string $who, bool $isIn): void {
    $reader = match ($who) {
        'own' => $this->user,
        'caregiver' => ActingFor::asCaregiver($this->person, ['prescriptions', 'consults', 'vault_all']),
        'shared' => (function (): User {
            [$adult, $record] = PeopleFixtures::patient('Karim Uddin', '1985-01-01');
            PeopleFixtures::adult(PeopleFixtures::group($this->person), $record, manages: false);
            PeopleFixtures::share($this->person, $adult, ['prescriptions', 'vault_all']);

            return $adult;
        })(),
        'stranger' => PeopleFixtures::patient('Kamal Hossain')[0],
    };
    expect(($this->send)($reader, [$this->report->id])->status())->toBe($isIn ? 201 : 404);
    if (! $isIn) {
        ($this->send)($this->user, [$this->report->id])->assertCreated();
    }
    PeopleFixtures::web($reader);
    expect(PeopleFixtures::visit($this->address)->status())->toBe($isIn ? 200 : 404)
        ->and(PeopleFixtures::visit('/app/reports/'.DoctorChat::query()->sole()->id)->status())->toBe($isIn ? 200 : 404)
        ->and(PeopleFixtures::visit('/app/reports/'.fake()->uuid())->status())->toBe(404);
})->with([['own', true], ['caregiver', false], ['shared', false], ['stranger', false]]);

it('lets a manager of the family send for a child, read it and hear of the answer, and nobody who only helps', function (): void {
    $child = PeopleFixtures::dependant(PeopleFixtures::group($this->person));
    $caregiver = ActingFor::asCaregiver($child, ['prescriptions', 'consults', 'vault_all']);
    [$consult, $doctor] = RxFixtures::writing(person: $child);
    $paper = RxFixtures::signed($consult);
    $this->address = "/app/consults/{$consult->id}/report";
    // A manager sees what is hidden as well, with a mark (plan-WP-08): hiding the consult from them changes nothing here.
    PrivacyRule::factory()->create(['person_id' => $child->id, 'item_type' => 'consult', 'item_id' => $consult->id, 'hidden_from_user_id' => $this->user->id]);
    PeopleFixtures::web($this->user);
    expect(PeopleFixtures::page("/app/prescriptions/{$paper->id}")[1]['reportUrl'])->toBe($this->address);
    ($this->send)($this->user, [VaultFixtures::item($child)->id])->assertCreated();
    $report = '/app/reports/'.DoctorChat::query()->sole()->id;
    expect(PeopleFixtures::visit($report)->status())->toBe(200);

    PeopleFixtures::web($caregiver);
    expect(PeopleFixtures::page("/app/prescriptions/{$paper->id}")[1]['reportUrl'])->toBeNull()
        ->and(PeopleFixtures::visit($report)->status())->toBe(404);
    ($this->answer)($doctor, ['text' => 'Fine', 'offersVisit' => false])->assertNoContent();
    expect(($this->told)('prescription.report_answered'))->toBe([$this->user->id]);
});

it('is for the doctor of the consult alone, until the answer and as long as this patient may be read', function (): void {
    ($this->send)($this->user, [$this->report->id])->assertCreated();
    $id = DoctorChat::query()->sole()->id;
    $other = RxFixtures::writing()[1];
    expect([($this->desk)($other, "/{$id}")->status(), ($this->answer)($other, ['text' => 'Mine', 'offersVisit' => false])->status()])->toBe([404, 404])
        ->and(json_decode((string) json_encode(($this->desk)($other)->assertOk()->viewData('page')), true)['props']['reports']['data'])->toBe([]);

    // Behind the fourteen days of reading.
    $this->clock->advance('20 days');
    ($this->desk)($this->doctor, "/{$id}")->assertOk();
    ($this->answer)($this->doctor, ['text' => 'Late, but here', 'offersVisit' => false])->assertNoContent();
    ($this->desk)($this->doctor, "/{$id}")->assertNotFound();
});

it('gives the office what nobody has answered in time, without a word of it', function (): void {
    ($this->send)($this->user, [$this->report->id], 'A private word')->assertCreated();
    $late = fn (): array => app(WaitingReports::class)->forOffice(ListQuery::from(Request::create('/')))->data;
    $this->clock->advance('47 hours 59 minutes');
    expect($late())->toBe([]);
    $this->clock->advance('1 minute');
    $rows = $late();

    expect(array_column($rows, 'name'))->toBe([$this->person->display_name])->and(array_column($rows, 'isLate'))->toBe([true])
        ->and((string) json_encode($rows))->not->toContain('private word')->not->toContain('Blood test');
    ($this->answer)($this->doctor, ['text' => 'Fine', 'offersVisit' => false])->assertNoContent();
    expect($late())->toBe([]);
});

it('answers the same press once', function (): void {
    $key = fake()->uuid();
    ($this->send)($this->user, [$this->report->id], 'Once', $key)->assertCreated();
    ($this->send)($this->user, [$this->report->id], 'Once', $key)->assertCreated();

    expect(DoctorChatMessage::query()->where('sender_side', 'patient')->count())->toBe(2)->and(($this->told)('prescription.report_sent'))->toHaveCount(1);
});
