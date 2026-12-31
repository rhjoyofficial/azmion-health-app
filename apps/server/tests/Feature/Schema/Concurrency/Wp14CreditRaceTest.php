<?php

declare(strict_types=1);

use App\Modules\Calls\Actions\Room\EndCall;
use App\Modules\Calls\Actions\Room\KeepTheLook;
use App\Modules\Calls\Actions\Room\LookAtRoom;
use App\Modules\Payments\Contracts\ConsultFinal;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Support\NothingEarned;
use App\Modules\Perks\Models\PerkCredit;
use App\Modules\Perks\Support\ConsultCredits;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\CalendarFixtures;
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

/** The queue is a fake one here, so the room is looked at by hand. */
function credit14_run(CallScene $scene, int $seconds): void
{
    for ($left = $seconds; $left > 0; $left -= 15) {
        $scene->clock->advance('15 seconds');
        app()->forgetScopedInstances();
        app(KeepTheLook::class)->handle('main');
        app(LookAtRoom::class)->handle($scene->session()->id);
    }
}

it('writes one waiting row for one consult', function (string $level): void {
    // The end of the call writes nothing here: the two below do it.
    app()->instance(ConsultFinal::class, new NothingEarned);
    Exceptions::fake()->throwOnReport();
    $this->pair->committed(function (): void {
        // With its payment: a paid basket without one cannot be committed.
        $basket = MyBookingFixtures::basket($this->scene->bookingRow());
        Payment::factory()->paid()->create(['checkout_id' => $basket->id, 'amount_taka' => $basket->total_taka]);
        $this->scene->clock->set(CalendarFixtures::at(CallScene::AT));
        $this->scene->enter($this->scene->doctorLogin);
        $this->scene->enter($this->scene->patient);
        credit14_run($this->scene, 15);
        $this->scene->start();
        credit14_run($this->scene, 345);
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
