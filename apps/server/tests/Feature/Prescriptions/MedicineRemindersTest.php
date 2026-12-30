<?php

declare(strict_types=1);

use App\Core\Notify\Models\Notification;
use App\Core\Notify\Models\ScheduledNotification;
use App\Core\Time\DhakaTime;
use App\Modules\Accounts\Models\Person;
use App\Modules\Prescriptions\Actions\Patient\ChangeReminder;
use App\Modules\Prescriptions\Jobs\PlanMedicineTimesJob;
use App\Modules\Prescriptions\Jobs\TellVisitDueJob;
use App\Modules\Prescriptions\Models\MedicationReminder;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Support\MedicineTimes;
use App\Modules\Prescriptions\Support\RxProblem;
use Carbon\CarbonImmutable;
use Database\Factories\Prescriptions\IngredientFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ActingFor;
use Tests\Support\MessageFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RxFixtures;

/*
 * The bell of a medicine (plan-WP-17 decision 37): made with the signature, moved with the first day, changed by the own side alone, and silent
 * from the moment a paper does not count any more.
 */

beforeEach(function (): void {
    $this->clock = RxFixtures::bootWithRoles();
    Queue::fake();
    RxFixtures::rules(['paracetamol', 'loratadine']);
    array_map(IngredientFactory::named(...), ['paracetamol', 'loratadine']);
    [$this->user, $this->person] = PeopleFixtures::patient();
    $this->paper = function (array ...$lines): Prescription {
        [$this->consult, $this->doctor] = RxFixtures::writing(person: $this->person);
        $saved = RxFixtures::save($this->consult, $lines === [] ? [RxFixtures::lineInput()] : $lines)->assertOk();
        RxFixtures::post("/console/prescriptions/{$saved->json('prescriptionId')}/sign", ['wordsHash' => RxFixtures::hash($this->consult, $saved->json('version'))])->assertOk();

        return Prescription::query()->findOrFail($saved->json('prescriptionId'));
    };
    $this->day = fn (int $after): string => CarbonImmutable::parse(DhakaTime::date($this->signedAt ??= $this->clock->now()), 'UTC')->addDays($after)->toDateString();
    $this->rows = fn () => MedicationReminder::query()->orderBy('id')->get();
    $this->change = fn (MedicationReminder $one, array $data): TestResponse => test()->withHeaders(['Idempotency-Key' => (string) Str::uuid()])->patchJson("/app/medicine-reminders/{$one->id}", $data);
    $this->start = fn (Prescription $paper, string $day): TestResponse => RxFixtures::post("/app/prescriptions/{$paper->id}/start", ['day' => $day]);
    /** The clock goes to this time of a day in Dhaka, and the round comes by. */
    $this->round = function (int $after, string $time): void {
        $this->clock->set(CarbonImmutable::parse(($this->day)($after)." {$time}", 'Asia/Dhaka')->utc()->format('Y-m-d H:i:s'));
        app()->call([new PlanMedicineTimesJob, 'handle']);
    };
    $this->planned = fn (): array => ScheduledNotification::query()->where('ref_type', 'medication_reminder')->where('status', 'pending')->orderBy('fire_at')->get()
        ->map(fn (ScheduledNotification $one): string => DhakaTime::toDhaka($one->fire_at)->format('H:i'))->all();
});

it('begins the morning after the signature, and moves with the day the patient names, a second step behind the first', function (): void {
    ($this->day)(0);
    $first = RxFixtures::lineInput(over: ['key' => 'a', 'days' => 5]);
    $paper = ($this->paper)($first, RxFixtures::lineInput(over: ['key' => 'b', 'medicineId' => $first['medicineId'], 'night' => '0', 'days' => 3, 'continuesKey' => 'a']));
    $days = fn (): array => ($this->rows)()->map(fn (MedicationReminder $one): array => [$one->starts_on->toDateString(), $one->ends_on->toDateString()])->all();
    expect($days())->toBe([[($this->day)(1), ($this->day)(5)], [($this->day)(6), ($this->day)(8)]]);

    PeopleFixtures::web($this->user);
    ($this->start)($paper, ($this->day)(3))->assertNoContent();
    expect($days())->toBe([[($this->day)(3), ($this->day)(7)], [($this->day)(8), ($this->day)(10)]]);
    // Said again: the last word counts.
    ($this->start)($paper, ($this->day)(0))->assertNoContent();
    expect($days())->toBe([[($this->day)(0), ($this->day)(4)], [($this->day)(5), ($this->day)(7)]])
        ->and(PeopleFixtures::page("/app/prescriptions/{$paper->id}")[1]['firstDay'])->toBe(($this->day)(0));
});

it('takes no first day before the signature, far away, or for a paper that does not count any more', function (): void {
    ($this->day)(0);
    $paper = ($this->paper)();
    PeopleFixtures::web($this->user);
    foreach ([($this->day)(-1), ($this->day)(91), 'tomorrow'] as $day) {
        ($this->start)($paper, $day)->assertStatus(422)->assertJsonValidationErrors('day');
    }
    RxFixtures::freshLogin($this->doctor);
    RxFixtures::post("/console/prescriptions/{$paper->id}/cancel", ['reason' => 'She must not take it any more'])->assertOk();
    PeopleFixtures::web($this->user);
    ($this->start)($paper, ($this->day)(1))->assertStatus(409)->assertJsonPath('code', 'paper_not_valid');
});

it('plans the bells of the next minutes once, and earlier for a medicine before food', function (): void {
    ($this->day)(0);
    MessageFixtures::setting('reminders.medicine_default_times', ['08:00', '14:00', '21:00']);
    ($this->paper)(RxFixtures::lineInput(over: ['food' => 'before_food', 'foodMinutes' => 30]));

    ($this->round)(0, '07:25');
    expect(($this->planned)())->toBe([]);
    ($this->round)(1, '07:25');
    ($this->round)(1, '07:29');
    expect(($this->planned)())->toBe(['07:30']);
    ($this->round)(5, '20:20');
    ($this->round)(6, '07:25');
    expect(($this->planned)())->toBe(['07:30', '20:30']);
});

it('is one bell for two medicines of one paper at the same time', function (): void {
    ($this->day)(0);
    ($this->paper)(RxFixtures::lineInput(), RxFixtures::lineInput('loratadine'));
    $first = ($this->rows)()->first();
    ($this->round)(1, substr($first->times_local[0], 0, 5));

    expect(($this->rows)())->toHaveCount(2)->and(($this->planned)())->toHaveCount(1);
});

it('lets the own side move the times and switch a bell off and on, and no one makes it ring less often', function (): void {
    ($this->day)(0);
    ($this->paper)();
    $one = ($this->rows)()->sole();
    $at = array_map(static fn (string $time): string => substr($time, 0, 5), $one->times_local);
    ($this->round)(1, $at[0]);
    expect(($this->planned)())->toHaveCount(1);

    PeopleFixtures::web($this->user);
    ($this->change)($one, ['isOn' => true, 'times' => ['22:15', '09:30']])->assertNoContent();
    expect(($this->rows)()->sole()->times_local)->toBe(['09:30:00', '22:15:00'])->and(($this->planned)())->toBe([]);
    foreach ([['09:30'], ['09:30', '09:30'], ['09:30', '14:00', '22:15'], ['25:00', '09:30']] as $times) {
        ($this->change)($one, ['isOn' => true, 'times' => $times])->assertStatus(422);
    }

    ($this->change)($one, ['isOn' => false, 'times' => ['09:30', '22:15']])->assertNoContent();
    ($this->round)(2, '09:30');
    expect(($this->planned)())->toBe([])->and(($this->rows)()->sole()->paused_by)->toBe($this->user->id);
    // A new first day wakes up nothing that somebody switched off.
    PeopleFixtures::web($this->user);
    ($this->start)(Prescription::query()->sole(), ($this->day)(2))->assertNoContent();
    expect(($this->rows)()->sole()->is_active)->toBeFalse();
    ($this->change)($one, ['isOn' => true, 'times' => ['09:30', '22:15']])->assertNoContent();
    ($this->round)(2, '09:31');
    expect(($this->planned)())->toBe(['09:30']);
});

it('never takes the same time twice, and counts by the signed line and not by the row', function (): void {
    ($this->day)(0);
    ($this->paper)();
    $one = ($this->rows)()->sole();
    PeopleFixtures::web($this->user);
    // Two different times among three: one bell too many would be one dose too many.
    ($this->change)($one, ['isOn' => true, 'times' => ['08:00', '08:00', '14:00']])->assertStatus(422);
    expect(fn () => app(ChangeReminder::class)->handle($this->user, $one->id, true, ['08:00', '08:00', '14:00']))->toThrow(RxProblem::class, 'times_count')
        ->and(($this->rows)()->sole()->times_local)->toBe($one->times_local);

    // Whatever stands in the row, the line says twice a day.
    DB::table('medication_reminders')->where('id', $one->id)->update(['times_local' => '{08:00,14:00,21:00}']);
    ($this->change)($one, ['isOn' => true, 'times' => ['08:00', '14:00', '21:00']])->assertStatus(422);
    ($this->change)($one, ['isOn' => true, 'times' => ['08:00', '21:00']])->assertNoContent();
    expect(($this->rows)()->sole()->times_local)->toBe(['08:00:00', '21:00:00']);

    schemaRefuses(fn () => DB::table('medication_reminders')->where('id', $one->id)->update(['times_local' => '{08:00,08:00}']), 'medication_reminders_times_differ_check');
});

it('gives three different times also when the office has set fewer than three', function (array $times): void {
    ($this->day)(0);
    MessageFixtures::setting('reminders.medicine_default_times', $times);
    ($this->paper)(RxFixtures::lineInput(over: ['noon' => '1']));

    expect(array_unique(($this->rows)()->sole()->times_local))->toHaveCount(3);
})->with(['one' => [['09:00']], 'two' => [['07:30', '21:59']], 'one of them twice' => [['08:00', '08:00', '20:00']]]);

it('rings no more from the moment the paper is cancelled or replaced', function (string $what): void {
    ($this->day)(0);
    $paper = ($this->paper)();
    $one = ($this->rows)()->sole();
    ($this->round)(1, substr($one->times_local[0], 0, 5));
    expect(($this->planned)())->toHaveCount(1)->and(app(MedicineTimes::class)->stillWanted($one->id, $this->user->id))->toBeTrue();

    RxFixtures::freshLogin($this->doctor);
    if ($what === 'cancelled') {
        RxFixtures::post("/console/prescriptions/{$paper->id}/cancel", ['reason' => 'She must not take it any more'])->assertOk();
    } else {
        RxFixtures::post("/console/prescriptions/{$paper->id}/change", ['reason' => 'The dose was too high'])->assertCreated();
        expect(($this->rows)()->sole()->is_active)->toBeTrue();
        RxFixtures::signedChange($this->consult, 'loratadine');
    }

    expect($one->refresh()->is_active)->toBeFalse()->and(app(MedicineTimes::class)->stillWanted($one->id, $this->user->id))->toBeFalse()->and(($this->planned)())->toBe([])
        ->and(($this->rows)())->toHaveCount($what === 'cancelled' ? 1 : 2);
})->with(['cancelled', 'replaced']);

it('is changed by nobody but the own side', function (string $who, int $status): void {
    $child = PeopleFixtures::dependant(PeopleFixtures::group($this->person));
    $this->person = $who === 'manager of the child' ? $child : $this->person;
    $paper = ($this->paper)();
    $visitor = match ($who) {
        'manager of the child' => $this->user,
        'caregiver' => ActingFor::asCaregiver(Person::query()->findOrFail($this->person->id), ['prescriptions']),
        'stranger' => PeopleFixtures::patient('Kamal Hossain')[0],
    };
    PeopleFixtures::web($visitor);
    [$one, $day] = [($this->rows)()->sole(), DhakaTime::date($this->clock->now())];

    expect(($this->start)($paper, $day)->status())->toBe($status)
        ->and(($this->change)($one, ['isOn' => false, 'times' => ['09:30', '22:15']])->status())->toBe($status);
    if ($who === 'caregiver') {
        [, $props] = PeopleFixtures::page("/app/prescriptions/{$paper->id}");
        expect([$props['startUrl'], $props['reminders'], $props['notes']])->toBe([null, [], []]);
    }
})->with([['manager of the child', 204], ['caregiver', 404], ['stranger', 404]]);

it('says a week before "until the next visit" ends that the visit is due, once, and not for a course with days', function (bool $isOpenEnd): void {
    ($this->day)(0);
    ($this->paper)(RxFixtures::lineInput(over: $isOpenEnd ? ['days' => null, 'untilNextVisit' => true] : ['days' => 30]));
    $told = fn (): int => Notification::query()->where('user_id', $this->user->id)->where('template_key', 'prescription.visit_due')->count();
    // No visit was agreed, so it ends after 90 days: from day 83 on.
    foreach ([82 => 0, 83 => 1, 84 => 1, 91 => 1] as $day => $times) {
        $this->clock->set(CarbonImmutable::parse(($this->day)($day).' 10:05', 'Asia/Dhaka')->utc()->format('Y-m-d H:i:s'));
        app()->call([new TellVisitDueJob, 'handle']);
        expect($told())->toBe($isOpenEnd ? $times : 0, "day {$day}");
    }
})->with(['until the next visit' => true, 'thirty days' => false]);
