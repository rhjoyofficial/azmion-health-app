<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Vault\Actions\Values\DeleteObservation;
use App\Modules\Vault\Actions\Values\RecordObservations;
use App\Modules\Vault\Models\Observation;
use App\Modules\Vault\Support\NewValue;
use App\Modules\Vault\Support\ValueSource;
use App\Modules\Vault\Support\VaultAccess;
use App\Modules\Vault\Support\VaultProblem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\ActingFor;
use Tests\Support\AlertFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\VaultFixtures;

/* plan-WP-18 decisions 4, 20 and 26: who types a value, who reads it, and who takes it back. */

beforeEach(function (): void {
    $this->clock = AlertFixtures::boot();
    $this->save = function (User $who, Person $person, ValueSource $source, ?string $paper = null): ?string {
        app()->forgetScopedInstances();
        try {
            app(RecordObservations::class)->handle($who, $person->id, $source, [AlertFixtures::value('glucose', '6.1')], $paper);
        } catch (NotFoundHttpException) {
            return 'not found';
        }

        return null;
    };
    $this->seen = function (User $who, Person $person): array {
        app()->forgetScopedInstances();

        return app(VaultAccess::class)->values($who, $person->id)->orderBy('id')->pluck('id')->all();
    };
});

it('lets the own side and a caregiver write what they measured at home, and only the own side the numbers of a report', function (string $kind, bool $logs, bool $confirms): void {
    [$visitor, $person] = VaultFixtures::visitor($kind);
    $paper = VaultFixtures::item($person);

    expect(($this->save)($visitor, $person, ValueSource::Wellness))->toBe($logs ? null : 'not found')
        ->and(($this->save)($visitor, $person, ValueSource::Report, $paper->id))->toBe($confirms ? null : 'not found')
        ->and(Observation::query()->where('entered_by', $visitor->id)->count())->toBe((int) $logs + (int) $confirms);
})->with([
    ['own', true, true], ['family manager', true, true], ['caregiver with vault_all', true, false], ['caregiver with other scopes', false, false],
    ['adult with a family share', false, false], ['adult without a share', false, false], ['doctor', false, false], ['supervisor', false, false], ['stranger', false, false],
]);

it('keeps a value with its unit, its time, its own range and who typed it, and says nothing of it in the audit log', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $paper = VaultFixtures::item($person);
    $at = CarbonImmutable::now()->subHours(3);
    $this->actingAs($user);
    app(RecordObservations::class)->handle($user, $person->id, ValueSource::Report, [AlertFixtures::value('potassium', '4.25', $at, '3.5', '5.1')], $paper->id);
    $row = Observation::query()->sole();
    $line = DB::table('audit_logs')->where('action', 'vault.value.recorded')->sole();

    expect($row->only(['code', 'unit', 'label', 'value_num', 'ref_low', 'ref_high', 'source', 'vault_item_id', 'entered_by']))->toBe([
        'code' => 'potassium', 'unit' => 'mmol/L', 'label' => 'Potassium', 'value_num' => '4.2500', 'ref_low' => '3.5000', 'ref_high' => '5.1000',
        'source' => 'report', 'vault_item_id' => $paper->id, 'entered_by' => $user->id,
    ])->and($row->observed_at->equalTo($at))->toBeTrue()
        ->and($line->subject_id)->toBe($row->id)->and((string) $line->after)->not->toContain('otassium', '4.25');
});

it('saves all of one save or none of it', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $pressure = fn (string $lower) => fn () => AlertFixtures::type($user, $person, AlertFixtures::value('systolic', '120'), AlertFixtures::value('diastolic', $lower));

    expect(AlertFixtures::refused($pressure('900')))->toBe('422 not_plausible')->and(Observation::query()->count())->toBe(0);
    $pressure('80')();
    expect(Observation::query()->orderBy('code')->pluck('value_num', 'code')->all())->toBe(['diastolic' => '80.0000', 'systolic' => '120.0000']);
});

it('refuses a moment that cannot be, a range that is upside down and a kind of value from the other form', function (Closure $value, string $code, string $field): void {
    [$user, $person] = PeopleFixtures::patient(birthDate: '2026-12-01');
    try {
        AlertFixtures::type($user, $person, $value());
        $refused = null;
    } catch (VaultProblem $refused) {
    }

    expect([$refused?->problem, $refused?->field])->toBe([$code, $field])->and(Observation::query()->count())->toBe(0);
})->with([
    'in ten minutes' => [fn () => AlertFixtures::value('glucose', '6', CarbonImmutable::now()->addMinutes(10)), 'observed_in_future', 'values.0.observed_at'],
    'before the birth' => [fn () => AlertFixtures::value('glucose', '6', CarbonImmutable::parse('2026-11-30 12:00')), 'observed_before_birth', 'values.0.observed_at'],
    'a range upside down' => [fn () => AlertFixtures::value('glucose', '6', low: '7', high: '5'), 'range_wrong', 'values.0.range'],
    'a value of a laboratory, typed at home' => [fn () => AlertFixtures::value('potassium', '4'), 'value_type_unknown', 'values.0.type'],
    'a kind that is not on the list' => [fn () => new NewValue('0194d2a0-0000-7000-8000-000000000001', '4', CarbonImmutable::now()), 'value_type_unknown', 'values.0.type'],
]);

it('takes the time of a phone that runs a little ahead as now', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    AlertFixtures::type($user, $person, AlertFixtures::value('glucose', '6', CarbonImmutable::now()->addMinutes(3)));

    expect(Observation::query()->sole()->observed_at->equalTo($this->clock->now()))->toBeTrue();
});

it('takes the numbers of a report only from a paper of this person that is there', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    [, $other] = PeopleFixtures::patient('Kamal Hossain');
    $gone = VaultFixtures::item($person, ['status' => 'deleted', 'deleted_at' => now()]);

    expect(($this->save)($user, $person, ValueSource::Report, VaultFixtures::item($other)->id))->toBe('not found')
        ->and(($this->save)($user, $person, ValueSource::Report, $gone->id))->toBe('not found')
        ->and(($this->save)($user, $person, ValueSource::Report, 'no-id'))->toBe('not found')
        ->and(Observation::query()->count())->toBe(0);
});

it('writes nothing for a person who is switched off', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    DeletionFixtures::off($person, $user);

    expect(($this->save)($user, $person, ValueSource::Wellness))->toBe('not found')->and(Observation::query()->count())->toBe(0);
});

it('does not show the value of a hidden or a deleted paper to anybody but the own side', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $caregiver = ActingFor::asCaregiver($person, ['vault_all']);
    $paper = VaultFixtures::item($person);
    ($this->save)($user, $person, ValueSource::Report, $paper->id);
    ($this->save)($user, $person, ValueSource::Wellness);
    [$ofPaper, $atHome] = Observation::query()->orderBy('id')->pluck('id')->all();
    expect(($this->seen)($caregiver, $person))->toBe([$ofPaper, $atHome]);

    VaultFixtures::hide($paper, $caregiver);
    expect(($this->seen)($caregiver, $person))->toBe([$atHome])->and(($this->seen)($user, $person))->toBe([$ofPaper, $atHome]);
    DB::table('privacy_rules')->delete();
    $paper->update(['status' => 'deleted', 'deleted_at' => now()]);
    expect(($this->seen)($caregiver, $person))->toBe([$atHome])->and(($this->seen)($user, $person))->toBe([$ofPaper, $atHome]);
});

it('does not show a value that a doctor or a laboratory wrote, and that has no paper, to anybody but the own side', function (string $source): void {
    [$user, $person] = PeopleFixtures::patient();
    $caregiver = ActingFor::asCaregiver($person, ['vault_all']);
    ($this->save)($user, $person, ValueSource::Wellness);
    $atHome = Observation::query()->sole()->id;
    $theirs = Observation::factory()->create(['person_id' => $person->id, 'source' => $source, 'vault_item_id' => null])->id;

    expect(($this->seen)($caregiver, $person))->toBe([$atHome])->and(($this->seen)($user, $person))->toEqualCanonicalizing([$atHome, $theirs]);
})->with(['doctor', 'partner_lab']);

it('lets the own side take back any typed value, and a caregiver only an own one', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $caregiver = ActingFor::asCaregiver($person, ['vault_all']);
    $delete = function (User $who, string $id) use ($person): ?string {
        app()->forgetScopedInstances();
        try {
            return AlertFixtures::refused(fn () => app(DeleteObservation::class)->handle($who, $person->id, $id));
        } catch (NotFoundHttpException) {
            return 'not found';
        }
    };
    ($this->save)($user, $person, ValueSource::Wellness);
    ($this->save)($caregiver, $person, ValueSource::Wellness);
    [$own, $theirs] = Observation::query()->orderBy('id')->pluck('id')->all();

    expect($delete($caregiver, $own))->toBe('not found')->and($delete($caregiver, $theirs))->toBeNull()->and($delete($user, $own))->toBeNull()
        ->and($delete($user, $own))->toBe('not found')->and(($this->seen)($user, $person))->toBe([])
        ->and(Observation::query()->whereNotNull('deleted_at')->count())->toBe(2)
        ->and(DB::table('audit_logs')->where('action', 'vault.value.deleted')->count())->toBe(2);
});

it('keeps a value a doctor was shown, and one that a laboratory wrote', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    AlertFixtures::duty();
    $first = AlertFixtures::danger($user, $person)->observation_id;
    $joined = AlertFixtures::type($user, $person, AlertFixtures::value('glucose', '31'))[0]->value;
    $lab = Observation::factory()->create(['person_id' => $person->id, 'source' => 'partner_lab']);
    $delete = fn (string $id) => fn () => app(DeleteObservation::class)->handle($user, $person->id, $id);
    app()->forgetScopedInstances();

    expect($joined->folded_into_alert_id)->not->toBeNull()
        ->and(AlertFixtures::refused($delete($first)))->toBe('409 value_has_alert')->and(AlertFixtures::refused($delete($joined->id)))->toBe('409 value_has_alert')
        ->and($delete($lab->id))->toThrow(NotFoundHttpException::class)
        ->and(Observation::query()->whereNotNull('deleted_at')->count())->toBe(0);
});
