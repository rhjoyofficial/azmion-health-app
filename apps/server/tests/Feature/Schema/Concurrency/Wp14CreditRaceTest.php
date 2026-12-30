<?php

declare(strict_types=1);

use App\Modules\Calls\Actions\Room\EndCall;
use App\Modules\Payments\Contracts\ConsultFinal;
use App\Modules\Payments\Support\NothingEarned;
use App\Modules\Perks\Models\PerkCredit;
use App\Modules\Perks\Support\ConsultCredits;
use Tests\Support\CallScene;
use Tests\Support\MyBookingFixtures;
use Tests\Support\RacePair;

/*
 * One finished consult counts once, also when two people finish it in the same moment (plan-WP-14 decision 6).
 */

beforeEach(function (): void {
    $this->pair = new RacePair;
    $this->scene = CallScene::inARace($this->pair);
});

afterEach(function (): void {
    CallScene::afterTheRace($this->pair);
    $this->pair->down();
});

it('writes one waiting row for one consult', function (string $level): void {
    // The end of the call writes nothing here: the two below do it.
    app()->instance(ConsultFinal::class, new NothingEarned);
    $this->pair->on(function (): void {
        MyBookingFixtures::basket($this->scene->bookingRow());
        $this->scene->talking(330);
        app()->forgetScopedInstances();
        app(EndCall::class)->byDoctor($this->scene->consultId, $this->scene->doctorLogin);
    });
    $bookingId = $this->scene->bookingId;
    $credits = static function () use ($bookingId): bool {
        app(ConsultCredits::class)->credit($bookingId);

        return true;
    };
    expect($this->pair->on(fn (): int => PerkCredit::query()->count()))->toBe(0);

    $answer = $this->pair->raceThenAgain($level, $credits, $credits);

    expect($answer)->toBe(['waited' => true, 'value' => true, 'error' => null])->and($this->pair->on(fn (): int => PerkCredit::query()->count()))->toBe(1);
})->with(RacePair::LEVELS);
