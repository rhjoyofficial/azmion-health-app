<?php

declare(strict_types=1);

use App\Core\Notify\Models\Notification;
use App\Models\User;
use App\Modules\Payments\Actions\Checkout\SettlePayment;
use App\Modules\Payments\Contracts\BankState;
use App\Modules\Payments\Contracts\BankTry;
use App\Modules\Payments\Events\RefundDecided;
use App\Modules\Payments\Events\RefundDone;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\MoneyNotices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;

uses(RefreshDatabase::class);

/*
 * plan-WP-13 decision 49: what a notice about money may say, who gets it, and when. It lies on the first page of a phone that somebody
 * else may hold: no sum, no doctor, no speciality, no health word.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));
    $this->told = fn (?User $who = null): array => Notification::query()->where('user_id', ($who ?? $this->user)->id)->where('template_key', 'like', 'money.%')
        ->orderBy('id')->pluck('template_key')->all();
});

it('has a text in both languages for every notice, and no text names anything', function (): void {
    foreach ((new ReflectionClass(MoneyNotices::class))->getConstants() as $key) {
        $texts = DB::table('notification_templates')->where('key', $key)->where('channel', 'in_app')->where('status', 'published')->get();
        expect($texts->pluck('locale')->sort()->values()->all())->toBe(['bn', 'en'], $key);
        foreach ($texts as $text) {
            expect($text->title.$text->body)->not->toContain('{{')
                ->and(preg_match('/doctor|consult|health|ill|\x{09A1}\x{09BE}\x{0995}\x{09CD}\x{09A4}\x{09BE}\x{09B0}|\x{09B0}\x{09CB}\x{0997}/iu', str_replace(['still', 'will'], '', $text->title.' '.$text->body)))->toBe(0, "{$key} {$text->locale}");
        }
    }
});

it('tells the one who paid, not the whole family, and leads to the payment', function (): void {
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings', 'payments']);
    Pay::paid($this->user, $this->booking->id);
    $row = Notification::query()->where('template_key', MoneyNotices::PAID)->sole();

    expect($row->user_id)->toBe($this->user->id)->and($row->data)->toBe(['id' => Payment::query()->sole()->checkout_id, 'type' => 'checkout'])
        ->and(($this->told)($caregiver))->toBe([]);
});

it('tells the payer that we are checking, and everybody of finance who may decide it', function (): void {
    [$finance, $locked, $office, $before] = [OfficeFixtures::office(['FIN'], 'Ann Office'), OfficeFixtures::office(['FIN'], 'Ben Office'), OfficeFixtures::office(['OPS'], 'Cem Office'), OfficeFixtures::office(['FIN'], 'Dan Office')];
    $locked->forceFill(['status' => 'locked'])->save();
    DB::table('user_roles')->where('user_id', $before->id)->update(['revoked_at' => $this->clock->now()]);
    $started = Pay::start($this->user, $this->booking->id);
    app(SettlePayment::class)->handle((string) $started->paymentId, [new BankTry(BankState::Valid, 'B-1', 'V-1', 1)]);

    expect(Payment::query()->sole()->status)->toBe('on_hold')->and(($this->told)())->toBe([MoneyNotices::CHECKING])
        ->and(($this->told)($finance))->toBe([MoneyNotices::FOR_FINANCE_HELD])->and(($this->told)($locked))->toBe([])->and(($this->told)($office))->toBe([])
        ->and(($this->told)($before))->toBe([]);
});

it('says once that money comes back: on its way to the card, or in the wallet already', function (): void {
    $payment = Pay::paid($this->user, $this->booking->id);
    Notification::query()->delete();
    $row = static fn (array $values): string => Refund::factory()->walkedTo('approved')->create(['checkout_id' => $payment->checkout_id, 'payment_id' => $payment->id, ...$values])->id;
    $card = $row(['amount_taka' => 300, 'cash_taka' => 300, 'to_send_taka' => 300]);
    $wallet = $row(['amount_taka' => 200, 'cash_taka' => 0, 'wallet_taka' => 200, 'to_send_taka' => 0, 'destination' => 'wallet']);

    RefundDecided::dispatch($card);
    RefundDecided::dispatch($wallet);
    expect(($this->told)())->toBe([MoneyNotices::REFUND_ON_ITS_WAY]);
    RefundDone::dispatch($wallet);
    RefundDone::dispatch($card);
    expect(($this->told)())->toBe([MoneyNotices::REFUND_ON_ITS_WAY, MoneyNotices::REFUND_IN_WALLET, MoneyNotices::REFUND_ARRIVED]);
});

it('never lets a notice that fails spoil a payment', function (): void {
    Notification::creating(static fn (Notification $row) => str_starts_with($row->template_key, 'money.') ? throw new LogicException('out of order') : null);
    expect(Pay::paid($this->user, $this->booking->id)->status)->toBe('paid')->and(($this->told)())->toBe([]);
});
