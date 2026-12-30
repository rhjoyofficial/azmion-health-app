<?php

declare(strict_types=1);

use App\Core\Notify\MessageAbout;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Models\Notification;
use App\Modules\Accounts\Actions\Access\HideItem;
use App\Modules\Accounts\Support\HiddenItemType;
use App\Modules\Vault\Actions\Alerts\AcknowledgeAlert;
use App\Modules\Vault\Actions\Alerts\EscalateOverdueAlerts;
use App\Modules\Vault\Actions\Alerts\ShowPatientAlert;
use App\Modules\Vault\Events\CriticalAlertEscalated;
use App\Modules\Vault\Models\CriticalAlert;
use App\Modules\Vault\Support\AlertNotices;
use App\Modules\Vault\Support\AlertReceivers;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\ActingFor;
use Tests\Support\AlertFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RosterFixtures;

/* plan-WP-18 decisions 35 and 36: what happens when nobody answers, and how the patient hears of it. */

beforeEach(function (): void {
    $this->clock = AlertFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient();
    $this->run = function (): int {
        app()->forgetScopedInstances();

        return app(EscalateOverdueAlerts::class)->handle();
    };
    $this->why = fn (CriticalAlert $alert): ?string => $alert->refresh()->escalation;
});

it('escalates at the minute, and once', function (): void {
    Event::fake([CriticalAlertEscalated::class]);
    AlertFixtures::duty();
    $alert = AlertFixtures::danger($this->user, $this->person);
    $this->clock->advance('14 minutes 59 seconds');
    expect(($this->run)())->toBe(0)->and(($this->why)($alert))->toBeNull();

    $this->clock->advance('1 second');
    expect(($this->run)())->toBe(1)->and(($this->run)())->toBe(0)->and(($this->why)($alert))->toBe('not_acknowledged')
        ->and(AlertFixtures::told(AlertNotices::ESCALATED))->toBe([$this->user->id])->and(AlertFixtures::texted())->toBe([$this->user->id]);
    Event::assertDispatchedTimes(CriticalAlertEscalated::class, 1);
});

it('escalates an alert that a doctor took and forgot, at its own minute', function (): void {
    [, $doctor] = AlertFixtures::duty();
    $alert = AlertFixtures::danger($this->user, $this->person);
    $this->clock->advance('1 minute');
    app(AcknowledgeAlert::class)->handle($doctor, $alert->id);
    $this->clock->advance('29 minutes 59 seconds');
    expect(($this->run)())->toBe(0);
    $this->clock->advance('1 second');

    expect(($this->run)())->toBe(1)->and(($this->run)())->toBe(0)->and(($this->why)($alert))->toBe('no_outcome')->and(AlertFixtures::texted())->toHaveCount(1);
});

it('escalates everything that is due after the clock stood still', function (): void {
    AlertFixtures::duty();
    foreach (range(1, 3) as $n) {
        AlertFixtures::danger(...PeopleFixtures::patient("Patient {$n}"));
    }
    $this->clock->advance('3 hours');

    expect(($this->run)())->toBe(3);
});

it('sends one SMS for five values at night, each of which is an alert of its own', function (): void {
    foreach ([['glucose', '30'], ['pulse', '180'], ['oxygen', '70'], ['systolic', '220'], ['temperature', '106']] as [$code, $number]) {
        AlertFixtures::type($this->user, $this->person, AlertFixtures::value($code, $number));
        $this->clock->advance('2 minutes');
    }
    expect(CriticalAlert::query()->where('escalation', 'no_shift')->count())->toBe(5)
        ->and(AlertFixtures::told(AlertNotices::ESCALATED))->toHaveCount(5)->and(AlertFixtures::texted())->toHaveCount(1)
        ->and(CriticalAlert::query()->whereNotNull('patient_sms_at')->count())->toBe(1);

    // The window counts from the SMS.
    $this->clock->advance('5 minutes');
    AlertFixtures::danger($this->user, $this->person, '40');
    expect(AlertFixtures::texted())->toHaveCount(2);
});

it('sends an SMS of its own for a second danger that is answered by nobody either', function (int $minutes): void {
    AlertFixtures::duty();
    AlertFixtures::danger($this->user, $this->person);
    $this->clock->advance("{$minutes} minutes");
    AlertFixtures::type($this->user, $this->person, AlertFixtures::value('pulse', '180'));
    $this->clock->advance((15 - $minutes).' minutes');
    expect(($this->run)())->toBe(1)->and(AlertFixtures::texted())->toHaveCount(1);
    $this->clock->advance("{$minutes} minutes");

    expect(($this->run)())->toBe(1)->and(AlertFixtures::texted())->toHaveCount(2);
})->with([8, 1]);

it('sends one SMS for two values of one save, and two notices in the app', function (): void {
    AlertFixtures::duty();
    AlertFixtures::type($this->user, $this->person, AlertFixtures::value('glucose', '30'), AlertFixtures::value('pulse', '180'));
    $this->clock->advance('15 minutes');

    expect(($this->run)())->toBe(2)->and(AlertFixtures::texted())->toHaveCount(1)->and(AlertFixtures::told(AlertNotices::ESCALATED))->toHaveCount(2)
        ->and(CriticalAlert::query()->whereNotNull('patient_sms_at')->count())->toBe(1);
});

it('tells everybody who answers for a child, and the caregiver who typed the value', function (): void {
    $group = PeopleFixtures::group($this->person);
    [$father, $fatherPerson] = PeopleFixtures::patient('Abdul Karim');
    PeopleFixtures::adult($group, $fatherPerson);
    [$aunt, $auntPerson] = PeopleFixtures::patient('Salma Khatun');
    PeopleFixtures::adult($group, $auntPerson, manages: false);
    $child = PeopleFixtures::dependant($group);
    $caregiver = ActingFor::asCaregiver($child, ['vault_all']);
    ActingFor::asCaregiver($child, ['vault_all']);
    AlertFixtures::danger($caregiver, $child);

    expect(AlertFixtures::told(AlertNotices::ESCALATED))->toEqualCanonicalizing([$this->user->id, $father->id, $caregiver->id])
        ->and(AlertFixtures::texted())->toEqualCanonicalizing([$this->user->id, $father->id, $caregiver->id]);
});

it('says nothing to a caregiver whose link has ended since', function (): void {
    AlertFixtures::duty();
    $caregiver = ActingFor::asCaregiver($this->person, ['vault_all']);
    AlertFixtures::danger($caregiver, $this->person);
    DB::table('access_grants')->where('grantee_id', $caregiver->id)->update(['revoked_at' => now()]);
    $this->clock->advance('15 minutes');
    ($this->run)();

    expect(AlertFixtures::told(AlertNotices::ESCALATED))->toBe([$this->user->id]);
});

it('tells the caregiver whose value joined the alert of another, and shows them their own value where the first one is hidden from them', function (bool $isHidden): void {
    AlertFixtures::duty();
    $alert = AlertFixtures::danger($this->user, $this->person, '30');
    $caregiver = ActingFor::asCaregiver($this->person, ['vault_all']);
    if ($isHidden) {
        app(HideItem::class)->handle($this->user, $this->person->id, HiddenItemType::Observation->value, $alert->observation_id, $caregiver->id);
    }
    expect(AlertFixtures::danger($caregiver, $this->person, '35')->id)->toBe($alert->id);
    $this->clock->advance('15 minutes');
    ($this->run)();
    app()->forgetScopedInstances();
    $page = app(ShowPatientAlert::class);

    expect(AlertFixtures::told(AlertNotices::ESCALATED))->toEqualCanonicalizing([$this->user->id, $caregiver->id])
        ->and(app(AlertReceivers::class)->mayStillHear($caregiver->id, $this->person->id, new MessageAbout(AlertReceivers::ABOUT, $alert->id)))->toBeTrue()
        ->and($page->handle($caregiver, $this->person->id, $alert->id)->value->number)->toBe($isHidden ? '35' : '30')
        ->and($page->waiting($caregiver, $this->person->id))->toBe($alert->id)
        ->and($page->handle($this->user, $this->person->id, $alert->id)->value->number)->toBe('30');
})->with(['they see both values' => false, 'the first one is hidden from them' => true]);

it('says no word about health in the SMS and in the notices', function (): void {
    AlertFixtures::danger($this->user, $this->person);
    $sms = MessageLog::query()->where('template_key', AlertNotices::ESCALATED)->sole();
    $notice = Notification::query()->where('template_key', AlertNotices::ESCALATED)->sole();

    expect($notice->person_id)->toBe($this->person->id)->and($notice->data)->toMatchArray(['type' => 'critical_alert'])
        ->and(json_encode([$notice->title, $notice->body_enc, $sms->getAttributes()], JSON_UNESCAPED_UNICODE))->not->toContain('30', 'lucose', 'ugar', 'সুগার', $this->person->display_name);
});

it('never takes the escalation back when a message fails, and says to the doctors when nobody was told', function (Closure $break, int $told, int $texted): void {
    AlertFixtures::duty();
    $alert = AlertFixtures::danger($this->user, $this->person);
    $break->call($this);
    $this->clock->advance('15 minutes');

    expect(($this->run)())->toBe(1)->and(($this->why)($alert))->toBe('not_acknowledged')
        ->and(AlertFixtures::told(AlertNotices::ESCALATED))->toHaveCount($told)->and(AlertFixtures::texted())->toHaveCount($texted)
        ->and($alert->nobody_told_at === null)->toBe($told > 0)->and($alert->patient_sms_at === null)->toBe($texted === 0)
        ->and(DB::table('audit_logs')->where('action', 'vault.alert.nobody_told')->count())->toBe($told > 0 ? 0 : 1);
})->with([
    'no text at all' => [fn () => DB::table('notification_templates')->where('key', AlertNotices::ESCALATED)->update(['status' => 'retired']), 0, 0],
    'no text for the SMS' => [fn () => DB::table('notification_templates')->where('key', AlertNotices::ESCALATED)->where('channel', 'sms')->update(['status' => 'retired']), 1, 0],
]);

it('says that nobody was told when a child has nobody any more', function (): void {
    AlertFixtures::duty();
    $child = PeopleFixtures::dependant(PeopleFixtures::group($this->person));
    $alert = AlertFixtures::danger($this->user, $child);
    DB::table('family_members')->where('person_id', $child->id)->update(['left_at' => now()]);
    $this->clock->advance('15 minutes');

    expect(($this->run)())->toBe(1)->and($alert->refresh()->nobody_told_at)->not->toBeNull()->and($alert->patient_sms_at)->toBeNull();
});

it('writes only in the app for a person who is switched off', function (): void {
    AlertFixtures::duty();
    $alert = AlertFixtures::danger($this->user, $this->person);
    DeletionFixtures::off($this->person, $this->user);
    $this->clock->advance('15 minutes');

    expect(($this->run)())->toBe(1)->and(AlertFixtures::told(AlertNotices::ESCALATED))->toBe([$this->user->id])->and(AlertFixtures::texted())->toBe([])
        ->and($alert->refresh()->patient_sms_at)->toBeNull();
});

it('goes on with the others when one alert fails', function (): void {
    AlertFixtures::duty();
    $broken = AlertFixtures::danger($this->user, $this->person);
    $fine = AlertFixtures::danger(...PeopleFixtures::patient('Kamal Hossain'));
    DB::unprepared("CREATE FUNCTION test_refuse_one() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN RAISE EXCEPTION 'refused by the test'; END \$\$;
        CREATE TRIGGER test_refuse_one BEFORE UPDATE OF escalated_at ON critical_alerts FOR EACH ROW WHEN (NEW.id = '{$broken->id}') EXECUTE FUNCTION test_refuse_one();");
    $this->clock->advance('15 minutes');

    expect(($this->run)())->toBe(1)->and(($this->why)($broken))->toBeNull()->and(($this->why)($fine))->toBe('not_acknowledged');
});

it('sends an SMS that still waits only while no doctor has finished the alert, and only to somebody who may still hear', function (): void {
    $alert = AlertFixtures::danger($this->user, $this->person);
    $receivers = app(AlertReceivers::class);
    $about = new MessageAbout('critical_alert', $alert->id);
    [$stranger] = PeopleFixtures::patient('Kamal Hossain');

    expect($receivers->isStillTrue($alert->id, AlertNotices::ESCALATED, null))->toBeTrue()
        ->and($receivers->mayStillHear($this->user->id, $this->person->id, $about))->toBeTrue()
        ->and($receivers->mayStillHear($stranger->id, $this->person->id, $about))->toBeFalse()
        ->and($receivers->mayStillHear($this->user->id, $this->person->id, null))->toBeFalse();
    $doctorId = RosterFixtures::doctor()->id;
    $alert->update(['acknowledged_at' => now(), 'acknowledged_by' => $doctorId, 'assigned_doctor_id' => $doctorId, 'outcome' => 'contacted_patient', 'outcome_at' => now(), 'outcome_by' => $stranger->id]);
    expect($receivers->isStillTrue($alert->id, AlertNotices::ESCALATED, null))->toBeFalse();
});
