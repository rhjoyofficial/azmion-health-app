<?php

declare(strict_types=1);

use App\Modules\Vault\Models\CriticalAlert;
use App\Modules\Vault\Models\Observation;
use App\Modules\Vault\Models\ObservationType;
use Illuminate\Testing\TestResponse;
use Tests\Support\AlertFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\ShareFixtures;
use Tests\Support\VaultFixtures;

/*
 * The two numbers of a blood pressure typed the wrong way round (walk, finding 47): a lower number that is not below the upper one is asked
 * about before anything is saved, and the numbers are never swapped for somebody. What the reader confirms is saved as it was typed and
 * held against the danger list like every other number.
 */

beforeEach(function (): void {
    AlertFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient();
    AlertFixtures::duty();
    $this->kind = fn (string $code): string => ObservationType::query()->active()->where('code', $code)->sole()->id;
    $this->body = fn (array $numbers, array $more = []): array => ['source' => 'wellness', 'vault_item_id' => null, 'values' => array_map(
        fn (array $one): array => ['type_id' => ($this->kind)($one[0]), 'number' => $one[1], 'observed_at' => $one[2] ?? '2027-01-15T11:30'], $numbers,
    ), ...$more];
    $this->save = fn (array $numbers, array $more = []): TestResponse => ShareFixtures::send($this->user, 'post', "/app/people/{$this->person->id}/vault/values", ($this->body)($numbers, $more));
    $this->saved = fn (): array => Observation::query()->orderBy('code')->get()->map(fn (Observation $one): string => "{$one->code} ".(float) $one->value_num)->all();
});

it('asks when the lower number is not below the upper one, and saves nothing', function (array $numbers): void {
    $answer = ($this->save)($numbers);

    $answer->assertStatus(303)->assertSessionHasErrors('pressure');
    expect(session('errors')->first('pressure'))->toContain('999')->and(($this->saved)())->toBe([])->and(CriticalAlert::query()->count())->toBe(0);
})->with([
    'the wrong way round' => [[['systolic', '80'], ['diastolic', '120']]],
    'the other box first' => [[['diastolic', '120'], ['pulse', '72'], ['systolic', '80']]],
    'twice the same' => [[['systolic', '90'], ['diastolic', '90.0']]],
]);

it('asks about the numbers of a report too', function (): void {
    $paper = VaultFixtures::item($this->person, ['title' => 'Check-up', 'occurred_on' => '2027-01-15']);

    ($this->save)([['systolic', '80'], ['diastolic', '120']], ['source' => 'report', 'vault_item_id' => $paper->id])->assertSessionHasErrors('pressure');
    expect(($this->saved)())->toBe([]);
});

it('saves what the reader confirms as it was typed, and swaps nothing', function (): void {
    ($this->save)([['systolic', '80'], ['diastolic', '120']], ['pressure_checked' => true])->assertSessionHasNoErrors();

    expect(($this->saved)())->toBe(['diastolic 120', 'systolic 80']);
});

it('does not ask about a pressure in its order, one number alone, or two measurements', function (array $numbers, int $many): void {
    ($this->save)($numbers)->assertSessionHasNoErrors();

    expect(Observation::query()->count())->toBe($many);
})->with([
    'in its order' => [[['systolic', '120'], ['diastolic', '80']], 2],
    'the upper number alone' => [[['systolic', '85']], 1],
    'the lower number alone' => [[['diastolic', '85']], 1],
    'two times of the day' => [[['systolic', '90', '2027-01-15T08:00'], ['diastolic', '95', '2027-01-15T11:30']], 2],
]);

it('holds both orders against the danger list: a danger that is confirmed asks a doctor', function (string $upper, string $lower, array $dangerous): void {
    ($this->save)([['systolic', $upper], ['diastolic', $lower]], ['pressure_checked' => true])->assertSessionHasNoErrors();

    expect(Observation::query()->where('is_critical', true)->orderBy('code')->pluck('code')->all())->toBe($dangerous)
        ->and(CriticalAlert::query()->count())->toBe(count($dangerous));
})->with([
    // The list of the test: upper below 80 or above 180, lower above 120.
    'too high, in its order' => ['190', '130', ['diastolic', 'systolic']],
    'too high, the wrong way round' => ['130', '190', ['diastolic']],
    'too low, in its order' => ['70', '40', ['systolic']],
    'too low, the wrong way round' => ['40', '70', ['systolic']],
    // A healthy pressure the wrong way round would call a doctor for nothing: this is why it is asked first.
    'healthy, the wrong way round' => ['75', '125', ['diastolic', 'systolic']],
]);

it('asks in the app with a code of its own, and takes the same answer', function (): void {
    $numbers = [['systolic', '80'], ['diastolic', '120']];
    $asked = ShareFixtures::app($this->user, 'POST', '/me/observations', ($this->body)($numbers))->assertStatus(422);

    expect($asked->json('code'))->toBe('pressure_mixed_up')->and($asked->json('errors'))->toHaveKey('pressure')->and(($this->saved)())->toBe([]);
    ShareFixtures::app($this->user, 'POST', '/me/observations', ($this->body)($numbers, ['pressure_checked' => true]))->assertCreated();
    expect(($this->saved)())->toBe(['diastolic 120', 'systolic 80']);
});
