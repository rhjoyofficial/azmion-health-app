<?php

declare(strict_types=1);

use App\Core\Reports\Report;
use App\Core\Reports\Reports;
use App\Core\Reports\Sight;
use App\Core\Reports\Span;
use App\Modules\Booking\Actions\Booking\CancelBooking;
use App\Modules\Booking\Support\CancelBy;
use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Contracts\MoneyFigures;
use App\Modules\Payments\Models\PayoutRun;
use App\Modules\Payments\Models\WithdrawalRequest;
use App\Modules\Support\Models\Review;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\DoctorMoneyFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures;
use Tests\Support\ReportFixtures as R;

/* The reports of the money and of the doctors (plan-WP-24 decisions 3, 6 and 9): read from the books, and never a second truth beside them. */

const WP24A_DAY = '2027-01-15';

beforeEach(function (): void {
    app()->setLocale('en');
    PayFixtures::boot();
    $this->finance = AccessFixtures::staff(['FIN']);
    $this->approver = AccessFixtures::staff(['APR']);
});

/** Two people pay the same doctor; the office calls one of them off with all the money back. */
function wp24a_paidAndBack(): string
{
    $doctorId = CalendarFixtures::doctor();
    $bookings = [];
    foreach (['2027-01-17 09:00', '2027-01-17 10:00'] as $at) {
        [$user, $person] = BookingFixtures::signedUp();
        $bookings[] = $booking = PayFixtures::booked($user, $person->id, BookingFixtures::slot($doctorId, $at));
        PayFixtures::paid($user, $booking->id);
    }
    app()->forgetScopedInstances();
    app(CancelBooking::class)->handle($bookings[1]->id, CancelBy::office(OfficeFixtures::office(), true, null, 'The patient called.', MyBookingFixtures::version($bookings[1]->id)));
    app(SettleBookingDebts::class)->handle($bookings[1]->id);
    PayFixtures::commitChecks();

    return $doctorId;
}

it('gives each report to those whose work it is', function (string $key, array $seen): void {
    $of = static fn (string $role): ?string => R::report($key)->sight(AccessFixtures::staff([$role]))?->value;

    expect(array_filter(array_combine($all = ['OPS', 'FIN', 'ADM', 'ML', 'APR'], array_map($of, $all))))->toBe($seen);
})->with([
    ['money', ['FIN' => 'rows', 'ADM' => 'rows', 'APR' => 'sums']],
    ['refunds', ['FIN' => 'rows', 'ADM' => 'rows']],
    ['payouts', ['FIN' => 'rows', 'ADM' => 'rows']],
    ['doctors', ['FIN' => 'rows', 'ADM' => 'rows', 'APR' => 'sums']],
    ['doctors_work', ['ML' => 'sums']],
]);

it('says of the money by day and speciality what the books say, and every row holds by itself', function (): void {
    wp24a_paidAndBack();
    $read = R::read('money', $this->finance, WP24A_DAY, WP24A_DAY);
    $books = app(MoneyFigures::class)->of(Span::day(WP24A_DAY));

    R::holds('money', $read);
    expect($read['sums'])->toMatchArray(['paid' => $books->paidTaka, 'back' => $books->backTaka, 'ours' => $books->oursTaka])
        ->and($read['sums'])->toMatchArray(['paid' => 2 * BookingFixtures::FEE, 'back' => BookingFixtures::FEE]);
    foreach ($read['rows'] as $row) {
        expect($row['paid'] + $row['owed'])->toBe($row['back'] + $row['doctors'] + $row['partners'] + $row['ours']);
    }
});

it('narrows the money to one speciality, its sums with it', function (): void {
    wp24a_paidAndBack();
    $field = (string) DB::table('bookings')->value('speciality_id');
    $other = CalendarFixtures::speciality();
    $read = R::read('money', $this->finance, WP24A_DAY, WP24A_DAY, ['field' => $field]);
    $none = R::read('money', $this->finance, WP24A_DAY, WP24A_DAY, ['field' => $other]);

    R::holds('money', $read);
    R::holds('money', $none);
    expect($read['sums']['paid'])->toBe(2 * BookingFixtures::FEE)->and($none['rows'])->toBe([])->and(array_filter($none['sums']))->toBe([]);
});

it('says what is open now to whoever sees rows, and to nobody else', function (): void {
    $money = R::report('money');

    expect(array_keys($money->now(Sight::Rows)))->toBe(['dues', 'wallets', 'to_send_back', 'to_doctors', 'to_partners', 'tokens'])
        ->and($money->now(Sight::Rows)['dues']['value'])->toBe(app(MoneyFigures::class)->open()['duesTaka'])
        ->and($money->now(Sight::Sums))->toBe([]);
});

it('says why money went back, and its sum is the one of the money report', function (): void {
    wp24a_paidAndBack();
    $read = R::read('refunds', $this->finance, WP24A_DAY, WP24A_DAY);

    R::holds('refunds', $read);
    expect($read['rows'])->toHaveCount(1)
        ->and($read['rows'][0]['back'])->toBe(BookingFixtures::FEE)
        ->and($read['rows'][0]['reason'])->not->toStartWith('reports.')
        ->and($read['sums'])->toBe(['back' => R::read('money', $this->finance, WP24A_DAY, WP24A_DAY)['sums']['back']]);
});

it('has a word for every reason and every state the database knows', function (): void {
    $words = json_decode((string) file_get_contents(lang_path('json/reports/en.json')), true);
    $known = static function (string $constraint): array {
        preg_match_all("/'([a-z_]+)'/", (string) DB::scalar('SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conname = ?', [$constraint]), $found);

        return $found[1];
    };
    $reasons = array_map(static fn (string $one): string => "reports.reason.{$one}", $known('refunds_reason_code_check'));
    $states = array_map(static fn (string $one): string => "reports.payout.{$one}", $known('payout_items_status_check'));

    expect($reasons)->not->toBe([])->and($states)->not->toBe([])->and(array_diff([...$reasons, ...$states], array_keys($words)))->toBe([]);
});

it('lists the batches by the day they were made for, one row for each doctor', function (): void {
    $ann = AccessFixtures::staff(['FIN']);
    $requests = [];
    foreach ([2000, 3500] as $taka) {
        $requests[] = DoctorMoneyFixtures::approved($ann, DoctorMoneyFixtures::doctor($taka), $taka);
    }
    DoctorMoneyFixtures::batch($ann, ...$requests);
    $read = R::read('payouts', $this->finance, '2027-01-18', '2027-01-18');

    R::holds('payouts', $read);
    expect($read['sums'])->toBe(['payouts' => 2, 'amount' => 5500])
        ->and($read['rows'][0])->toMatchArray(['batch_day' => '2027-01-18', 'doctor' => 'Dr. Calendar', 'payouts' => 1])
        ->and($read['rows'][0]['batch_state'])->not->toContain('money_office.')
        ->and(R::read('payouts', $this->finance, '2027-01-17', '2027-01-17'))->toBe(['rows' => [], 'sums' => ['payouts' => 0, 'amount' => 0]])
        ->and(PayoutRun::query()->count())->toBe(1)->and(WithdrawalRequest::query()->count())->toBe(2);
});

it('has a row for each doctor with their work and their money', function (): void {
    $doctorId = wp24a_paidAndBack();
    R::done(3, '2027-01-15T05:00:00Z', $doctorId);
    $read = R::read('doctors', $this->finance, WP24A_DAY, WP24A_DAY);
    $part = app(MoneyFigures::class)->ofDoctors(Span::day(WP24A_DAY))[$doctorId]['partTaka'];

    R::holds('doctors', $read);
    expect($read['rows'])->toHaveCount(1)
        ->and($read['rows'][0])->toMatchArray(['doctor' => 'Dr. Calendar', 'done' => 3, 'patient_absent' => 0, 'doctor_absent' => 0, 'wait_average' => 60, 'share' => $part]);
});

it('shows stars only while they are switched on, with one decimal', function (): void {
    $doctorId = CalendarFixtures::doctor();
    foreach ([5, 4, 4, 4] as $i => $stars) {
        $consult = R::done(1, "2027-01-15T0{$i}:00:00Z", $doctorId);
        Review::factory()->create(['consult_id' => $consult?->id, 'rating' => $stars])->forceFill(['status' => 'approved', 'moderated_by' => AccessFixtures::staff(['OPS'])->id, 'moderated_at' => '2027-01-15T06:00:00Z', 'comment' => 'Clear'])->save();
    }
    $shown = static function (bool $isOn): array {
        PayFixtures::set('reviews.ratings_enabled', $isOn);
        app()->forgetScopedInstances();

        return R::read('doctors', test()->finance, WP24A_DAY, WP24A_DAY)['rows'][0];
    };

    expect($shown(true)['stars'])->toBe('4.3')->and($shown(false))->not->toHaveKey('stars');
});

it('hides a doctor with few consults from whoever sees sums, with the money and the stars of that doctor', function (): void {
    $doctors = array_map(static fn (): string => CalendarFixtures::doctor(), [1, 2, 3]);
    foreach ([[$doctors[0], 9], [$doctors[1], 7], [$doctors[2], 2]] as [$doctorId, $many]) {
        R::done($many, '2026-12-10T05:00:00Z', $doctorId);
    }
    $read = R::read('doctors_work', AccessFixtures::staff(['ML']), '2026-12-01', '2026-12-31');
    $done = array_map(static fn (array $row): ?int => $row['done'] ?? null, $read['rows']);
    sort($done);

    // The small one, and the next smallest that would tell it.
    expect($done)->toBe([null, null, 9])->and($read['sums']['done'])->toBe(18)->and($read['rows'][0])->not->toHaveKey('share');
    foreach ($read['rows'] as $row) {
        expect(array_key_exists('done', $row))->toBe(array_key_exists('wait_average', $row));
    }
});

it('gives the approver months of money without the small ones', function (): void {
    wp24a_paidAndBack();
    $read = R::read('money', $this->approver, '2027-01-01', '2027-01-31');

    // Two people paid and nobody was seen yet: whoever knows the clinic would know them.
    expect($read['rows'])->toHaveCount(1)->and(array_keys($read['rows'][0]))->toBe(['month', 'field'])->and($read['sums'])->toBe([]);
});

it('is found by its key, and no two have the same', function (): void {
    $keys = collect(app()->tagged(Report::TAG))->map(static fn (Report $one): string => $one->key())->all();

    expect($keys)->toHaveCount(count(array_unique($keys)))->and(array_diff(['consults', 'money', 'refunds', 'payouts', 'doctors', 'doctors_work', 'complaints'], $keys))->toBe([])
        ->and(app(Reports::class)->get('nothing'))->toBeNull();
});
