<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\PrivacyRule;
use App\Modules\Accounts\Support\PrivacyFilter;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use App\Modules\Vault\Actions\Values\RecordObservations;
use App\Modules\Vault\Models\TimelineEntry;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Support\TimelineRef;
use App\Modules\Vault\Support\ValueSource;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\Support\ActingFor;
use Tests\Support\AlertFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\ShareFixtures;
use Tests\Support\VaultFixtures;

/*
 * What was sent in a call belongs to the call (decision of 31 Dec 2026): when the person hides the consult, its papers and their values are
 * hidden from the same people, whatever their source. Somebody who sees the picture learns that there was a consult. The person and the
 * managers of the family see everything, and the switch of the single paper stays their own.
 */

beforeEach(function (): void {
    AlertFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient();
    $this->consult = Consult::factory()->create(['booking_id' => Booking::factory()->create(['person_id' => $this->person->id])->id, 'person_id' => $this->person->id, 'doctor_id' => null]);
    // One paper that was sent in the call, one that was not; each with a value.
    $paper = function (?string $consultId, string $code): VaultItem {
        $made = ShareFixtures::pictured($this->person, $this->user);
        DB::table('vault_items')->where('id', $made->id)->update(['consult_id' => $consultId]);
        app(RecordObservations::class)->handle($this->user, $this->person->id, ValueSource::Report, [AlertFixtures::value($code, $code === 'potassium' ? '4.1' : '5.5', CarbonImmutable::now()->subDays(3))], $made->id);
        TimelineEntry::factory()->create(['person_id' => $this->person->id, 'ref_type' => TimelineRef::VaultItem->value, 'ref_id' => $made->id, 'title' => "line of {$code}"]);

        return $made->refresh();
    };
    $this->sent = $paper($this->consult->id, 'potassium');
    $this->other = $paper(null, 'glucose');
    $this->at = "/app/people/{$this->person->id}/vault";
    $this->hide = function (?User $from = null): PrivacyRule {
        $rule = PrivacyRule::factory()->create(['person_id' => $this->person->id, 'item_type' => 'consult', 'item_id' => $this->consult->id, 'hidden_from_user_id' => $from?->id]);
        app()->forgetScopedInstances();

        return $rule;
    };
    $this->doors = function (User $who): array {
        PeopleFixtures::web($who);
        $lines = array_column(PeopleFixtures::page("{$this->at}/timeline")[1]['entries']['data'], 'title');
        $values = array_column(ShareFixtures::app($who, 'GET', "/profiles/{$this->person->id}/observations")->assertOk()->json('data'), 'code');
        sort($values);
        PeopleFixtures::web($who);

        return [
            'the paper' => PeopleFixtures::visit("{$this->at}/items/{$this->sent->id}")->status(),
            'the other paper' => PeopleFixtures::visit("{$this->at}/items/{$this->other->id}")->status(),
            'the timeline' => [in_array('line of potassium', $lines, true), in_array('line of glucose', $lines, true)],
            'the values' => $values,
        ];
    };
});

const HCI_OPEN = ['the paper' => 200, 'the other paper' => 200, 'the timeline' => [true, true], 'the values' => ['glucose', 'potassium']];

const HCI_SHUT = ['the paper' => 404, 'the other paper' => 200, 'the timeline' => [false, true], 'the values' => ['glucose']];

it('hides what was sent in a hidden consult at every door, from everybody or from this one, and shows it again with the consult', function (string $kind, bool $fromAll): void {
    $reader = $kind === 'caregiver' ? ActingFor::asCaregiver($this->person, ['vault_all']) : (function (): User {
        [$adult, $record] = PeopleFixtures::patient('Salma Akter');
        PeopleFixtures::adult(PeopleFixtures::group($this->person), $record, manages: false);
        PeopleFixtures::share($this->person, $adult, ['vault_all']);

        return $adult;
    })();
    expect(($this->doors)($reader))->toBe(HCI_OPEN);

    $rule = ($this->hide)($fromAll ? null : $reader);
    expect(($this->doors)($reader))->toBe(HCI_SHUT)->and(($this->doors)($this->user))->toBe(HCI_OPEN);

    $rule->delete();
    app()->forgetScopedInstances();
    expect(($this->doors)($reader))->toBe(HCI_OPEN);
})->with(['caregiver', 'adult with a share'])->with(['from everybody' => [true], 'from this one' => [false]]);

it('hides it whatever its source, also what the doctor sent', function (string $source): void {
    $caregiver = ActingFor::asCaregiver($this->person, ['vault_all']);
    DB::table('vault_items')->where('id', $this->sent->id)->update(['source' => $source]);
    ($this->hide)();

    expect(app(PrivacyFilter::class)->hides($caregiver, $this->person->id, 'vault_item', $this->sent->id))->toBeTrue();
})->with(['upload', 'consult', 'system']);

it('gives one answer however it is asked, and the mark to the own side alone', function (): void {
    $caregiver = ActingFor::asCaregiver($this->person, ['vault_all']);
    ($this->hide)($caregiver);
    $filter = app(PrivacyFilter::class);
    [$hidden, $shown] = [$this->sent->id, $this->other->id];
    $scope = static fn (User $who): array => VaultItem::query()->withoutHiddenFor($who, test()->person->id)->pluck('id')->all();

    expect($filter->hiddenIds($caregiver, $this->person->id, 'vault_item'))->toBe([$hidden])
        ->and($filter->hidesMany([[$caregiver, $this->person->id, $hidden], [$caregiver, $this->person->id, $shown], [$this->user, $this->person->id, $hidden]], 'vault_item'))->toBe([true, false, false])
        ->and($scope($caregiver))->toBe([$shown])->and($scope($this->user))->toEqualCanonicalizing([$hidden, $shown])
        ->and($filter->markedIds($this->user, $this->person->id, 'vault_item'))->toBe([$hidden])
        ->and($filter->markedIds($caregiver, $this->person->id, 'vault_item'))->toBe([]);
});

it('keeps the switch of the single paper with the paper', function (): void {
    $caregiver = ActingFor::asCaregiver($this->person, ['vault_all']);
    $rule = ($this->hide)();
    VaultFixtures::hide($this->sent);
    $rule->delete();
    app()->forgetScopedInstances();

    expect(($this->doors)($caregiver))->toBe(HCI_SHUT)
        ->and(PrivacyRule::query()->sole()->only(['item_type', 'item_id']))->toBe(['item_type' => 'vault_item', 'item_id' => $this->sent->id]);
});

it('hides it from a doctor it was shared with too, as a paper that was hidden by itself', function (): void {
    [$doctor, $doctorId] = VaultFixtures::doctor();
    VaultFixtures::shareWithDoctor($this->sent, $doctorId);
    expect(Gate::forUser($doctor)->allows('viewAsDoctor', $this->sent))->toBeTrue();
    ($this->hide)($doctor);

    expect(Gate::forUser($doctor)->allows('viewAsDoctor', $this->sent))->toBeFalse();
});
