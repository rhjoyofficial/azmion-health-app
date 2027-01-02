<?php

declare(strict_types=1);

use App\Core\Desk\DeskLine;
use App\Core\Desk\DeskWork;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Admin\Models\Incident;
use App\Modules\Admin\Models\QualityReview;
use App\Modules\Admin\Models\RecordingRequest;
use App\Modules\Calls\Models\Consult;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\MoneyDifference;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PayoutRun;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Models\WalletPayout;
use App\Modules\Payments\Models\WithdrawalRequest;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Support\Models\Complaint;
use App\Modules\Support\Models\ContactMessage;
use App\Modules\Support\Models\Review;
use App\Modules\Support\Models\SupportTask;
use App\Modules\Support\Models\SupportThread;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\PayFixtures;
use Tests\Support\SupportFixtures;

/*
 * The desk (AD-04; plan-WP-24 decision 5): one list of "somebody must do something". Each module counts its own work with the question of the
 * page the line opens; late ones on top; one that cannot be read leaves its line and nothing else.
 */

beforeEach(function (): void {
    $this->withoutVite();
    TestClock::install('2027-01-15 06:00:00');
    AccessFixtures::boot();
    PayFixtures::books();
    Cache::flush();
});

/** @return array<string, array<string, mixed>> */
function wp24a_desk(User $staff): array
{
    return array_column(SupportFixtures::page($staff, '/admin')['work']['desk'], null, 'key');
}

/** @return array<string, array{0: list<string>, 1: string|null, 2: Closure(User): mixed}> key => who sees it, the page, how one comes to be */
function wp24a_kinds(): array
{
    $ended = ['started_at' => '2027-01-14T04:00:00Z', 'ended_at' => '2027-01-14T04:10:00Z'];

    return [
        'complaints' => [['OPS', 'ADM'], '/admin/complaints', fn () => Complaint::factory()->create()],
        'contact' => [['OPS', 'ADM'], '/admin/support/contact', fn () => ContactMessage::factory()->create()],
        'support_chats' => [['OPS', 'ADM'], '/admin/support', fn () => SupportThread::factory()->create(['last_message_at' => '2027-01-15T05:00:00Z'])],
        'support_tasks' => [['OPS', 'ADM'], '/admin/support/tasks', fn () => SupportTask::factory()->create()],
        'reviews' => [['OPS', 'ADM'], '/admin/reviews', fn () => Review::factory()->create()],
        'consults_waiting' => [['OPS', 'FIN'], '/admin/consults/waiting', fn () => Consult::factory()->inProgress()->create(['status' => 'ended', ...$ended])],
        'unsigned' => [['OPS', 'ML', 'ADM'], null, fn () => Consult::factory()->inProgress()->create(['status' => 'ended', 'service_outcome' => 'enough', ...$ended])],
        'phone_moves' => [['OPS', 'ADM'], '/admin/phone-moves', fn () => PhoneChangeRequest::factory()->support()->create()],
        'data_requests' => [['OPS', 'ML', 'ADM'], '/admin/data-requests', fn () => DataRightsRequest::factory()->create()],
        'doctor_applications' => [['ML', 'ADM'], '/admin/doctor-applications', fn () => Doctor::factory()->create(['status' => 'applied', 'submitted_at' => '2027-01-15T05:00:00Z'])],
        'videos' => [['ML', 'ADM'], '/admin/videos/review', fn () => HealthVideo::factory()->at('in_review')->create()],
        'recording_requests' => [['ML', 'ADM'], '/admin/recording-requests?filter[status]=requested', fn () => RecordingRequest::factory()->create()],
        'incidents' => [['ML', 'ADM'], '/admin/incidents?filter[waits]=1', fn () => Incident::factory()->create(['severity' => 'severe'])],
        'quality_reviews' => [['ML'], '/admin/quality-reviews?filter[status]=assigned', fn (User $staff) => QualityReview::factory()->create(['reviewer_id' => $staff->id])],
        'orders_late' => [['OPS', 'ADM'], '/admin/service-orders?filter[state]=late', fn () => ServiceOrder::factory()->medicine()->create(['status' => 'requested', 'sent_at' => '2027-01-10T05:00:00Z'])],
        'orders_to_call' => [['OPS', 'ADM'], '/admin/service-orders?filter[state]=call', fn () => ServiceOrder::factory()->medicine()->create(['call_due_at' => '2027-01-15T05:00:00Z'])],
        'held_payments' => [['FIN', 'ADM'], '/admin/money/payments?filter[status]=on_hold', fn () => Payment::factory()->create(['status' => 'on_hold', 'hold_reason' => 'amount', 'confirmed_paisa' => 100])],
        'second_person' => [['FIN', 'ADM'], '/admin/money', fn () => MoneyApproval::factory()->create()],
        'withdrawals' => [['FIN'], '/admin/money/withdrawals', fn () => WithdrawalRequest::factory()->create()],
        // The day of the plan was Thursday, yesterday.
        'batch_due' => [['FIN'], '/admin/money/withdrawals', fn () => WithdrawalRequest::factory()->approved()->create(['decided_at' => '2027-01-13T05:00:00Z'])],
        'payout_batches' => [['FIN', 'ADM'], '/admin/money/batches', fn () => PayoutRun::factory()->create()],
        'differences' => [['FIN', 'ADM'], '/admin/money/differences', fn () => MoneyDifference::factory()->create()],
        'wallet_payouts' => [['FIN'], '/admin/money/wallet-payouts', fn () => WalletPayout::factory()->create()],
    ];
}

it('shows a line to whoever does that work, with the page it is done on, and to nobody else', function (string $key): void {
    [$roles, $url, $make] = wp24a_kinds()[$key];
    foreach (['OPS', 'FIN', 'CE', 'ML', 'ADM', 'APR'] as $role) {
        $staff = AccessFixtures::staff([$role]);
        DB::beginTransaction();
        $make($staff);
        $line = wp24a_desk($staff)[$key] ?? null;
        DB::rollBack();

        expect($line === null ? null : [$line['count'], $line['isUnread'], $line['url']])->toBe(in_array($role, $roles, true) ? [1, false, $url] : null, "{$key} for {$role}");
        if ($line !== null && $url !== null) {
            expect(SupportFixtures::get($staff, $url)->status())->toBe(200, "{$url} for {$role}");
        }
    }
})->with(array_keys(wp24a_kinds()));

it('shows no line when nothing waits', function (): void {
    foreach (['OPS', 'FIN', 'ML', 'ADM', 'APR'] as $role) {
        expect(wp24a_desk(AccessFixtures::staff([$role])))->toBe([]);
    }
});

it('puts what is late on top, then the oldest', function (): void {
    SupportTask::factory()->create(['due_at' => '2027-01-15T05:00:00Z']);
    SupportTask::factory()->create(['due_at' => '2027-01-15T09:00:00Z']);
    Complaint::factory()->create(['due_at' => '2027-01-18T06:00:00Z']);
    ContactMessage::factory()->create(['due_at' => '2027-01-15T07:00:00Z']);
    SupportThread::factory()->create(['last_message_at' => '2027-01-14T05:00:00Z']);
    $desk = wp24a_desk(AccessFixtures::staff(['OPS']));

    expect(array_keys($desk))->toBe(['support_chats', 'support_tasks', 'contact', 'complaints'])
        ->and($desk['support_tasks'])->toMatchArray(['count' => 2, 'hasMore' => false, 'late' => 1, 'isDue' => true, 'since' => '2027-01-15T05:00:00Z'])
        ->and($desk['support_chats'])->toMatchArray(['late' => 1, 'isDue' => false])
        ->and($desk['complaints'])->toMatchArray(['late' => 0]);
});

it('counts a refund that stands still with the refunds and not with the differences', function (): void {
    $first = Refund::factory()->walkedTo('failed')->create();
    Refund::factory()->walkedTo('approved')->create(['checkout_id' => $first->checkout_id, 'payment_id' => $first->payment_id, 'retry_of_id' => $first->id, 'next_check_at' => null]);
    $desk = wp24a_desk(AccessFixtures::staff(['FIN']));

    expect($desk['refunds_stuck'])->toMatchArray(['count' => 1, 'url' => '/admin/money/refunds'])->and($desk)->not->toHaveKey('differences')
        ->and(wp24a_desk(AccessFixtures::staff(['OPS'])))->not->toHaveKey('refunds_stuck');
});

it('counts a complaint only for whoever sees it in the list', function (): void {
    Complaint::factory()->create(['category' => 'staff_conduct']);

    expect(wp24a_desk(AccessFixtures::staff(['OPS'])))->toBe([])->and(wp24a_desk(AccessFixtures::staff(['ADM'])))->toHaveKey('complaints');
});

it('leaves the line that cannot be read, on top, and shows the rest', function (): void {
    SupportTask::factory()->create();
    app()->bind('wp24a.broken', static fn (): DeskWork => new class implements DeskWork
    {
        public function linesFor(User $staff): array
        {
            return ['broken' => static function (): ?DeskLine {
                DB::select('SELECT * FROM no_such_table');

                return null;
            }];
        }
    });
    app()->tag('wp24a.broken', DeskWork::TAG);
    $desk = wp24a_desk(AccessFixtures::staff(['OPS']));

    expect(array_keys($desk))->toBe(['broken', 'support_tasks'])
        ->and($desk['broken'])->toMatchArray(['isUnread' => true, 'count' => null, 'url' => null])->and($desk['support_tasks']['count'])->toBe(1);
});

it('gives up a line that takes too long', function (): void {
    app()->bind('wp24a.slow', static fn (): DeskWork => new class implements DeskWork
    {
        public function linesFor(User $staff): array
        {
            return ['slow' => static function (): ?DeskLine {
                DB::select('SELECT pg_sleep(5)');

                return null;
            }];
        }
    });
    app()->tag('wp24a.slow', DeskWork::TAG);
    $began = hrtime(true);

    expect(wp24a_desk(AccessFixtures::staff(['OPS']))['slow']['isUnread'])->toBeTrue()->and(intdiv(hrtime(true) - $began, 1_000_000))->toBeLessThan(4500);
});

it('costs each line one question, however many wait', function (): void {
    $staff = AccessFixtures::staff(['OPS']);
    $asked = static function () use ($staff): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        wp24a_desk($staff);

        return count(DB::getQueryLog());
    };
    SupportTask::factory()->create();
    Complaint::factory()->create();
    $asked();
    $few = $asked();
    SupportTask::factory()->count(5)->create();
    Complaint::factory()->count(5)->create();

    expect($asked())->toBe($few);
});

it('has words for every line, in both languages', function (): void {
    foreach (['bn', 'en'] as $locale) {
        expect(json_decode((string) file_get_contents(lang_path("json/staff_home/{$locale}.json")), true, flags: JSON_THROW_ON_ERROR))
            ->toHaveKeys(array_map(static fn (string $key): string => "staff_home.desk.{$key}", array_keys(wp24a_kinds())));
    }
});
