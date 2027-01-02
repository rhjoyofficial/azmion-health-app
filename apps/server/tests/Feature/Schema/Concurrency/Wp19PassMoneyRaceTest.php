<?php

declare(strict_types=1);

use App\Core\Time\TestClock;
use App\Modules\Booking\Actions\DoctorOut\AnswerPass;
use App\Modules\Booking\Support\ShownConsent;
use App\Modules\DoctorPortal\Support\Intervention;
use App\Modules\Foundation\Models\UserRole;
use App\Modules\Payments\Models\DoctorEarning;
use App\Modules\Payments\Models\Payment;
use Database\Seeders\Foundation\PermissionCatalogueSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\DoctorOutFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\RacePair;

/*
 * The money for a dearer doctor arrives at the moment something else ends the offer (plan-WP-19 "Two at once", plan-WP-13 decision 32), with
 * the real doors of both sides: two connections that commit, at READ COMMITTED and at REPEATABLE READ, in both orders. Whatever wins: one
 * doctor has the consult, one live share, and each taka is with the consult or on its way back. 500 taka were paid; the other one costs 700.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    Queue::fake();
    $this->marker = (string) Str::uuid7();
    $this->pair = new RacePair;
    $this->pair->committed(fn () => DB::table('permissions')->doesntExist() ? (new PermissionCatalogueSeeder)->run() : null);
    [$this->user, $this->personId, $this->doctor, $this->login, $this->booking, $this->dear] = $this->pair->committed(function (): array {
        BookingFixtures::shop();
        Pay::books();
        [$user, $person] = BookingFixtures::patient();
        UserRole::factory()->code('PAT')->create(['user_id' => $user->id]);
        $doctor = CalendarFixtures::doctor();
        DoctorOutFixtures::works($doctor);
        $booking = Pay::booked($user, $person->id, BookingFixtures::slot($doctor, DoctorOutFixtures::AT));

        return [$user, $person->id, $doctor, DoctorOutFixtures::login($doctor), $booking, DoctorOutFixtures::colleague($doctor, 700)];
    });
    $first = (string) $this->pair->on(fn (): ?string => Pay::start($this->user, $this->booking->id)->paymentId);
    $this->pair->on(fn () => Pay::press($first));
    $this->pair->on(fn () => Pay::check($first));

    $this->offer = $this->pair->committed(fn (): Intervention => DoctorOutFixtures::pass($this->login, $this->booking, $this->dear, 700));
    $this->clock->advance('1 minute');
    $this->version = $this->pair->on(fn (): string => MyBookingFixtures::version($this->booking->id));
    $this->consent = new ShownConsent($this->pair->on(fn (): int => (int) DB::table('consent_documents')->where('key', 'consult_consent')->where('locale', 'en')->where('status', 'published')->value('version')), 'en');
    // They are at the bank for the difference and have pressed "pay".
    $this->payment = $this->pair->on(function (): string {
        $id = (string) wp19c_answer()->payNow($this->user, $this->personId, $this->booking->id, $this->offer->id, $this->consent, false, 200)->paymentId;
        Pay::press($id);

        return $id;
    });
});

afterEach(function (): void {
    $this->pair->on(fn () => DB::table('ledger_balances')->delete());
    // The grants have no id of their own, so RacePair does not find them.
    $this->pair->on(fn () => DB::transaction(function (): void {
        DB::statement('SET LOCAL session_replication_role = replica');
        DB::delete('DELETE FROM role_permissions WHERE permission_id >= ?::uuid', [$this->marker]);
    }));
    $this->pair->down();
});

function wp19c_answer(): AnswerPass
{
    app()->forgetScopedInstances();

    return app(AnswerPass::class);
}

it('one of the two counts, and no taka is lost', function (string $level, string $what, bool $moneyFirst): void {
    $arrives = fn (): string => trim(Pay::check($this->payment)->status.' '.Payment::query()->findOrFail($this->payment)->unused_reason);
    if ($what === 'over') {
        $this->clock->advance('2 hours');
    }
    $other = function () use ($what): string {
        match ($what) {
            'later' => wp19c_answer()->payLater($this->user, $this->personId, $this->booking->id, $this->offer->id, $this->consent),
            'no' => wp19c_answer()->decline($this->user, $this->personId, $this->booking->id, $this->offer->id),
            'over' => wp19c_answer()->lapse($this->offer->id),
            'the doctor cancels' => DoctorOutFixtures::cancel($this->login, $this->booking, null, $this->version),
        };

        return $what;
    };

    $answer = $moneyFirst ? $this->pair->raceThenAgain($level, $arrives, $other) : $this->pair->raceThenAgain($level, $other, $arrives);

    // Money that comes after the end of the offer never moves the consult, whoever was first.
    $moneyMoves = $moneyFirst && $what !== 'over';
    [$status, $doctor, $taka] = $this->pair->on(fn (): array => array_values((array) DB::table('bookings')->where('id', $this->booking->id)->first(['status', 'doctor_id', 'fee_taka'])));
    $withNew = $moneyMoves || $what === 'later';
    expect($answer['waited'])->toBeTrue()
        ->and([$status, $doctor === $this->dear, (int) $taka])->toBe([$what === 'the doctor cancels' && ! $moneyFirst ? 'cancelled' : 'confirmed', $withNew, $withNew ? 700 : 500])
        ->and($this->pair->on(fn (): int => DoctorEarning::query()->where('booking_id', $this->booking->id)->whereNull('ended_at')->count()))->toBe(1)
        ->and($this->pair->on(static fn (): array => Pay::balances()))->toBe(match (true) {
            $moneyMoves => [1100 => 700, 2100 => 560, 4110 => 140],
            $what === 'later' => [1100 => 700, 1200 => 200, 2100 => 560, 2210 => 200, 4110 => 140],
            default => [1100 => 700, 2100 => 400, 2210 => 200, 4110 => 100],
        })
        ->and($this->pair->on(fn (): string => CalendarFixtures::state(DoctorOutFixtures::slotOf($this->dear))[0]))->toBe($withNew ? 'booked' : 'open');
    if (! $moneyFirst) {
        expect($answer)->toMatchArray(['value' => 'paid too_late', 'error' => null]);
    } elseif ($what === 'the doctor cancels') {
        // It is another doctor's booking by then, so for the first one it does not exist any more.
        expect($answer['error'])->toContain('NotFoundHttpException');
    } elseif ($what === 'over') {
        expect($answer['error'])->toBeNull();
    }
})->with(RacePair::LEVELS)->with(['later', 'no', 'over', 'the doctor cancels'])->with(['the money first' => true, 'the money second' => false]);
