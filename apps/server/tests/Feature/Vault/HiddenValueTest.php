<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\PrivacyRule;
use App\Modules\Vault\Actions\Values\RecordObservations;
use App\Modules\Vault\Models\CriticalAlert;
use App\Modules\Vault\Models\Observation;
use App\Modules\Vault\Models\ObservationType;
use App\Modules\Vault\Support\ValueSource;
use Carbon\CarbonImmutable;
use Tests\Support\ActingFor;
use Tests\Support\AlertFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\ShareFixtures;
use Tests\Support\VaultFixtures;

/*
 * plan-WP-18 decision 20, "A hidden value": one number of a paper can be hidden while the paper stays open. Whoever it is hidden from finds
 * it nowhere, also not on the page of the paper, and nothing tells them that something is missing. The picture still shows it.
 */

beforeEach(function (): void {
    $this->clock = AlertFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient();
    $this->paper = ShareFixtures::pictured($this->person, $this->user);
    app(RecordObservations::class)->handle($this->user, $this->person->id, ValueSource::Report, [
        AlertFixtures::value('potassium', '4.1', CarbonImmutable::now()->subDays(3)),
        AlertFixtures::value('glucose', '5.5', CarbonImmutable::now()->subDays(3)),
    ], $this->paper->id);
    $this->hidden = Observation::query()->where('code', 'potassium')->sole();
    $this->hide = function (?User $from = null): void {
        PrivacyRule::factory()->create(['person_id' => $this->person->id, 'item_type' => 'observation', 'item_id' => $this->hidden->id, 'hidden_from_user_id' => $from?->id]);
        app()->forgetScopedInstances();
    };
    $this->at = '/app/people/'.$this->person->id.'/vault';

    // What this login of the patient side is sent, at every door that carries values.
    $this->family = fn (User $who): array => [
        'the paper' => array_column(ShareFixtures::page($who, "{$this->at}/items/{$this->paper->id}")[1]['values'], 'name'),
        'the latest' => array_column(ShareFixtures::page($who, "{$this->at}/values")[1]['values'], 'name'),
        'the history' => array_column(ShareFixtures::page($who, "{$this->at}/values/".ObservationType::query()->active()->where('code', 'potassium')->sole()->id)[1]['values']['data'], 'number'),
        'the app' => array_column(ShareFixtures::app($who, 'GET', "/profiles/{$this->person->id}/observations")->assertOk()->json('data'), 'code'),
    ];
    $this->shared = function (User $doctor): array {
        $page = json_decode((string) json_encode(ShareFixtures::console($doctor, "/console/shared-records/{$this->person->id}/items/{$this->paper->id}")->assertOk()->viewData('page')), true);

        return $page['props'];
    };
});

// The words of the page, in its first language: potassium and sugar.
const HVT_ALL = ['the paper' => ['পটাশিয়াম', 'রক্তে সুগার'], 'the latest' => ['পটাশিয়াম', 'রক্তে সুগার'], 'the history' => ['4.1'], 'the app' => ['glucose', 'potassium']];

const HVT_WITHOUT = ['the paper' => ['রক্তে সুগার'], 'the latest' => ['রক্তে সুগার'], 'the history' => [], 'the app' => ['glucose']];

/** @param  array<string, list<string>>  $doors
 * @return array<string, list<string>> */
function hvt_sorted(array $doors): array
{
    return array_map(function (array $names): array {
        sort($names);

        return $names;
    }, $doors);
}

it('sends a hidden value to no caregiver it is hidden from, at any door, and still to the own side', function (bool $isFromAll): void {
    $caregiver = ActingFor::asCaregiver($this->person, ['vault_all']);
    expect(hvt_sorted(($this->family)($caregiver)))->toBe(HVT_ALL);

    ($this->hide)($isFromAll ? null : $caregiver);

    expect(hvt_sorted(($this->family)($caregiver)))->toBe(HVT_WITHOUT)
        ->and(hvt_sorted(($this->family)($this->user)))->toBe(HVT_ALL);
})->with(['from everyone' => true, 'from this caregiver' => false]);

it('sends it to an adult of the family from whom nothing is hidden, and not to the one it is hidden from', function (): void {
    $group = PeopleFixtures::group($this->person);
    [$one, $two] = array_map(function (string $name) use ($group): User {
        [$adult, $person] = PeopleFixtures::patient($name);
        PeopleFixtures::adult($group, $person, manages: false);
        PeopleFixtures::share($this->person, $adult, ['vault_all']);

        return $adult;
    }, ['Karim Uddin', 'Salma Akter']);
    ($this->hide)($one);

    expect(hvt_sorted(($this->family)($one)))->toBe(HVT_WITHOUT)
        ->and(hvt_sorted(($this->family)($two)))->toBe(HVT_ALL);
});

it('sends it to no doctor it is hidden from, and to another doctor with the same share', function (): void {
    [[$one, $oneId], [$two, $twoId]] = [VaultFixtures::doctor(), VaultFixtures::doctor()];
    VaultFixtures::shareWithDoctor($this->paper, $oneId);
    VaultFixtures::shareWithDoctor($this->paper, $twoId);
    $names = function (User $doctor): array {
        $names = array_column(($this->shared)($doctor)['values'], 'name');
        sort($names);

        return $names;
    };
    // A doctor of a share has no basis in PersonAccess: the filter of the family would show them nothing at all.
    expect($names($one))->toBe(HVT_ALL['the paper']);

    ($this->hide)($one);
    expect($names($one))->toBe(HVT_WITHOUT['the paper'])->and($names($two))->toBe(HVT_ALL['the paper']);

    ($this->hide)();
    expect($names($two))->toBe(HVT_WITHOUT['the paper']);
});

it('says to nobody that something is missing: the page is the one of a paper without that number', function (): void {
    $caregiver = ActingFor::asCaregiver($this->person, ['vault_all']);
    [$doctor, $doctorId] = VaultFixtures::doctor();
    VaultFixtures::shareWithDoctor($this->paper, $doctorId);
    $words = function () use ($caregiver, $doctor): array {
        $family = ShareFixtures::page($caregiver, "{$this->at}/items/{$this->paper->id}")[1];
        $shared = ($this->shared)($doctor);

        return array_map(static fn (array $props): array => array_diff_key($props, ['pages' => 1, 'secondsLeft' => 1, 'errors' => 1]),
            [array_intersect_key($family, array_flip(['kind', 'title', 'values', 'own'])), array_intersect_key($shared, array_flip(['kind', 'title', 'values']))]);
    };
    ($this->hide)();
    $hidden = $words();
    PrivacyRule::query()->delete();
    $this->hidden->forceFill(['deleted_at' => CarbonImmutable::now()])->save();
    app()->forgetScopedInstances();

    expect($hidden)->toBe($words());
});

it('keeps a hidden dangerous value before the doctor on duty, who has to answer it, and takes the alert from a caregiver it is hidden from', function (): void {
    [, $duty] = AlertFixtures::duty();
    $alert = AlertFixtures::danger($this->user, $this->person);
    $caregiver = ActingFor::asCaregiver($this->person, ['vault_all']);
    $alert->forceFill(['escalated_at' => CarbonImmutable::now(), 'escalation' => 'not_acknowledged'])->save();
    foreach ([$duty, $caregiver] as $from) {
        PrivacyRule::factory()->create(['person_id' => $this->person->id, 'item_type' => 'observation', 'item_id' => $alert->observation_id, 'hidden_from_user_id' => $from->id]);
    }
    app()->forgetScopedInstances();

    $page = json_decode((string) json_encode(ShareFixtures::console($duty, "/console/critical-alerts/{$alert->id}")->assertOk()->viewData('page')), true)['props'];
    PeopleFixtures::web($caregiver);

    expect($page['value']['number'])->toBe('30')
        ->and(CriticalAlert::query()->count())->toBe(1);
    PeopleFixtures::visit("{$this->at}/alerts/{$alert->id}")->assertNotFound();
});
