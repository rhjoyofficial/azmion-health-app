<?php

declare(strict_types=1);

use App\Core\Time\TestClock;
use App\Modules\Booking\Actions\Referrals\AnswerReferral;
use App\Modules\Booking\Actions\Referrals\ExpireReferrals;
use App\Modules\Booking\Actions\Referrals\ProposeReferral;
use App\Modules\Booking\Models\Referral;
use App\Modules\Booking\Support\ReferralWish;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Database\Seeders\Foundation\PermissionCatalogueSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\RacePair;
use Tests\Support\ReferralFixtures as R;
use Tests\Support\RosterFixtures;

/*
 * The races of 12c (plan-WP-12, "Races"): two clicks on "yes" give one consent row; a yes against the end of its days gives one end;
 * two clicks of the doctor make one referral. Two connections that commit, at both levels. Everybody meets at the row of the person.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    Queue::fake();
    $this->marker = (string) Str::uuid7();
    usleep(2_000);
    $this->pair = new RacePair;
    [$this->user, $this->person, $this->login, $this->consult, $this->to, $this->referral] = $this->pair->committed(function (): array {
        BookingFixtures::shop();
        (new PermissionCatalogueSeeder)->run();
        (new NotificationTemplateSeeder)->run();
        [$user, $person] = BookingFixtures::patient();
        $doctor = RosterFixtures::doctor(['DUT'], 'Farhana Haque');
        $consult = R::over($user, $person, $doctor->id);
        $to = CalendarFixtures::doctor();

        return [$user, $person, RosterFixtures::login($doctor), $consult, $to, R::waits($consult, $to, ['kind' => 'second_opinion'])];
    });
    $this->yes = function (): string {
        app()->forgetScopedInstances();

        return app(AnswerReferral::class)->yes($this->user, $this->person->id, $this->referral->id, 1, 'en')->status;
    };
    $this->left = fn (): array => $this->pair->on(fn (): array => [Referral::query()->findOrFail($this->referral->id)->status, R::consents()]);
});

afterEach(function (): void {
    $this->pair->on(function (): void {
        DB::statement('SET session_replication_role = replica');
        DB::delete('DELETE FROM role_permissions WHERE role_id >= ?::uuid OR permission_id >= ?::uuid', [$this->marker, $this->marker]);
        DB::delete('DELETE FROM user_two_factor WHERE user_id >= ?::uuid', [$this->marker]);
    });
    $this->pair->down();
});

it('writes one consent for two clicks on "yes"', function (string $level): void {
    $second = $this->pair->raceThenAgain($level, $this->yes, $this->yes);

    expect([$second['waited'], $second['error'], $second['value']])->toBe([true, null, 'patient_consented'])
        ->and(($this->left)())->toBe(['patient_consented', ['given']]);
})->with(RacePair::LEVELS);

it('ends once when the yes comes as its days run out', function (string $level, bool $yesFirst): void {
    $expire = function (): string {
        app()->forgetScopedInstances();
        // The job looks one moment after the last day; the yes was sent one moment before it.
        TestClock::install('2027-03-01 06:00:00');

        return app(ExpireReferrals::class)->one($this->referral->id) ? 'closed' : 'left alone';
    };
    $second = $this->pair->raceThenAgain($level, $yesFirst ? $this->yes : $expire, $yesFirst ? $expire : $this->yes);

    expect($second['waited'])->toBeTrue()
        ->and(($this->left)())->toBe($yesFirst ? ['expired', ['given']] : ['expired', []])
        ->and($second[$yesFirst ? 'value' : 'error'])->toBe($yesFirst ? 'closed' : 'referral_closed');
})->with(RacePair::LEVELS)->with(['the yes first' => true, 'the end first' => false]);

it('makes one referral of two clicks of the doctor', function (string $level): void {
    $ask = function (): string {
        app()->forgetScopedInstances();

        return app(ProposeReferral::class)->handle($this->login, new ReferralWish($this->consult, 'referral', $this->to, null, R::REASON))->status;
    };
    $second = $this->pair->raceThenAgain($level, $ask, $ask);

    expect([$second['waited'], $second['error']])->toBe([true, 'referral_open_already'])
        ->and($this->pair->on(fn (): int => Referral::query()->where('from_consult_id', $this->consult)->where('kind', 'referral')->count()))->toBe(1);
})->with(RacePair::LEVELS);
