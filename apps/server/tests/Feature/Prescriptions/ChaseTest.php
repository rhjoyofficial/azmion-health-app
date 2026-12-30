<?php

declare(strict_types=1);

use App\Core\Notify\Sms\SmsGateway;
use App\Modules\Accounts\Models\Person;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionChangeWatch;
use App\Modules\Prescriptions\Reads\NotOpenedYet;
use Database\Factories\Prescriptions\IngredientFactory;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ActingFor;
use Tests\Support\FakeSmsGateway;
use Tests\Support\PeopleFixtures;
use Tests\Support\RxFixtures;

/*
 * Something important that nobody of the patient's side has opened becomes a call for our people (plan-WP-17 decisions 17 and 26), and the list
 * never says what it is.
 */

beforeEach(function (): void {
    $this->clock = RxFixtures::bootWithRoles();
    Queue::fake();
    RxFixtures::rules(['paracetamol', 'loratadine']);
    array_map(IngredientFactory::named(...), ['paracetamol', 'loratadine']);
    [$this->user, $this->person] = PeopleFixtures::patient();
    $this->paper = function (?Person $person = null): Prescription {
        [$this->consult, $this->doctor] = RxFixtures::writing(person: $person ?? $this->person);

        return RxFixtures::signed($this->consult);
    };
    $this->cancel = fn (Prescription $paper) => RxFixtures::post("/console/prescriptions/{$paper->id}/cancel", ['reason' => 'She must not take it any more'])->assertOk();
    $this->waiting = fn (): array => app()->make(NotOpenedYet::class)->page()->items();
    $this->live = fn () => app()->bind(SmsGateway::class, fn (): SmsGateway => new FakeSmsGateway);
});

it('stands there at once while no SMS leaves the house, and after two hours when one does', function (): void {
    ($this->cancel)(($this->paper)());
    expect(($this->waiting)())->toHaveCount(1);

    ($this->live)();
    expect(($this->waiting)())->toBe([]);
    $this->clock->advance('119 minutes');
    expect(($this->waiting)())->toBe([]);
    $this->clock->advance('1 minute');
    expect(array_column(($this->waiting)(), 'personId'))->toBe([$this->person->id]);
});

it('goes when somebody of the patient has the newest paper open, not when the doctor looks', function (): void {
    $paper = ($this->paper)();
    ($this->cancel)($paper);
    test()->get("/console/prescriptions/{$paper->id}")->assertOk();
    expect(($this->waiting)())->toHaveCount(1);

    PeopleFixtures::web($this->user);
    PeopleFixtures::visit("/app/prescriptions/{$paper->id}")->assertOk();
    expect(($this->waiting)())->toBe([])->and(PrescriptionChangeWatch::query()->sole()->opened_by)->toBe($this->user->id);
});

it('stays when only somebody it was shared with has opened it, and goes for whoever looks after the patient', function (string $who, int $left): void {
    $paper = ($this->paper)();
    ($this->cancel)($paper);
    if ($who === 'shared') {
        [$reader, $record] = PeopleFixtures::patient('Karim Uddin', '1985-01-01');
        PeopleFixtures::adult(PeopleFixtures::group($this->person), $record, manages: false);
        PeopleFixtures::share($this->person, $reader, ['prescriptions']);
    } else {
        $reader = ActingFor::asCaregiver($this->person, ['prescriptions']);
    }
    PeopleFixtures::web($reader);
    PeopleFixtures::visit("/app/prescriptions/{$paper->id}")->assertOk();

    expect(($this->waiting)())->toHaveCount($left)
        ->and(PrescriptionChangeWatch::query()->sole()->opened_by)->toBe($left === 1 ? null : $reader->id);
})->with([['shared', 1], ['caregiver', 0]]);

it('does not count the old version of a changed paper as opened', function (): void {
    $paper = ($this->paper)();
    RxFixtures::post("/console/prescriptions/{$paper->id}/change", ['reason' => 'The dose was too high'])->assertCreated();
    RxFixtures::signedChange($this->consult, 'loratadine');
    PeopleFixtures::web($this->user);
    PeopleFixtures::visit("/app/prescriptions/{$paper->id}/versions/1")->assertOk();
    expect(($this->waiting)())->toHaveCount(1);
    PeopleFixtures::visit("/app/prescriptions/{$paper->id}")->assertOk();
    expect(($this->waiting)())->toBe([]);
});

it('says the same of a change and of a note about a private medicine, once for each person, with the number to call', function (): void {
    [$other, $record] = PeopleFixtures::patient('Karim Uddin', '1985-01-01');
    RxFixtures::hide(($this->paper)());
    ($this->paper)();
    $this->clock->advance('1 minute');
    $first = ($this->paper)($record);
    ($this->cancel)($first);
    ($this->cancel)(($this->paper)($record));

    $rows = ($this->waiting)();
    expect(array_column($rows, 'personId'))->toBe([$this->person->id, $record->id])
        ->and(array_keys($rows[0]))->toBe(['personId', 'since', 'call'])->and(array_keys($rows[1]))->toBe(array_keys($rows[0]))
        ->and(array_column(array_column($rows, 'call'), 'phone'))->toBe([$this->user->phone_enc, $other->phone_enc])
        ->and(array_column(array_column($rows, 'call'), 'of'))->toBe(['patient', 'patient']);
});

it('names the manager of the family for a child', function (): void {
    ($this->cancel)(($this->paper)(PeopleFixtures::dependant(PeopleFixtures::group($this->person))));

    expect(($this->waiting)()[0]['call'])->toMatchArray(['phone' => $this->user->phone_enc, 'of' => 'manager']);
});
