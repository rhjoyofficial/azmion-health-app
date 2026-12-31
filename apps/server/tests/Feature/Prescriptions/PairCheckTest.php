<?php

declare(strict_types=1);

use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Accounts\Models\PrivacyRule;
use App\Modules\Prescriptions\Checks\Finding;
use App\Modules\Prescriptions\Checks\Level;
use App\Modules\Prescriptions\Models\MedicineInteraction;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Support\RunningMedicines;
use Database\Factories\Prescriptions\IngredientFactory;
use Database\Factories\Prescriptions\PrescriptionVersionFactory;
use Illuminate\Support\Facades\DB;
use Tests\Support\RxFixtures;

/*
 * Pairs and doubles (plan-WP-17 decision 17): inside one prescription, and against what still runs for this person on Dorodi and the
 * doctor may read. A hidden one changes nothing at all: not a finding, not a number.
 */

beforeEach(function (): void {
    $this->clock = RxFixtures::boot();
    RxFixtures::rules(['paracetamol', 'ibuprofen', 'warfarin', 'aspirin']);
    IngredientFactory::named('paracetamol, ibuprofen, warfarin, aspirin');
    $this->consult = RxFixtures::ended();
    $this->version = RxFixtures::draft($this->consult);
    $this->doctor = RxFixtures::doctorOf($this->consult);
    $this->pair = fn (string $a, string $b, string $severity): MedicineInteraction => MedicineInteraction::factory()->create(['generic_a' => $a, 'generic_b' => $b, 'severity' => $severity, 'text_en' => 'They bleed.']);
    $this->found = fn (): array => array_values(array_filter(RxFixtures::check($this->version)->findings, static fn (Finding $one): bool => in_array($one->kind, ['interaction', 'duplicate'], true)));
});

it('finds the same content twice, also inside a mixture', function (): void {
    RxFixtures::line($this->version, 'paracetamol');
    $second = RxFixtures::line($this->version, 'ibuprofen + paracetamol');

    expect(($this->found)())->toHaveCount(1)
        ->and(($this->found)()[0]->kind)->toBe('duplicate')
        ->and(($this->found)()[0]->level)->toBe(Level::Serious)
        ->and(($this->found)()[0]->itemId)->toBe($second->id);
});

it('takes "then" for one course and not for a double', function (): void {
    $first = RxFixtures::line($this->version, 'paracetamol');
    $second = RxFixtures::line($this->version, 'paracetamol', ['medicine_id' => $first->medicine_id, 'name_snapshot' => $first->name_snapshot, 'continues_item_id' => $first->id]);
    RxFixtures::line($this->version, 'paracetamol', ['medicine_id' => $first->medicine_id, 'name_snapshot' => $first->name_snapshot, 'continues_item_id' => $second->id]);

    expect(($this->found)())->toBe([]);
});

it('is loud for a major pair and quiet for the others, and silent for an ended one', function (string $severity, Level $level): void {
    $pair = ($this->pair)('aspirin', 'warfarin', $severity);
    RxFixtures::line($this->version, 'warfarin');
    RxFixtures::line($this->version, 'aspirin');

    expect(($this->found)())->toHaveCount(1)
        ->and(($this->found)()[0]->level)->toBe($level)
        ->and(($this->found)()[0]->code)->toBe("pair:{$pair->id}")
        ->and(($this->found)()[0]->textEn)->toContain('aspirin and warfarin', 'They bleed.');
})->with([['major', Level::Serious], ['moderate', Level::Quiet], ['minor', Level::Quiet]]);

it('looks at what still runs elsewhere on Dorodi, and not at what is over', function (): void {
    ($this->pair)('aspirin', 'warfarin', 'major');
    $other = RxFixtures::signedFor($this->consult->person_id, 'warfarin', ['duration_days' => 5]);
    RxFixtures::line($this->version, 'aspirin');

    expect(($this->found)())->toHaveCount(1)->and(($this->found)()[0]->textEn)->toContain($other->number);

    // Signed today, begun tomorrow, five days: the last is the day after four more.
    $this->clock->advance('5 days');
    expect(($this->found)())->toHaveCount(1);
    $this->clock->advance('1 day');
    expect(($this->found)())->toBe([]);
});

it('goes on looking at it after a change, with the lines of the change', function (): void {
    ($this->pair)('aspirin', 'warfarin', 'major');
    $other = RxFixtures::signedFor($this->consult->person_id, 'paracetamol');
    RxFixtures::line($this->version, 'aspirin');
    expect(($this->found)())->toBe([]);

    $change = PrescriptionVersion::factory()->create(['prescription_id' => $other->id, 'version_no' => 2, 'amend_reason' => 'Another medicine']);
    RxFixtures::line($change, 'warfarin');
    PrescriptionVersion::query()->whereKey($other->current_version_id)->update(['status' => 'superseded']);
    PrescriptionVersionFactory::sign($change);

    expect($other->refresh()->status)->toBe('amended')->and(($this->found)())->toHaveCount(1);
});

it('gives the same answer, numbers and all, when the running medicine is hidden as when there is none', function (bool $fromAll): void {
    ($this->pair)('aspirin', 'warfarin', 'major');
    RxFixtures::line($this->version, 'aspirin');
    $without = RxFixtures::check($this->version);
    $other = RxFixtures::signedFor($this->consult->person_id, 'warfarin');
    expect(($this->found)())->toHaveCount(1);

    RxFixtures::hide($other, $fromAll ? null : $this->doctor);

    expect(RxFixtures::check($this->version))->toEqual($without)
        ->and(app(RunningMedicines::class)->priorDays($this->doctor->id, $this->consult->person_id, null, [(string) DB::table('ingredients')->where('name', 'warfarin')->value('id')]))->toBe([]);

    $hidden = app(RunningMedicines::class)->hiddenFrom($this->doctor->id, $this->consult->person_id, null, DhakaTime::date(app(Clock::class)->now()));
    expect($hidden)->toHaveCount(1)->and($hidden[0]->contents[0]->name)->toBe('warfarin');
})->with(['from everybody' => true, 'from this doctor' => false]);

it('counts the medicine of a hidden consult as hidden too, and gives the same answer as when there is none', function (bool $fromAll): void {
    ($this->pair)('aspirin', 'warfarin', 'major');
    RxFixtures::line($this->version, 'aspirin');
    $without = RxFixtures::check($this->version);
    $other = RxFixtures::signedFor($this->consult->person_id, 'warfarin');
    expect(($this->found)())->toHaveCount(1);

    PrivacyRule::factory()->create(['person_id' => $this->consult->person_id, 'item_type' => 'consult', 'item_id' => $other->consult_id, 'hidden_from_user_id' => $fromAll ? null : $this->doctor->id]);
    $running = app(RunningMedicines::class);
    $today = DhakaTime::date(app(Clock::class)->now());

    expect(RxFixtures::check($this->version))->toEqual($without)
        ->and($running->visibleTo($this->doctor->id, $this->consult->person_id, null, $today))->toBe([])
        ->and($running->priorDays($this->doctor->id, $this->consult->person_id, null, [(string) DB::table('ingredients')->where('name', 'warfarin')->value('id')]))->toBe([]);
    $hidden = $running->hiddenFrom($this->doctor->id, $this->consult->person_id, null, $today);
    expect($hidden)->toHaveCount(1)->and($hidden[0]->contents[0]->name)->toBe('warfarin')->and($hidden[0]->number)->toBe('');
})->with(['from everybody' => true, 'from this doctor' => false]);

it('still tells it when it is hidden from somebody else only', function (): void {
    ($this->pair)('aspirin', 'warfarin', 'major');
    RxFixtures::line($this->version, 'aspirin');
    RxFixtures::hide(RxFixtures::signedFor($this->consult->person_id, 'warfarin'), RxFixtures::doctorOf(RxFixtures::ended()));

    expect(($this->found)())->toHaveCount(1);
});

it('gives the true numbers for the box', function (): void {
    ($this->pair)('aspirin', 'warfarin', 'major');
    RxFixtures::rules(['paracetamol'], [['generic_name' => 'aspirin', 'list_tag' => 'O', 'on_violation' => 'warn', 'applies_when' => '{"pregnancy":true}', 'reason_en' => 'Ask.']]);
    RxFixtures::line($this->version, 'aspirin');

    $result = RxFixtures::check($this->version);

    expect($result->pairsKnown)->toBe(DB::table('medicine_interactions')->whereNull('ended_by')->count())
        ->and($result->pregnancyRules)->toBe(1)
        ->and($result->contentsKnown)->toBe(DB::table('ingredients')->where('never_remote', false)->count());
});

it('asks "really" above the plain upper number of a unit, and does not stop', function (string $amount, int $asked): void {
    RxFixtures::line($this->version, 'paracetamol', ['dose_morning' => $amount]);

    expect(RxFixtures::check($this->version)->toAnswer())->toHaveCount($asked);
})->with([['4.0', 0], ['4.5', 1], ['10.0', 1]]);
