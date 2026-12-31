<?php

declare(strict_types=1);

use App\Core\Audit\AuditContext;
use App\Models\User;
use App\Modules\Accounts\Actions\Family\RemoveDependant;
use App\Modules\Vault\Actions\Alerts\AcknowledgeAlert;
use App\Modules\Vault\Actions\Alerts\EscalateOverdueAlerts;
use App\Modules\Vault\Actions\Alerts\ShowAlertPhone;
use App\Modules\Vault\Actions\Alerts\TakeOverAlert;
use App\Modules\Vault\Actions\Alerts\WriteAlertOutcome;
use App\Modules\Vault\Support\AlertDesk;
use App\Modules\Vault\Support\AlertNotices;
use App\Modules\Vault\Support\AlertOutcome;
use App\Modules\Vault\Support\OpenAlertCount;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\ActingFor;
use Tests\Support\AlertFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\DutyFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\QueueFixtures;
use Tests\Support\RosterFixtures;

/* plan-WP-18 decisions 32 to 34 and 38: who sees an alert, who answers it, and that none is ever forgotten or overwritten. */

beforeEach(function (): void {
    $this->clock = AlertFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient();
    [$this->shift, $this->doctor] = AlertFixtures::duty();
    $this->alert = AlertFixtures::danger($this->user, $this->person);
    $this->as = function (User $user): void {
        app()->forgetScopedInstances();
        app(AuditContext::class)->setActorRole('DUT');
        $this->actingAs($user);
    };
    // What it answered, 'not found' for a 404.
    $this->try = function (User $user, Closure $call): string {
        ($this->as)($user);
        try {
            return AlertFixtures::refused($call) ?? 'ok';
        } catch (NotFoundHttpException) {
            return 'not found';
        }
    };
    $this->take = fn (User $user): string => ($this->try)($user, fn () => app(AcknowledgeAlert::class)->handle($user, $this->alert->id));
    $this->write = fn (User $user, string $outcome, ?string $note = null): string => ($this->try)($user, fn () => app(WriteAlertOutcome::class)->handle($user, $this->alert->id, AlertOutcome::from($outcome), $note));
    $this->takeOver = fn (User $user, User $from): string => ($this->try)($user, fn () => app(TakeOverAlert::class)->handle($user, $this->alert->id, AlertFixtures::doctorId($from)));
    $this->sees = fn (User $user): string => ($this->try)($user, fn () => app(AlertDesk::class)->find($user, $this->alert->id));
    // What the doctor who has the alert reads after the button: the number, whose it is, and whether it is the patient's own.
    $this->number = function (): array {
        ($this->as)($this->doctor);
        $phone = app(ShowAlertPhone::class)->handle($this->doctor, $this->alert->id);

        return [$phone->number, $phone->whose, $phone->isOwn];
    };
    $this->count = function (User $user): ?int {
        app()->forgetScopedInstances();

        return app(OpenAlertCount::class)->for($user);
    };
    // A shift later in the day with a doctor of its own; the first one is over.
    $this->next = function (): User {
        AlertFixtures::endShift($this->shift);
        $doctor = RosterFixtures::doctor(['DUT'], 'Next Doctor');
        QueueFixtures::seats(RosterFixtures::live(RosterFixtures::doctor(['SUP'], 'Next Leader'), [$doctor], '2027-01-15 12:00', '2027-01-15 20:00'), 'available');

        return RosterFixtures::login($doctor);
    };
});

it('is closed to everybody who is not on duty now', function (Closure $who): void {
    $user = $who->call($this);

    expect(($this->sees)($user))->toBe('not found')->and(($this->take)($user))->toBe('not found')->and(($this->count)($user))->toBeNull()
        ->and($this->alert->refresh()->acknowledged_at)->toBeNull();
})->with([
    'the patient' => [fn (): User => $this->user],
    'a doctor without a shift' => [fn (): User => RosterFixtures::login(RosterFixtures::doctor())],
    'a doctor of the shift who has gone off' => [function (): User {
        QueueFixtures::seats($this->shift, 'off');

        return $this->doctor;
    }],
    'a doctor whose shift is over' => [function (): User {
        AlertFixtures::endShift($this->shift);

        return $this->doctor;
    }],
    'a suspended doctor' => [function (): User {
        DB::table('doctors')->where('user_id', $this->doctor->id)->update(['status' => 'suspended', 'is_bookable' => false]);

        return $this->doctor;
    }],
]);

it('is open to a doctor on duty, to the supervisor of the shift, and to a supervisor without a shift once it is escalated', function (): void {
    $leader = DutyFixtures::leader($this->shift);
    $between = RosterFixtures::login(RosterFixtures::doctor(['SUP'], 'Between Shifts'));
    expect([($this->sees)($this->doctor), ($this->sees)($leader), ($this->sees)($between)])->toBe(['ok', 'ok', 'not found'])
        ->and([($this->count)($this->doctor), ($this->count)($leader), ($this->count)($between)])->toBe([1, 1, 0]);

    $this->clock->advance('15 minutes');
    app(EscalateOverdueAlerts::class)->handle();
    expect(($this->sees)($between))->toBe('ok')->and(($this->count)($between))->toBe(1);
});

it('shows another shift that runs at the same time only what is escalated', function (): void {
    $doctor = RosterFixtures::doctor(['DUT'], 'Other Shift');
    QueueFixtures::seats(RosterFixtures::live(RosterFixtures::doctor(['SUP'], 'Other Leader'), [$doctor], '2027-01-15 11:30', '2027-01-15 18:00'), 'available');
    $other = RosterFixtures::login($doctor);
    expect(($this->sees)($other))->toBe('not found');

    $this->clock->advance('15 minutes');
    app(EscalateOverdueAlerts::class)->handle();
    expect(($this->sees)($other))->toBe('ok');
});

it('is taken by one doctor, whose name stands on it', function (): void {
    $second = AlertFixtures::also($this->shift);
    expect(($this->take)($this->doctor))->toBe('ok')->and(($this->take)($second))->toBe('409 already_acknowledged')->and(($this->take)($this->doctor))->toBe('409 already_acknowledged');
    $doctorId = AlertFixtures::doctorId($this->doctor);

    expect($this->alert->refresh()->only(['acknowledged_by', 'assigned_doctor_id']))->toBe(['acknowledged_by' => $doctorId, 'assigned_doctor_id' => $doctorId])
        ->and(DB::table('audit_logs')->where('action', 'vault.alert.acknowledged')->count())->toBe(1);
});

it('marks in the audit log that the doctor stands near the patient', function (bool $isNear): void {
    if ($isNear) {
        DB::update('UPDATE users SET (phone_enc, phone_hash) = (SELECT me.phone_enc, me.phone_hash FROM users me WHERE me.id = ?) WHERE id = ?', [$this->user->id, $this->doctor->id]);
    }
    ($this->take)($this->doctor);
    ($this->write)($this->doctor, 'contacted_patient');

    foreach (['vault.alert.acknowledged', 'vault.alert.outcome'] as $action) {
        expect(json_decode((string) DB::table('audit_logs')->where('action', $action)->sole()->after, true)['is_own_side'])->toBe($isNear);
    }
})->with([true, false]);

it('takes an outcome from the doctor who has it or a supervisor, and tells the patient that a doctor has acted', function (string $outcome, ?string $note): void {
    $second = AlertFixtures::also($this->shift);
    expect(($this->write)($this->doctor, $outcome, $note))->toBe('409 acknowledge_first');
    ($this->take)($this->doctor);

    expect(($this->write)($second, $outcome, $note))->toBe('409 alert_of_another_doctor')->and(($this->write)($this->doctor, $outcome, $note))->toBe('ok')
        ->and(($this->write)($this->doctor, $outcome, $note))->toBe('409 alert_finished')
        ->and($this->alert->refresh()->only(['outcome', 'outcome_note_enc', 'outcome_by']))->toBe(['outcome' => $outcome, 'outcome_note_enc' => $note, 'outcome_by' => $this->doctor->id])
        ->and(AlertFixtures::told(AlertNotices::ANSWERED))->toBe([$this->user->id])->and(AlertFixtures::told(AlertNotices::ESCALATED))->toBe([])
        ->and(($this->count)($this->doctor))->toBe(0);
})->with([['contacted_patient', null], ['advised_emergency', 'Told them to go at once'], ['false_alarm', 'Typed 300 for 30'], ['other', 'Came to the clinic']]);

it('lets the supervisor finish an alert of another doctor', function (): void {
    ($this->take)($this->doctor);

    expect(($this->write)(DutyFixtures::leader($this->shift), 'contacted_patient'))->toBe('ok');
});

it('asks for a note where the outcome says too little without one', function (string $outcome): void {
    ($this->take)($this->doctor);

    expect(($this->write)($this->doctor, $outcome, "  \n"))->toBe('422 alert_note_required')->and($this->alert->refresh()->outcome)->toBeNull();
})->with(['false_alarm', 'other']);

it('stays open when nobody was reached, tells the patient once, and keeps every note', function (): void {
    ($this->take)($this->doctor);
    ($this->write)($this->doctor, 'not_reached', 'Rang three times');
    expect($this->alert->refresh()->only(['outcome', 'escalation']))->toBe(['outcome' => 'not_reached', 'escalation' => 'not_reached'])
        ->and(AlertFixtures::told(AlertNotices::ESCALATED))->toHaveCount(1)->and(AlertFixtures::texted())->toHaveCount(1)->and(($this->count)($this->doctor))->toBe(1);

    $this->clock->advance('40 minutes');
    app(EscalateOverdueAlerts::class)->handle();
    ($this->write)($this->doctor, 'not_reached', 'The neighbour says she is at the hospital');
    $this->clock->advance('10 minutes');
    $second = AlertFixtures::also($this->shift);
    expect(($this->write)($second, 'contacted_patient', 'She is well'))->toBe('ok');

    $alert = $this->alert->refresh();
    expect($alert->only(['outcome', 'outcome_note_enc', 'outcome_by']))->toBe(['outcome' => 'contacted_patient', 'outcome_note_enc' => 'She is well', 'outcome_by' => $second->id])
        ->and(array_column($alert->earlier_outcomes_enc, 'note'))->toBe(['Rang three times', 'The neighbour says she is at the hospital'])
        ->and(array_column($alert->earlier_outcomes_enc, 'by'))->toBe([$this->doctor->id, $this->doctor->id])
        ->and(AlertFixtures::told(AlertNotices::ESCALATED))->toHaveCount(1)->and(AlertFixtures::texted())->toHaveCount(1)->and(AlertFixtures::told(AlertNotices::ANSWERED))->toHaveCount(1)
        ->and(DB::table('audit_logs')->where('action', 'like', 'vault.alert.%')->get()->map(fn (object $line): string => $line->before.$line->after)->implode(' '))->not->toContain('neighbour', 'three times', 'well');
});

it('lets the next shift take over an alert that was taken and forgotten, and keeps who took it first', function (): void {
    ($this->take)($this->doctor);
    $second = AlertFixtures::also($this->shift);
    expect(($this->takeOver)($second, $this->doctor))->toBe('409 cannot_take_over');
    $this->clock->advance('10 minutes');
    $next = ($this->next)();
    $first = AlertFixtures::doctorId($this->doctor);
    $takenAt = $this->alert->refresh()->acknowledged_at;

    expect(($this->count)($next))->toBe(1)->and(($this->write)($next, 'contacted_patient'))->toBe('409 alert_of_another_doctor')
        ->and(($this->takeOver)($next, $second))->toBe('409 already_taken_over')->and(($this->takeOver)($next, $this->doctor))->toBe('ok')
        ->and(($this->takeOver)($next, $this->doctor))->toBe('409 already_taken_over');
    $alert = $this->alert->refresh();
    expect($alert->only(['acknowledged_by', 'assigned_doctor_id']))->toBe(['acknowledged_by' => $first, 'assigned_doctor_id' => AlertFixtures::doctorId($next)])
        ->and($alert->acknowledged_at?->equalTo($takenAt))->toBeTrue()
        // The first doctor is off duty and has it no more.
        ->and(($this->sees)($this->doctor))->toBe('not found')->and(($this->write)($next, 'contacted_patient'))->toBe('ok');
});

it('stays with the doctor who has it until it is finished, also after the shift', function (): void {
    ($this->take)($this->doctor);
    AlertFixtures::endShift($this->shift);
    expect(($this->sees)($this->doctor))->toBe('ok')->and(($this->write)($this->doctor, 'contacted_patient'))->toBe('ok')->and(($this->sees)($this->doctor))->toBe('not found');
});

it('shows the number to the doctor who has the alert and to nobody else, and writes down every look', function (): void {
    $show = fn (User $user): string => ($this->try)($user, fn () => app(ShowAlertPhone::class)->handle($user, $this->alert->id));
    expect($show($this->doctor))->toBe('not found');
    ($this->take)($this->doctor);
    expect($show(AlertFixtures::also($this->shift)))->toBe('not found')->and($show(DutyFixtures::leader($this->shift)))->toBe('not found');

    ($this->as)($this->doctor);
    $phone = app(ShowAlertPhone::class)->handle($this->doctor, $this->alert->id);
    $line = DB::table('audit_logs')->where('action', 'vault.alert.phone_shown')->sole();
    expect([$phone->number, $phone->whose, $phone->isOwn])->toBe([$this->user->refresh()->phone_enc, $this->person->display_name, true])
        ->and((string) $line->after)->not->toContain((string) $phone->number)
        ->and(DB::table('access_logs')->where('person_id', $this->person->id)->where('subject_id', $this->alert->id)->where('basis', 'staff_permission')->count())->toBe(1);
    ($this->write)($this->doctor, 'contacted_patient');
    expect($show($this->doctor))->toBe('not found');
});

it('gives for a child the number of the family manager who typed the value, else of the first who manages the child', function (): void {
    [$father, $fatherPerson] = PeopleFixtures::patient('Abdul Karim');
    PeopleFixtures::adult($group = PeopleFixtures::group($this->person), $fatherPerson);
    $child = PeopleFixtures::dependant($group);
    $this->alert = AlertFixtures::danger($father, $child);
    ($this->take)($this->doctor);
    expect(($this->number)())->toBe([$father->refresh()->phone_enc, 'Abdul Karim', false]);

    DB::table('users')->where('id', $father->id)->update(['phone_enc' => null, 'phone_hash' => null]);
    expect(($this->number)())->toBe([$this->user->refresh()->phone_enc, $this->person->display_name, false]);
    DB::table('users')->where('id', $this->user->id)->update(['phone_enc' => null, 'phone_hash' => null]);
    expect(($this->number)())->toBe([null, null, false]);
});

it('never gives the number or the name of a caregiver, not while the link is live and not after it', function (): void {
    $child = PeopleFixtures::dependant(PeopleFixtures::group($this->person));
    $caregiver = ActingFor::asCaregiver($child, ['vault_all']);
    $this->alert = AlertFixtures::danger($caregiver, $child);
    ($this->take)($this->doctor);
    $manager = [$this->user->refresh()->phone_enc, $this->person->display_name, false];
    expect(($this->number)())->toBe($manager);

    DB::table('access_grants')->where('grantee_id', $caregiver->id)->update(['revoked_at' => now()]);
    expect(($this->number)())->toBe($manager);
    DB::table('users')->where('id', $this->user->id)->update(['phone_enc' => null, 'phone_hash' => null]);
    expect(($this->number)())->toBe([null, null, false]);
});

it('still gives the number of the manager who typed the value when the child was taken out of the family since', function (): void {
    $group = PeopleFixtures::group($this->person);
    $child = PeopleFixtures::dependant($group);
    $this->alert = AlertFixtures::danger($this->user, $child);
    app()->forgetScopedInstances();
    $this->actingAs($this->user);
    DeletionFixtures::steppedUp();
    app(RemoveDependant::class)->handle($this->user, $group->id, $child->id);
    ($this->take)($this->doctor);

    expect(($this->number)())->toBe([$this->user->refresh()->phone_enc, $this->person->display_name, false]);
});

it('does not give the number of somebody who managed the child when they typed the value and has left the family since', function (): void {
    [$aunt, $auntPerson] = PeopleFixtures::patient('Salma Khatun');
    PeopleFixtures::adult($group = PeopleFixtures::group($this->person), $auntPerson);
    $this->alert = AlertFixtures::danger($aunt, PeopleFixtures::dependant($group));
    ($this->take)($this->doctor);
    DB::table('family_members')->where('person_id', $auntPerson->id)->update(['left_at' => now()]);

    expect(($this->number)())->toBe([$this->user->refresh()->phone_enc, $this->person->display_name, false]);
});
