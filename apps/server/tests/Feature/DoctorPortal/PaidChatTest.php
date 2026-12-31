<?php

declare(strict_types=1);

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\DoctorPortal\Jobs\EndUnpaidChatsJob;
use App\Modules\DoctorPortal\Models\DoctorChat;
use App\Modules\DoctorPortal\Support\DoctorChatPurpose;
use App\Modules\Payments\Actions\Checkout\StartedPayment;
use App\Modules\Payments\Actions\Checkout\StartPayment;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Support\PaymentProblem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\AiServiceFake;
use Tests\Support\BookingFixtures;
use Tests\Support\HelperPagesContract;
use Tests\Support\HelperScene;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PaymentPagesContract;
use Tests\Support\PeopleFixtures;
use Tests\Support\QueueFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\RxFixtures;

uses(RefreshDatabase::class);

/*
 * A talk with a fee (RT-47, plan-WP-21 point 17): it waits for its money, no doctor sees it before, and it ends when nobody pays. A danger
 * never waits for money.
 */

beforeEach(function (): void {
    $this->withoutVite();
    $this->scene = HelperScene::signedUp();
    Pay::books();
    $this->ann = RosterFixtures::doctor(['DUT'], 'Farhana Haque');
    $this->shift = QueueFixtures::shift($this->ann);
    AiServiceFake::setting('doctor_chat.fee_taka', 200);
    $this->scene->open();
});

afterEach(function (): void {
    Pay::commitChecks();
});

function paid21_send(HelperScene $scene, string $text = 'Can I stop taking my tablets?'): DoctorChat
{
    $scene->say($text);
    $lines = DB::table('ai_chat_messages')->where('session_id', $scene->talkId)->where('role', 'user')->pluck('id')->all();

    return DoctorChat::query()->findOrFail($scene->call('POST', "talks/{$scene->talkId}/send", ['lines' => $lines])->assertCreated()->json('id'));
}

function paid21_start(User $user, string $chatId, int $shown = 200, bool $useWallet = false): StartedPayment
{
    app()->forgetScopedInstances();
    $started = app(StartPayment::class)->handle($user, DoctorChatPurpose::TYPE, $chatId, $useWallet, $shown);
    Pay::commitChecks();

    return $started;
}

function paid21_pay(User $user, string $chatId, int $shown = 200): Payment
{
    $started = paid21_start($user, $chatId, $shown);
    Pay::press((string) $started->paymentId);

    return Pay::check((string) $started->paymentId);
}

function paid21_end(): void
{
    app()->forgetScopedInstances();
    app()->call([new EndUnpaidChatsJob, 'handle']);
}

/** @return array<string, mixed> */
function paid21_page(User $as, string $chatId): array
{
    app()->forgetScopedInstances();
    PeopleFixtures::web($as);

    return PeopleFixtures::page("/app/doctor-chats/{$chatId}")['chat'];
}

/** What the doctor on duty is answered: the claim of a case. */
function paid21_claim(object $test, string $chatId): int
{
    RxFixtures::onConsole(RosterFixtures::login($test->ann));

    return $test->postJson("/console/chats/{$chatId}/claim")->getStatusCode();
}

describe('before the money', function (): void {
    it('keeps the fee of the moment it was sent, for as long as a place is held, and shows it to no doctor', function (): void {
        $chat = paid21_send($this->scene);
        AiServiceFake::setting('doctor_chat.fee_taka', 300);

        expect($chat->only(['status', 'fee_taka', 'checkout_id', 'assigned_doctor_id']))->toBe(['status' => 'awaiting_payment', 'fee_taka' => 200, 'checkout_id' => null, 'assigned_doctor_id' => null])
            ->and($chat->pay_by?->equalTo(app(Clock::class)->now()->addMinutes(15)))->toBeTrue()
            ->and(paid21_claim($this, $chat->id))->not->toBe(200)
            ->and($chat->refresh()->status)->toBe('awaiting_payment');
    });

    it('says on the page of the case what it costs and where to pay', function (): void {
        $chat = paid21_send($this->scene);
        $page = paid21_page($this->scene->user, $chat->id);

        expect($page['state'])->toBe('unpaid')->and($page['fee'])->toBe(['taka' => 200, 'payBy' => $chat->pay_by?->toIso8601ZuluString(),
            'payUrl' => "/app/people/{$this->scene->person->id}/doctor-chats/{$chat->id}/pay"])
            ->and(HelperPagesContract::mismatches('DoctorAnswer', $page))->toBe([]);
    });

    it('says in the talk what sending costs, and nothing once a danger was found', function (): void {
        $this->scene->say('Can I stop taking my tablets?');
        $fee = fn (): mixed => $this->scene->call('GET', "talks/{$this->scene->talkId}")->json('doctor.feeTaka');

        expect($fee())->toBe(200);
        $this->scene->say(HelperScene::DANGER);
        expect($fee())->toBe(0);
    });
});

describe('the money', function (): void {
    it('sends it to the doctors, and the time to answer counts from then', function (): void {
        $chat = paid21_send($this->scene);
        $this->scene->clock->advance('+5 minutes');
        $payment = paid21_pay($this->scene->user, $chat->id);
        $chat->refresh();
        $hours = (int) DB::table('setting_definitions')->where('key', 'doctor_chat.answer_hours')->value('default_value');

        expect($payment->status)->toBe('paid')->and($chat->status)->toBe('waiting')->and($chat->checkout_id)->toBe($payment->checkout_id)
            ->and($chat->sla_due_at->equalTo(app(Clock::class)->now()->addHours($hours)))->toBeTrue()
            // The doctor on duty is paid by the hour: all of it is ours.
            ->and(Pay::balances())->toBe([1100 => 200, 4110 => 200])->and(Pay::basket())->toBe(['paid', 200, 0, 0, 200])
            ->and(paid21_page($this->scene->user, $chat->id)['state'])->toBe('waiting')
            ->and(paid21_claim($this, $chat->id))->toBe(200);
    });

    it('comes out of the wallet at once', function (): void {
        Pay::wallet($this->scene->user->id, 500);
        $chat = paid21_send($this->scene);
        $started = paid21_start($this->scene->user, $chat->id, 0, useWallet: true);

        expect($started->address)->toBeNull()->and($chat->refresh()->status)->toBe('waiting')->and(Pay::balances())->toBe([1000 => 500, 2200 => 300, 4110 => 200]);
    });

    it('buys it also a little late, as long as nobody ended it; afterwards it goes back', function (bool $isEnded): void {
        $chat = paid21_send($this->scene);
        $started = paid21_start($this->scene->user, $chat->id);
        Pay::press((string) $started->paymentId);
        $this->scene->clock->set($chat->pay_by->addSecond());
        if ($isEnded) {
            paid21_end();
        }
        Pay::check((string) $started->paymentId);

        expect($chat->refresh()->status)->toBe($isEnded ? 'expired' : 'waiting')
            ->and(Pay::balances()[4110] ?? 0)->toBe($isEnded ? 0 : 200);
    })->with(['late' => [false], 'ended' => [true]]);

    it('is given once', function (): void {
        $chat = paid21_send($this->scene);
        paid21_pay($this->scene->user, $chat->id);

        expect(fn () => paid21_start($this->scene->user, $chat->id))->toThrow(PaymentProblem::class)
            ->and(Checkout::query()->count())->toBe(1);
    });
});

describe('without the money', function (): void {
    it('ends when the time is over, and the talk may be sent again', function (): void {
        $chat = paid21_send($this->scene);
        $this->scene->clock->set($chat->pay_by->subSecond());
        paid21_end();
        expect($chat->refresh()->status)->toBe('awaiting_payment');

        $this->scene->clock->set($chat->pay_by);
        paid21_end();
        expect($chat->refresh()->status)->toBe('expired')->and(paid21_page($this->scene->user, $chat->id)['state'])->toBe('unpaid_ended')
            ->and($this->scene->call('GET', "talks/{$this->scene->talkId}")->json('doctor.chatId'))->toBeNull()
            ->and(paid21_send($this->scene, 'Which dose is right for me?')->id)->not->toBe($chat->id);
    });

    it('does not count for the most of a day', function (): void {
        AiServiceFake::setting('ai.helper.sends_per_day', 1);
        $first = paid21_send($this->scene);
        $this->scene->clock->set($first->pay_by);
        paid21_end();

        expect(paid21_send($this->scene, 'Which dose is right for me?')->status)->toBe('awaiting_payment');
    });
});

describe('a danger', function (): void {
    it('is free and goes at once', function (): void {
        expect(paid21_send($this->scene, HelperScene::DANGER)->only(['status', 'fee_taka', 'pay_by']))->toBe(['status' => 'waiting', 'fee_taka' => 0, 'pay_by' => null]);
    });

    it('takes the place of a case that waits for its money, whose money goes back', function (): void {
        $chat = paid21_send($this->scene);
        $started = paid21_start($this->scene->user, $chat->id);
        Pay::press((string) $started->paymentId);
        $free = paid21_send($this->scene, HelperScene::DANGER);
        Pay::check((string) $started->paymentId);

        expect($chat->refresh()->status)->toBe('expired')->and($free->only(['status', 'fee_taka']))->toBe(['status' => 'waiting', 'fee_taka' => 0])
            ->and(Pay::balances()[4110] ?? 0)->toBe(0);
    });

    it('can be sent from the talk while the first case waits for its money', function (): void {
        paid21_send($this->scene);
        $this->scene->say(HelperScene::DANGER);

        expect($this->scene->call('GET', "talks/{$this->scene->talkId}")->json('doctor.chatId'))->toBeNull();
    });
});

describe('who may pay', function (): void {
    it('is asked: the leave to act and the payments', function (): void {
        $chat = paid21_send($this->scene);
        $acts = BookingFixtures::caregiver($this->scene->person, ['act_for']);
        $pays = BookingFixtures::caregiver($this->scene->person, ['payments', 'bookings']);
        [$stranger] = BookingFixtures::patient('Nobody', '1991-01-01');

        foreach ([$acts, $pays, $stranger] as $who) {
            expect(fn () => paid21_start($who, $chat->id))->toThrow(NotFoundHttpException::class);
        }
        expect($chat->refresh()->status)->toBe('awaiting_payment')->and(Checkout::query()->count())->toBe(0);
    });

    it('is asked at the pages too, and an address with another person is a 404', function (): void {
        $chat = paid21_send($this->scene);
        $page = "/app/people/{$this->scene->person->id}/doctor-chats/{$chat->id}/pay";
        [$stranger, $other] = BookingFixtures::signedUp('Nobody', '1991-01-01');
        PeopleFixtures::web($stranger);
        foreach ([$page, "/app/people/{$other->id}/doctor-chats/{$chat->id}/pay"] as $url) {
            app()->forgetScopedInstances();
            PeopleFixtures::visit($url)->assertNotFound();
            app()->forgetScopedInstances();
            PeopleFixtures::form('POST', $url, ['total' => 200, 'use_wallet' => false])->assertNotFound();
        }
        app()->forgetScopedInstances();
        PeopleFixtures::web($this->scene->user);
        $props = PeopleFixtures::page($page);

        expect($props['payUrl'])->toBe($page)->and($props['bookingUrl'])->toBe("/app/doctor-chats/{$chat->id}")->and($props['isChat'])->toBeTrue()
            ->and($props['withoutWallet']['to_pay_taka'])->toBe(200)->and($props['discount']['url'] ?? null)->toBe("{$page}/quote")
            ->and(PaymentPagesContract::mismatches('patient/payments/pay', $props))->toBe([]);
    });

    it('says its price again without writing anything, and only for the person of the address', function (): void {
        $chat = paid21_send($this->scene);
        [, $other] = BookingFixtures::signedUp('Nobody', '1991-01-01');
        app()->forgetScopedInstances();
        PeopleFixtures::web($this->scene->user);
        $ask = fn (string $personId) => $this->postJson("/app/people/{$personId}/doctor-chats/{$chat->id}/pay/quote", ['use_tokens' => false]);

        expect($ask($this->scene->person->id)->assertOk()->json('withoutWallet.to_pay_taka'))->toBe(200)->and(Checkout::query()->count())->toBe(0);
        app()->forgetScopedInstances();
        $ask($other->id)->assertNotFound();
    });

    it('sends whoever comes back after paying to the case', function (): void {
        $chat = paid21_send($this->scene);
        paid21_pay($this->scene->user, $chat->id);
        app()->forgetScopedInstances();
        PeopleFixtures::web($this->scene->user);

        PeopleFixtures::visit("/app/people/{$this->scene->person->id}/doctor-chats/{$chat->id}/pay")->assertRedirect("/app/doctor-chats/{$chat->id}");
    });
});

it('is quoted and paid by the app too', function (): void {
    $chat = paid21_send($this->scene);
    app()->forgetScopedInstances();
    $headers = PeopleFixtures::app($this->scene->user);
    PeopleFixtures::api('GET', "/api/v1/doctor-chats/{$chat->id}/checkout", [], $headers)->assertOk()->assertJsonPath('data.without_wallet.to_pay_taka', 200);
    PeopleFixtures::api('POST', "/api/v1/doctor-chats/{$chat->id}/checkout", ['total' => 200, 'use_wallet' => false], [...$headers, 'Idempotency-Key' => (string) Str::uuid()])->assertSuccessful();

    expect(Checkout::query()->sole()->only(['purpose_type', 'purpose_id', 'subtotal_taka']))->toBe(['purpose_type' => 'doctor_chat', 'purpose_id' => $chat->id, 'subtotal_taka' => 200]);
});
