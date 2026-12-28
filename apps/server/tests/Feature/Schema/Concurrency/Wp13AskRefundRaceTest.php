<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Support\AccountPermissions;
use App\Modules\Payments\Actions\Refunds\AskRefund;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\RefundRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\RacePair;

/* Two windows ask for the money back at once (plan-WP-13 decision 26): both get the one request, and nobody a broken page. */

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    Queue::fake();
    app()->bind(PermissionLookup::class, fn (): PermissionLookup => new class implements PermissionLookup
    {
        public function permissionsFor(User $user): array
        {
            return [AccountPermissions::ACTING_FOR];
        }
    });
    $this->pair = new RacePair;
});

afterEach(function (): void {
    $this->pair->on(fn () => DB::table('ledger_balances')->delete());
    $this->pair->down();
});

it('writes one request when two windows ask', function (string $level): void {
    [$user, $basketId] = $this->pair->committed(function (): array {
        BookingFixtures::shop();
        Pay::books();
        [$user, $person] = BookingFixtures::patient();
        Pay::paid($user, Pay::booked($user, $person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'))->id);

        return [$user, Checkout::query()->where('payer_user_id', $user->id)->sole()->id];
    });
    $ask = fn (): string => app(AskRefund::class)->byPayer($user, $basketId, 'Please')->id;

    $answer = $this->pair->raceThenAgain($level, $ask, $ask);

    $rows = $this->pair->on(fn (): array => RefundRequest::query()->where('checkout_id', $basketId)->pluck('id')->all());
    expect($rows)->toHaveCount(1)->and($answer)->toBe(['waited' => true, 'value' => $rows[0], 'error' => null]);
})->with(RacePair::LEVELS);
