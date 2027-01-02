<?php

declare(strict_types=1);

use App\Core\Audit\AuditContext;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Admin\Actions\Incidents\ReportIncident;
use App\Modules\Admin\Models\Incident;
use App\Modules\Admin\Support\CasesOfRecordings;
use App\Modules\Admin\Support\IncidentKind;
use App\Modules\Admin\Support\IncidentSeverity;
use App\Modules\Admin\Support\ReviewRefused;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Enums\CaseKind;
use App\Modules\Calls\Models\Consult;
use App\Modules\Doctors\Models\Doctor;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\AlertFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\IncidentFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\QueueFixtures;
use Tests\Support\RosterFixtures;

/*
 * Something went wrong with somebody's care (plan-WP-19 decision 26, FR-ADM-10): any of the staff writes it down. The words are sealed, the
 * consult is one of the reporter's own, and writing it opens nothing. WP-24 builds the log on this.
 */

const INCIDENT_WORDS = 'The dose in the chat was ten times too high.';

beforeEach(function (): void {
    AlertFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient('Rahima Begum');
    [$this->shift, $this->doctor] = AlertFixtures::duty();
    $this->consult = fn (array $values = []): Consult => Consult::factory()->create(['booking_id' => Booking::factory()->instant()->create(['person_id' => $this->person->id, 'doctor_id' => $values['doctor_id'] ?? null])->id, 'person_id' => $this->person->id, 'doctor_id' => null, ...$values]);
    $this->own = fn (): Consult => ($this->consult)(['doctor_id' => AlertFixtures::doctorId($this->doctor)]);
    $this->report = function (User $by, ?string $consultId = null, string $words = INCIDENT_WORDS): Incident {
        app('auth')->forgetGuards();
        app()->forgetScopedInstances();
        $this->actingAs($by);
        app(AuditContext::class)->setActorRole('DUT');

        return app(ReportIncident::class)->handle($by, IncidentKind::Medication, IncidentSeverity::NearMiss, $words, $consultId);
    };
    $this->rows = fn (): array => [Incident::query()->count(), DB::table('incident_events')->count()];
});

it('writes the incident with its first event, the words sealed, and a line in the audit log without them', function (): void {
    $consult = ($this->own)();
    $incident = ($this->report)($this->doctor, $consult->id, '  '.INCIDENT_WORDS.'  ');

    expect($incident->number)->toMatch('/^IN-2027-\d{6}$/')
        ->and($incident->only(['reported_by', 'consult_id', 'person_id', 'severity', 'category', 'status', 'description_enc']))->toBe(['reported_by' => $this->doctor->id, 'consult_id' => $consult->id,
            'person_id' => $this->person->id, 'severity' => 'near_miss', 'category' => 'medication', 'status' => 'reported', 'description_enc' => INCIDENT_WORDS])
        ->and((array) DB::table('incident_events')->where('incident_id', $incident->id)->sole(['from_status', 'to_status', 'by_user_id', 'note_enc']))
        ->toBe(['from_status' => null, 'to_status' => 'reported', 'by_user_id' => $this->doctor->id, 'note_enc' => null])
        ->and((string) DB::table('incidents')->value('description_enc'))->not->toContain('dose')
        ->and(DB::table('audit_logs')->where('action', 'incident.reported')->where('subject_id', $incident->id)->count())->toBe(1)
        ->and((string) DB::table('audit_logs')->where('action', 'incident.reported')->value('after'))->not->toContain('dose')->not->toContain($this->person->id);
});

it('gives every incident a number of its own', function (): void {
    expect(($this->report)($this->doctor)->number)->not->toBe(($this->report)($this->doctor)->number);
});

it('takes one without a consult, and names nobody then', function (): void {
    expect(($this->report)($this->doctor)->only(['consult_id', 'person_id']))->toBe(['consult_id' => null, 'person_id' => null]);
});

it('takes only a consult that is the reporter\'s to name', function (string $answer, Closure $arrange): void {
    [$by, $consultId] = $arrange->call($this);
    try {
        ($this->report)($by, $consultId);
        $got = 'ok';
    } catch (NotFoundHttpException) {
        $got = 'not found';
    }

    expect($got)->toBe($answer)->and(($this->rows)())->toBe($answer === 'ok' ? [1, 1] : [0, 0]);
})->with([
    'of another doctor' => ['not found', fn (): array => [$this->doctor, ($this->consult)(['doctor_id' => RosterFixtures::doctor(['DUT'], 'Other')->id])->id]],
    'of the shift, by a duty doctor' => ['not found', fn (): array => [$this->doctor, ($this->consult)(['duty_shift_id' => $this->shift->id])->id]],
    'of the shift, by its supervisor' => ['ok', function (): array {
        $leader = Doctor::query()->findOrFail(DB::table('duty_shift_members')->where('duty_shift_id', $this->shift->id)->where('role', 'supervisor')->value('doctor_id'));

        return [QueueFixtures::login($leader), ($this->consult)(['duty_shift_id' => $this->shift->id])->id];
    }],
    'of the shift of another day, by the supervisor of today' => ['not found', function (): array {
        $other = RosterFixtures::live(RosterFixtures::doctor(['SUP'], 'Leader Of Tomorrow'), [RosterFixtures::doctor(['DUT'], 'Tomorrow')], '2027-01-16 11:00', '2027-01-16 17:00');
        $leader = Doctor::query()->findOrFail(DB::table('duty_shift_members')->where('duty_shift_id', $this->shift->id)->where('role', 'supervisor')->value('doctor_id'));

        return [QueueFixtures::login($leader), ($this->consult)(['duty_shift_id' => $other->id])->id];
    }],
    'any, by the medical lead' => ['ok', fn (): array => [FactorsFixtures::user(['ML'], kind: 'staff'), ($this->consult)()->id]],
    'any, by an office worker' => ['not found', fn (): array => [FactorsFixtures::user(['OPS'], kind: 'staff'), ($this->consult)()->id]],
    'that is not there' => ['not found', fn (): array => [FactorsFixtures::user(['ML'], kind: 'staff'), (string) Str::uuid7()]],
    'that is no id' => ['not found', fn (): array => [$this->doctor, 'abc']],
]);

it('is not for a patient, and not for finance', function (): void {
    expect(fn () => ($this->report)($this->user))->toThrow(AuthorizationException::class)
        ->and(fn () => ($this->report)(FactorsFixtures::user(['FIN'], kind: 'staff')))->toThrow(AuthorizationException::class)
        ->and(($this->rows)())->toBe([0, 0]);
});

it('asks for words, and not for a book', function (string $words): void {
    expect(fn () => ($this->report)($this->doctor, null, $words))->toThrow(ReviewRefused::class)->and(($this->rows)())->toBe([0, 0]);
})->with(['none' => ['   '], 'too few' => ['too short'], 'too many' => [str_repeat('ক', 2001)]]);

it('writes nothing about a patient whose data is deleted', function (): void {
    $consult = ($this->own)();
    Person::query()->whereKey($this->person->id)->update(['erased_at' => now()]);

    expect(fn () => ($this->report)($this->doctor, $consult->id))->toThrow(ReviewRefused::class)->and(($this->rows)())->toBe([0, 0]);
});

it('opens nothing for its writer, and the recording for whoever looks into it', function (): void {
    $consult = ($this->own)();
    $incident = ($this->report)($lead = FactorsFixtures::user(['ML'], kind: 'staff'), $consult->id);
    IncidentFixtures::step($incident, 'investigating', $lead, ['investigator_id' => $lead->id]);
    $isOpen = fn (User $reader): bool => app(CasesOfRecordings::class)->isOpenFor($reader, $consult->id, CaseKind::Incident, $incident->id);

    expect($isOpen($lead))->toBeFalse();
    $other = FactorsFixtures::user(['ML'], kind: 'staff');
    expect($isOpen($other))->toBeFalse();
    IncidentFixtures::step($incident, 'investigating', $other, ['investigator_id' => $other->id]);
    expect($isOpen($other))->toBeTrue();
});
