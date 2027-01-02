<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Http\ETag;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Admin\Models\Incident;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Models\Recording;
use App\Modules\Doctors\Models\DutyShift;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\IncidentFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\SupportFixtures;

uses(RefreshDatabase::class);

/*
 * AD-29, looking into an incident (plan-WP-24 decisions 16 and 17): who may read which, step after step with its line, the finding sealed,
 * two at once, and nobody in their own case.
 */

const STEPS24_WORDS = 'The dose in the chat was ten times too high.';

/** @return array<string, mixed> the props of the page of one */
function steps24_one(User $staff, Incident $incident): array
{
    return SupportFixtures::page($staff, steps24_url($staff, $incident));
}

function steps24_url(User $staff, ?Incident $incident = null): string
{
    return ($staff->account_kind === 'doctor' ? '/console' : '/admin').'/incidents'.($incident === null ? '' : "/{$incident->id}");
}

/** @return list<string> the numbers in the list of this login */
function steps24_list(User $staff, string $query = ''): array
{
    return array_column(SupportFixtures::page($staff, steps24_url($staff).$query)['incidents']['data'], 'number');
}

function steps24_do(User $staff, Incident $incident, string $step, array $data = [], ?string $version = null): TestResponse
{
    return SupportFixtures::post($staff, steps24_url($staff, $incident)."/{$step}", ['version' => $version ?? ETag::of('incidents', $incident->id), ...$data]);
}

beforeEach(function (): void {
    $this->clock = SupportFixtures::boot();
    $this->lead = AccessFixtures::staff(['ML'], 'Lina Lead');
    $this->admin = AccessFixtures::staff(['ADM'], 'Nadia Office');
    [$this->patient, $this->person] = PeopleFixtures::patient('Rahima Begum');
    $this->doctor = CalendarFixtures::doctor();
    // The first is a consult of Rahima, the others of somebody else each.
    $this->consult = function (array $values = []): Consult {
        $person = Consult::query()->where('person_id', $this->person->id)->exists() ? Person::factory()->create() : $this->person;

        return Consult::factory()->create(['booking_id' => Booking::factory()->instant()->create(['person_id' => $person->id, 'doctor_id' => $this->doctor])->id, 'person_id' => $person->id, 'doctor_id' => $this->doctor, ...$values]);
    };
    $this->supervisor = function (): array {
        $sup = FlowsFixtures::login(['DOC', 'SUP']);
        $shift = CalendarFixtures::shift([$this->doctor], '2027-01-14 10:00', '2027-01-14 14:00');
        DB::table('doctors')->where('id', DB::table('duty_shift_members')->where('duty_shift_id', $shift)->where('role', 'supervisor')->value('doctor_id'))->update(['user_id' => $sup->id]);

        return [$sup, $shift];
    };
    $this->reported = fn (array $values = []): Incident => IncidentFixtures::reported(['consult_id' => ($this->consult)()->id, 'description_enc' => STEPS24_WORDS, ...$values]);
});

it('goes from the report to its end, each step with its line, and back with a reason', function (): void {
    $incident = ($this->reported)(['severity' => 'moderate', 'category' => 'medication']);
    steps24_do($this->lead, $incident, 'take')->assertSessionHasNoErrors();
    steps24_do($this->admin, $incident, 'note', ['note' => 'The pharmacy was asked.'])->assertSessionHasNoErrors();
    steps24_do($this->lead, $incident, 'action', ['cause' => 'Two units on one screen.', 'actions' => 'One unit alone now.'])->assertSessionHasNoErrors();
    steps24_do($this->admin, $incident, 'close')->assertSessionHasNoErrors();
    $closed = steps24_one($this->lead, $incident);
    steps24_do($this->admin, $incident, 'again', ['note' => 'It happened once more.'])->assertSessionHasNoErrors();
    $open = steps24_one($this->admin, $incident);

    expect($closed)->toMatchArray(['number' => $incident->number, 'state' => 'closed', 'kind' => 'medication', 'severity' => 'moderate', 'words' => STEPS24_WORDS, 'cause' => 'Two units on one screen.',
        'actions' => 'One unit alone now.', 'patient' => 'Rahima Begum', 'investigator' => 'Lina Lead', 'isMine' => true])
        ->and($closed['closedAt'])->not->toBeNull()
        ->and(array_map(fn (array $one): array => [$one['from'], $one['to'], $one['by']], array_slice($closed['events'], 1)))->toBe([
            ['reported', 'investigating', 'Lina Lead'], ['investigating', 'investigating', 'Nadia Office'], ['investigating', 'action_taken', 'Lina Lead'], ['action_taken', 'closed', 'Nadia Office']])
        ->and($closed['events'][2]['note'])->toBe('The pharmacy was asked.')
        // What was found once stays in the history, also when it is found anew.
        ->and($closed['events'][3]['note'])->toContain('Two units on one screen.')->toContain('One unit alone now.')
        ->and($open)->toMatchArray(['state' => 'investigating', 'investigator' => 'Nadia Office', 'closedAt' => null])
        ->and(array_column(AccessFixtures::audits('incident.taken'), 'subject_id'))->toBe([$incident->id]);
});

it('writes the words of each step sealed and in no audit line', function (): void {
    $incident = ($this->reported)();
    steps24_do($this->lead, $incident, 'take');
    steps24_do($this->lead, $incident, 'note', ['note' => 'SECRETWORD in a note']);
    steps24_do($this->lead, $incident, 'action', ['cause' => 'SECRETWORD as the cause', 'actions' => 'SECRETWORD was done']);
    steps24_do($this->lead, $incident, 'close');
    steps24_do($this->lead, $incident, 'again', ['note' => 'SECRETWORD again please']);

    $rows = print_r([DB::table('incidents')->get()->all(), DB::table('incident_events')->get()->all(), DB::table('audit_logs')->get()->all(), DB::table('access_logs')->get()->all()], true);
    expect($rows)->not->toContain('SECRETWORD')->not->toContain('ten times')
        ->and(DB::table('audit_logs')->where('subject_id', $incident->id)->orderBy('occurred_at')->orderBy('id')->pluck('action')->all())
        ->toBe(['incident.taken', 'incident.noted', 'incident.action_taken', 'incident.closed', 'incident.reopened']);
});

it('refuses a step that is not next', function (string $state, string $step): void {
    $values = ['consult_id' => ($this->consult)()->id];
    $incident = match ($state) {
        'reported' => IncidentFixtures::reported($values),
        'investigating' => IncidentFixtures::taken($this->lead, $values),
        'action_taken' => IncidentFixtures::acted($this->lead, $values),
        default => IncidentFixtures::closed($this->lead, $values),
    };
    $before = DB::table('incident_events')->count();
    steps24_do($this->lead, $incident, $step, ['note' => 'A word about it all', 'cause' => 'Something', 'actions' => 'Something'])->assertSessionHasErrors('form');

    expect($incident->refresh()->status)->toBe($state)->and(DB::table('incident_events')->count())->toBe($before)
        // And the page does not offer it.
        ->and(steps24_one($this->lead, $incident)['urls'][$step])->toBeNull();
})->with([['reported', 'action'], ['reported', 'close'], ['reported', 'again'], ['investigating', 'take'], ['investigating', 'close'], ['investigating', 'again'], ['action_taken', 'take'], ['action_taken', 'action'],
    ['action_taken', 'again'], ['closed', 'take'], ['closed', 'note'], ['closed', 'action'], ['closed', 'close']]);

it('asks for the words that a step needs', function (string $step, array $data, string $field): void {
    $incident = $step === 'again' ? IncidentFixtures::closed($this->lead) : IncidentFixtures::taken($this->lead);
    steps24_do($this->lead, $incident, $step, $data)->assertSessionHasErrors($field);
})->with([['note', [], 'note'], ['note', ['note' => str_repeat('a', 2001)], 'note'], ['action', ['actions' => 'Done'], 'cause'], ['action', ['cause' => 'Why'], 'actions'], ['again', ['note' => ' '], 'note']]);

it('lets only the one who has it write the finding, and says who has it', function (): void {
    $incident = IncidentFixtures::taken($this->lead);
    steps24_do($this->admin, $incident, 'action', ['cause' => 'Why', 'actions' => 'What'])->assertSessionHasErrors('form');
    expect(steps24_one($this->admin, $incident))->toMatchArray(['investigator' => 'Lina Lead', 'isMine' => false])
        ->and(steps24_one($this->admin, $incident)['urls']['action'])->toBeNull();

    steps24_do($this->admin, $incident, 'take')->assertSessionHasNoErrors();
    steps24_do($this->admin, $incident, 'action', ['cause' => 'Why', 'actions' => 'What'])->assertSessionHasNoErrors();
});

it('lets whoever has it or a lead say that it turned out worse, never less bad', function (): void {
    $why = 'SECRETWORD: the patient died on Thursday.';
    $incident = ($this->reported)(['severity' => 'moderate']);
    expect(steps24_one($this->lead, $incident))->toMatchArray(['worse' => ['severe', 'death']]);
    steps24_do($this->lead, $incident, 'raise', ['severity' => 'severe', 'note' => $why])->assertSessionHasNoErrors();
    steps24_do($this->admin, $incident, 'raise', ['severity' => 'low', 'note' => $why])->assertSessionHasErrors('form');
    steps24_do($this->admin, $incident, 'raise', ['severity' => 'severe', 'note' => $why])->assertSessionHasErrors('form');
    steps24_do($this->admin, $incident, 'raise', ['severity' => 'bad', 'note' => $why])->assertSessionHasErrors('severity');
    steps24_do($this->admin, $incident, 'raise', ['severity' => 'death', 'note' => 'They died.'])->assertSessionHasErrors('note');
    $page = steps24_one($this->admin, $incident);
    $audits = AccessFixtures::audits('incident.severity_raised');

    expect($page)->toMatchArray(['severity' => 'severe', 'state' => 'reported', 'investigator' => null, 'worse' => ['death']])->and($page['events'])->toHaveCount(2)
        ->and($page['events'][1])->toMatchArray(['from' => 'reported', 'to' => 'reported', 'by' => 'Lina Lead', 'note' => $why, 'worse' => ['from' => 'moderate', 'to' => 'severe']])
        ->and($page['events'][0]['worse'])->toBeNull()
        ->and(array_column($audits, 'subject_id'))->toBe([$incident->id])
        // From what to what stands in the history; the audit line has both hashed, as all that says something about a patient.
        ->and($audits[0]->before)->toContain('severity')->and($audits[0]->after)->toContain('severity')->and(print_r($audits, true))->not->toContain('SECRETWORD')->not->toContain('moderate')
        ->and(print_r(DB::table('incident_events')->get()->all(), true))->not->toContain('SECRETWORD');

    $closed = IncidentFixtures::closed($this->lead, ['severity' => 'low']);
    steps24_do($this->lead, $closed, 'raise', ['severity' => 'death', 'note' => $why])->assertSessionHasErrors('form');
    expect(steps24_one($this->lead, $closed)['urls']['raise'])->toBeNull();

    // Of a patient whose data is deleted nobody says anything new.
    DeletionFixtures::off($this->person);
    DB::table('persons')->where('id', $this->person->id)->update(['erased_at' => now()]);
    steps24_do($this->lead, $incident, 'raise', ['severity' => 'death', 'note' => $why])->assertSessionHasErrors('form');
    expect($incident->refresh()->severity)->toBe('severe')->and(steps24_one($this->lead, $incident)['urls']['raise'])->toBeNull();
});

it('lets a supervisor say so of one of their own shift, once they have it', function (): void {
    [$sup, $shift] = ($this->supervisor)();
    $death = ['severity' => 'death', 'note' => 'The patient died on Thursday.'];
    $own = IncidentFixtures::reported(['severity' => 'low', 'consult_id' => ($this->consult)(['duty_shift_id' => $shift])->id]);
    $other = IncidentFixtures::taken($this->lead, ['severity' => 'low', 'consult_id' => ($this->consult)(['duty_shift_id' => DutyShift::factory()->create()->id])->id]);

    steps24_do($sup, $other, 'raise', $death)->assertNotFound();
    expect(steps24_one($sup, $own)['urls']['raise'])->toBeNull();
    steps24_do($sup, $own, 'raise', $death)->assertSessionHasErrors('form');
    steps24_do($sup, $own, 'take')->assertSessionHasNoErrors();
    steps24_do($sup, $own, 'raise', $death)->assertSessionHasNoErrors();
    expect($own->refresh()->severity)->toBe('death')->and($other->refresh()->severity)->toBe('low');
});

it('gives it to the first of two, and the second sees the name', function (): void {
    $incident = ($this->reported)();
    $shown = steps24_one($this->admin, $incident)['version'];
    steps24_do($this->lead, $incident, 'take', version: $shown)->assertSessionHasNoErrors();
    steps24_do($this->admin, $incident, 'take', version: $shown);

    expect($incident->refresh()->investigator_id)->toBe($this->lead->id)->and(steps24_one($this->admin, $incident)['investigator'])->toBe('Lina Lead');
});

it('shows a supervisor the incidents of their own shift alone, and lets them do all but the end', function (): void {
    [$sup, $shift] = ($this->supervisor)();
    $own = IncidentFixtures::reported(['consult_id' => ($this->consult)(['duty_shift_id' => $shift])->id]);
    $other = IncidentFixtures::reported(['consult_id' => ($this->consult)(['duty_shift_id' => DutyShift::factory()->create()->id])->id]);
    $none = ($this->reported)();

    expect(steps24_list($sup))->toBe([$own->number]);
    foreach ([$other, $none] as $hidden) {
        SupportFixtures::get($sup, steps24_url($sup, $hidden))->assertNotFound();
        steps24_do($sup, $hidden, 'take')->assertNotFound();
    }
    steps24_do($sup, $own, 'take')->assertSessionHasNoErrors();
    steps24_do($sup, $own, 'action', ['cause' => 'Why', 'actions' => 'What'])->assertSessionHasNoErrors();
    expect(steps24_one($sup, $own)['urls'])->toMatchArray(['close' => null, 'again' => null]);
    steps24_do($sup, $own, 'close')->assertForbidden();
    steps24_do($this->lead, $own, 'close')->assertSessionHasNoErrors();
    steps24_do($sup, $own, 'again', ['note' => 'Once more please'])->assertForbidden();

    $taken = IncidentFixtures::taken($this->lead, ['consult_id' => ($this->consult)(['duty_shift_id' => $shift])->id]);
    steps24_do($sup, $taken, 'take')->assertSessionHasErrors('form');
    expect(steps24_one($sup, $taken))->toMatchArray(['investigator' => 'Lina Lead']);
});

it('is shut for whoever has no key', function (string $role): void {
    $staff = AccessFixtures::staff([$role]);
    $incident = ($this->reported)();
    SupportFixtures::get($staff, '/admin/incidents')->assertForbidden();
    SupportFixtures::get($staff, "/admin/incidents/{$incident->id}")->assertForbidden();
    steps24_do($staff, $incident, 'take')->assertForbidden();
})->with(['OPS', 'FIN']);

it('is not there for whoever it is about, with any of their logins, nor for the family', function (string $who): void {
    $consult = ($this->consult)();
    $incident = IncidentFixtures::reported(['consult_id' => $consult->id]);
    $same = function (User $other): void {
        $phone = ['phone_enc' => '+8801712000997', 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, '+8801712000997')];
        $other->forceFill($phone)->save();
        $this->lead->forceFill($phone)->save();
    };
    match ($who) {
        'the doctor of the consult' => $same(User::query()->findOrFail(DB::table('doctors')->where('id', $this->doctor)->value('user_id'))),
        'the patient' => $same($this->patient),
        // The lead has a login as a patient too, and the family is on that phone.
        'their family' => (function () use ($same): void {
            [$mine, $me] = PeopleFixtures::patient('Karim Uddin');
            PeopleFixtures::adult(PeopleFixtures::group($me), $this->person);
            PeopleFixtures::share($this->person, $mine, ['prescriptions']);
            $same($mine);
        })(),
        default => throw new LogicException($who),
    };

    expect(steps24_list($this->lead))->toBe([])->and(steps24_list($this->admin))->toBe([$incident->number]);
    SupportFixtures::get($this->lead, "/admin/incidents/{$incident->id}")->assertNotFound();
    foreach (['take' => [], 'note' => ['note' => 'A word'], 'close' => []] as $step => $data) {
        steps24_do($this->lead, $incident, $step, $data)->assertNotFound();
    }
    expect(DB::table('incident_events')->count())->toBe(1);
})->with(['the doctor of the consult', 'the patient', 'their family']);

it('lets a reporter look into their own report and end it, with a mark, but opens them no recording', function (): void {
    $consult = ($this->consult)();
    Recording::factory()->create(['consult_id' => $consult->id, 'status' => 'ready']);
    $own = IncidentFixtures::taken($this->lead, ['consult_id' => $consult->id, 'reported_by' => $this->lead->id]);
    expect(steps24_one($this->lead, $own)['recording'])->toBeNull();
    steps24_do($this->lead, $own, 'action', ['cause' => 'Why', 'actions' => 'What']);
    steps24_do($this->lead, $own, 'close')->assertSessionHasNoErrors();
    $other = IncidentFixtures::closed($this->admin, ['reported_by' => $this->lead->id]);

    expect(steps24_one($this->admin, $own)['isSelfClosed'])->toBeTrue()->and(steps24_one($this->admin, $other)['isSelfClosed'])->toBeFalse()
        ->and(array_column(SupportFixtures::page($this->admin, '/admin/incidents')['incidents']['data'], 'isSelfClosed', 'number'))->toEqual([$own->number => true, $other->number => false]);
});

it('gives the recording of that consult to whoever looks into it, while it is open, and to nobody else', function (): void {
    $consult = ($this->consult)();
    $recording = Recording::factory()->create(['consult_id' => $consult->id, 'status' => 'ready']);
    $incident = IncidentFixtures::reported(['consult_id' => $consult->id]);
    expect(steps24_one($this->lead, $incident)['recording'])->toBeNull();
    steps24_do($this->lead, $incident, 'take');

    expect(steps24_one($this->lead, $incident)['recording'])->toMatchArray(['open' => "/admin/recordings/{$recording->id}/open", 'close' => "/admin/recordings/{$recording->id}/close"])
        ->and(steps24_one($this->admin, $incident)['recording'])->toBeNull();
    steps24_do($this->lead, $incident, 'action', ['cause' => 'Why', 'actions' => 'What']);
    steps24_do($this->lead, $incident, 'close');
    expect(steps24_one($this->lead, $incident)['recording'])->toBeNull();
});

it('is no door to the record or the prescriptions of the patient, and each reading leaves a line', function (): void {
    $incident = IncidentFixtures::taken($this->lead, ['consult_id' => ($this->consult)()->id]);
    $before = app(PersonAccess::class)->standsBy($this->lead, $this->person->id);
    $page = steps24_one($this->lead, $incident);
    app()->forgetScopedInstances();

    expect($before)->toBeFalse()->and(app(PersonAccess::class)->standsBy($this->lead, $this->person->id))->toBeFalse()
        ->and(json_encode(array_intersect_key($page, array_flip(['words', 'patient', 'doctor', 'events', 'urls', 'listUrl', 'aidsUrl', 'recording', 'caseId']))))->not->toContain($this->person->id)->not->toContain('/people/')->not->toContain('prescription')
        ->and(DB::table('access_logs')->where('person_id', $this->person->id)->where('user_id', $this->lead->id)->get(['subject_type', 'subject_id', 'basis'])->map(fn (object $one): array => (array) $one)->all())
        ->toBe([['subject_type' => 'incidents', 'subject_id' => $incident->id, 'basis' => 'staff_permission']]);
});

it('lists the newest first, also of one second, without a word and a patient', function (): void {
    $numbers = [];
    foreach (range(1, 3) as $ignored) {
        $numbers[] = ($this->reported)(['severity' => 'low'])->number;
    }
    $severe = ($this->reported)(['severity' => 'severe'])->number;
    IncidentFixtures::taken($this->lead);
    $page = SupportFixtures::page($this->lead, '/admin/incidents');

    expect(steps24_list($this->lead, '?filter[severity]=severe'))->toBe([$severe])
        ->and(steps24_list($this->lead, '?filter[state]=reported'))->toBe([$severe, ...array_reverse($numbers)])
        ->and(steps24_list($this->lead, '?filter[waits]=1'))->toBe([$severe])
        ->and(json_encode($page['incidents']))->not->toContain('ten times')->not->toContain('Rahima');
});

it('shows a reporter their own reports with their own words, and nothing of the inquiry', function (): void {
    $office = AccessFixtures::staff(['OPS']);
    $mine = IncidentFixtures::acted($this->lead, ['severity' => 'low', 'reported_by' => $office->id, 'description_enc' => STEPS24_WORDS]);
    ($this->reported)();
    // What the inquiry found later, that it was worse, is not theirs to read either.
    steps24_do($this->lead, $mine, 'raise', ['severity' => 'severe', 'note' => 'The patient came to a hospital.'])->assertSessionHasNoErrors();
    steps24_do($this->lead, $mine, 'raise', ['severity' => 'death', 'note' => 'The patient died on Thursday.'])->assertSessionHasNoErrors();
    $reports = SupportFixtures::page($office, '/admin/incidents/new')['reports'];

    expect($reports)->toHaveCount(1)->and($reports[0])->toMatchArray(['number' => $mine->number, 'words' => STEPS24_WORDS, 'severity' => 'low'])
        ->and(json_encode($reports))->not->toContain('Lina Lead')->not->toContain(IncidentFixtures::CAUSE)->not->toContain('action_taken');
});
