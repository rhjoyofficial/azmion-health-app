<?php

declare(strict_types=1);

use App\Modules\AI\Actions\Helper\OpenTalk;
use App\Modules\DoctorPortal\Jobs\EndUnpaidChatsJob;
use App\Modules\DoctorPortal\Models\DoctorChat;
use App\Modules\DoctorPortal\Support\DoctorChatPurpose;
use App\Modules\DoctorPortal\Support\HelperChats;
use App\Modules\Payments\Actions\Checkout\StartPayment;
use Illuminate\Support\Facades\DB;
use Tests\Support\HelperScene;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\RacePair;

/*
 * A talk that waits for its money (plan-WP-21 point 17): the money comes in the moment in which the case ends, by the clock or because a
 * danger was found. Whoever is first counts, and money that buys nothing goes back whole.
 */

beforeEach(function (): void {
    $this->pair = new RacePair;
    $this->scene = $this->pair->committed(fn (): HelperScene => HelperScene::forARace());
    [$this->id, $this->payment] = $this->pair->committed(function (): array {
        Pay::books();
        $talkId = app(OpenTalk::class)->handle($this->scene->user, $this->scene->person->id)->id;
        $now = $this->scene->clock->now();
        $chat = app(HelperChats::class)->open($this->scene->person->id, $talkId, $this->scene->user->id, 'normal', ['My throat is dry.'], $now, $now->addHours(2), 200, $now->addMinutes(15));

        return [$chat->id, ''];
    });
    $this->payment = $this->pair->on(function (): string {
        app()->forgetScopedInstances();
        $payment = (string) app(StartPayment::class)->handle($this->scene->user, DoctorChatPurpose::TYPE, $this->id, false, 200)->paymentId;
        Pay::press($payment);

        return $payment;
    });
    $this->pays = fn (): string => Pay::check($this->payment)->status;
    $this->end = fn (): array => $this->pair->on(fn (): array => [DoctorChat::query()->findOrFail($this->id)->status, array_column(Pay::refunds(), 0)]);
});

afterEach(function (): void {
    $this->pair->on(fn () => DB::table('ledger_balances')->delete());
    $this->pair->down();
    $this->pair->committed(fn () => DB::table('ai_usage_days')->delete());
});

it('is paid or over when the money comes as the time runs out', function (string $level, bool $paidFirst): void {
    $this->scene->clock->set('2027-01-15 06:15:00');
    $ends = static function (): string {
        app()->call([new EndUnpaidChatsJob, 'handle']);

        return 'ran';
    };
    $answer = $paidFirst ? $this->pair->raceThenAgain($level, $this->pays, $ends) : $this->pair->raceThenAgain($level, $ends, $this->pays);

    expect($answer['error'])->toBeNull()->and($answer['waited'])->toBeTrue()
        ->and(($this->end)())->toBe($paidFirst ? ['waiting', []] : ['expired', ['hold_expired_paid']]);
})->with(RacePair::LEVELS)->with(['paid first' => true, 'over first' => false]);

it('is paid or gives way when the money comes as a danger is sent', function (string $level, bool $paidFirst): void {
    $ends = fn (): bool => app(HelperChats::class)->endUnpaid($this->id, 'danger');
    $answer = $paidFirst ? $this->pair->raceThenAgain($level, $this->pays, $ends) : $this->pair->raceThenAgain($level, $ends, $this->pays);

    expect($answer['error'])->toBeNull()->and($answer['waited'])->toBeTrue()
        ->and(($this->end)())->toBe($paidFirst ? ['waiting', []] : ['expired', ['hold_expired_paid']]);
})->with(RacePair::LEVELS)->with(['paid first' => true, 'danger first' => false]);
