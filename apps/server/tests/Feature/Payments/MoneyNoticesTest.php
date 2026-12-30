<?php

declare(strict_types=1);

use App\Core\Notify\Models\Notification;
use App\Models\User;
use App\Modules\Payments\Actions\Checkout\SettlePayment;
use App\Modules\Payments\Actions\Refunds\OpenRefund;
use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Contracts\BankState;
use App\Modules\Payments\Contracts\BankTry;
use App\Modules\Payments\Events\RefundDone;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\MoneyNotices;
use App\Modules\Payments\Support\TranId;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\MyBookingFixtures;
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
            // Our own name is the one value: the seeder puts {{brand}} for it (plan-WP-15 decision 10).
            expect(str_replace('{{brand}}', '', $text->title.$text->body))->not->toContain('{{')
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
    app(SettlePayment::class)->handle((string) $started->paymentId, [new BankTry(BankState::Valid, 'B-1', 'V-1', 50000, isRisky: true)]);

    expect(Payment::query()->sole()->status)->toBe('on_hold')->and(($this->told)())->toBe([MoneyNotices::CHECKING])
        ->and(($this->told)($finance))->toBe([MoneyNotices::FOR_FINANCE_HELD])->and(($this->told)($locked))->toBe([])->and(($this->told)($office))->toBe([])
        ->and(($this->told)($before))->toBe([]);
});

it('tells the payer of another sum or currency that it goes back and that paying again is right, not that we are checking', function (int $paisa, string $currency): void {
    $finance = OfficeFixtures::office(['FIN'], 'Ann Office');
    $started = Pay::start($this->user, $this->booking->id);
    app(SettlePayment::class)->handle((string) $started->paymentId, [new BankTry(BankState::Valid, 'B-1', 'V-1', $paisa, $currency)]);

    expect(Payment::query()->sole()->status)->toBe('on_hold')->and(($this->told)())->toBe([MoneyNotices::WRONG_SUM])
        ->and(($this->told)($finance))->toBe([MoneyNotices::FOR_FINANCE_HELD]);
    foreach (['en' => ['goes back to you', 'you may pay again'], 'bn' => ['ফেরত যাবে', 'আবার টাকা দিতে পারেন']] as $locale => $says) {
        $body = (string) DB::table('notification_templates')->where('key', MoneyNotices::WRONG_SUM)->where('channel', 'in_app')->where('status', 'published')->where('locale', $locale)->value('body');
        expect($body)->toContain(...$says)->not->toMatch('/[0-9০-৯]|do not pay|দেবেন না/iu');
    }
})->with(['one taka less' => [49900, 'BDT'], 'dollars' => [50000, 'USD']]);

it('says where the money of a refund went, on rows as a real refund leaves them', function (string $case, array $told): void {
    $isMixed = $case === 'to both';
    if ($isMixed) {
        Pay::wallet($this->user->id, 120);
    }
    Pay::paid($this->user, $this->booking->id, useWallet: $isMixed, shown: $isMixed ? 380 : 500);
    Notification::query()->delete();
    MyBookingFixtures::cancel($this->user, $this->booking->id, 10000, $case === 'to the wallet' ? 'wallet' : 'original_method');
    app(SettleBookingDebts::class)->handle($this->booking->id);
    $row = Refund::query()->sole();
    if ($case === 'to the wallet after all') {
        DB::transaction(fn (): Refund => app(OpenRefund::class)->follow($row, intoWallet: true));
    } elseif ($case !== 'to the wallet') {
        // What the sending of group C does: nothing is left to send once the bank has it.
        $row->forceFill(['status' => 'initiated', 'gateway_refund_no' => TranId::next('R')])->save();
        $row->forceFill(['status' => 'succeeded', 'to_send_taka' => 0, 'completed_at' => $this->clock->now()])->save();
        RefundDone::dispatch($row->id);
    }

    expect(Refund::query()->where('status', 'succeeded')->sole()->to_send_taka)->toBe(0)->and(($this->told)())->toBe($told);
})->with([
    'to the card' => ['to the card', [MoneyNotices::REFUND_ON_ITS_WAY, MoneyNotices::REFUND_ARRIVED]],
    'to the wallet' => ['to the wallet', [MoneyNotices::REFUND_IN_WALLET]],
    'a part to each' => ['to both', [MoneyNotices::REFUND_ON_ITS_WAY, MoneyNotices::REFUND_ARRIVED]],
    'into the wallet instead' => ['to the wallet after all', [MoneyNotices::REFUND_ON_ITS_WAY, MoneyNotices::REFUND_IN_WALLET]],
]);

it('never lets a notice that fails spoil a payment', function (): void {
    Notification::creating(static fn (Notification $row) => str_starts_with($row->template_key, 'money.') ? throw new LogicException('out of order') : null);
    expect(Pay::paid($this->user, $this->booking->id)->status)->toBe('paid')->and(($this->told)())->toBe([]);
});
