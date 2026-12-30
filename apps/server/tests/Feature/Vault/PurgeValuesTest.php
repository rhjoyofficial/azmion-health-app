<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\PrivacyRule;
use App\Modules\Vault\Actions\Values\DeleteObservation;
use App\Modules\Vault\Jobs\PurgeDeletedVaultFilesJob;
use App\Modules\Vault\Models\Observation;
use Illuminate\Support\Facades\DB;
use Tests\Support\AlertFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\PeopleFixtures;

/* plan-WP-18 decision 26: a value that was taken back is not shown any more at once, and its row goes with the hourly clean-up. */

beforeEach(function (): void {
    $this->clock = AlertFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient();
    $this->typed = fn (string $number): Observation => AlertFixtures::type($this->user, $this->person, AlertFixtures::value('glucose', $number))[0]->value;
    $this->takenBack = function (string $number): Observation {
        $value = ($this->typed)($number);
        app(DeleteObservation::class)->handle($this->user, $this->person->id, $value->id);

        return $value;
    };
    $this->run = fn () => app()->call([new PurgeDeletedVaultFilesJob, 'handle']);
});

it('removes the rows of values that were taken back, with one log row for each and no number in it', function (): void {
    $kept = ($this->typed)('5.1');
    $gone = [($this->takenBack)('5.25')->id, ($this->takenBack)('5.35')->id];

    ($this->run)();
    ($this->run)();

    $logs = DB::table('deletion_logs')->where('data_type', 'observations')->get();
    expect(Observation::query()->pluck('id')->all())->toBe([$kept->id])
        ->and($logs->pluck('record_id')->all())->toEqualCanonicalizing($gone)
        ->and($logs->pluck('person_id')->unique()->all())->toBe([$this->person->id])
        ->and((string) json_encode($logs))->not->toContain('5.25', 'lucose');
});

it('waits while something stands against it, and goes when that is over', function (Closure $begin, Closure $end): void {
    $value = ($this->takenBack)('5.5');
    $reason = $begin->call($this);
    ($this->run)();
    expect(Observation::query()->whereKey($value->id)->exists())->toBeTrue();

    $end->call($this, $reason);
    ($this->run)();
    expect(Observation::query()->whereKey($value->id)->exists())->toBeFalse();
})->with([
    'a legal hold' => [
        function () {
            return LegalHold::factory()->create(['person_id' => $this->person->id]);
        },
        function (LegalHold $hold) {
            $hold->forceFill(['released_by' => $hold->placed_by, 'released_at' => $this->clock->now(), 'release_reason' => 'The court order was lifted'])->save();
        },
    ],
    'a switched-off account' => [
        function () {
            return DeletionFixtures::off($this->person);
        },
        function ($request) {
            $request->forceFill(['status' => 'cancelled'])->save();
        },
    ],
]);

it('never removes a value that a doctor was shown, whatever its row says', function (): void {
    $alert = AlertFixtures::danger($this->user, $this->person);
    Observation::query()->whereKey($alert->observation_id)->update(['deleted_at' => $this->clock->now()]);

    ($this->run)();

    expect(Observation::query()->whereKey($alert->observation_id)->exists())->toBeTrue();
});

it('takes the hiding of a value away with the value, so that the list of hidden things has no line that leads nowhere', function (): void {
    $value = ($this->typed)('5.5');
    foreach ([null, PeopleFixtures::patient('Salma Khatun')[0]->id] as $from) {
        PrivacyRule::factory()->create(['person_id' => $this->person->id, 'item_type' => 'observation', 'item_id' => $value->id, 'hidden_from_user_id' => $from]);
    }

    app(DeleteObservation::class)->handle($this->user, $this->person->id, $value->id);

    expect(PrivacyRule::query()->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'privacy_rule.removed')->count())->toBe(2);
});
