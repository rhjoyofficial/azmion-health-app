<?php

declare(strict_types=1);

use App\Core\Notify\Models\Notification;
use App\Modules\Payments\Jobs\PayoutDueJob;
use App\Modules\Payments\Models\PayoutRun;
use App\Modules\Payments\Models\WithdrawalRequest;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Tests\Support\DoctorMoneyFixtures as Earn;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\SupportFixtures;

/*
 * The reminder that a payout batch is due (plan-WP-24 decision 13): on a day of the plan, to finance, once, and a line on the desk until the
 * batch stands. It makes no batch and pays nothing. 21 January 2027 is a Thursday.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    (new NotificationTemplateSeeder)->run();
    [$this->ann, $this->ben, $this->office] = [OfficeFixtures::office(['FIN'], 'Ann Office'), OfficeFixtures::office(['FIN'], 'Ben Office'), OfficeFixtures::office(['OPS'], 'Nadia Office')];
    $this->run = function (string $at): void {
        $this->clock->set($at);
        app()->forgetScopedInstances();
        app()->call([new PayoutDueJob, 'handle']);
    };
    $this->told = fn ($who): int => Notification::query()->where('user_id', $who->id)->where('template_key', 'money.finance_batch_due')->count();
    $this->line = function (): ?array {
        Cache::flush();
        app()->forgetScopedInstances();

        return array_column(SupportFixtures::page($this->ann, '/admin')['work']['desk'], null, 'key')['batch_due'] ?? null;
    };
});

it('tells everybody of finance once on the day, and nobody else', function (): void {
    Earn::approved($this->ann, Earn::doctor(3000), 2000);
    ($this->run)('2027-01-20 03:00:00');
    expect(($this->told)($this->ann))->toBe(0);

    ($this->run)('2027-01-21 03:00:00');
    ($this->run)('2027-01-21 03:00:00');
    expect([($this->told)($this->ann), ($this->told)($this->ben), ($this->told)($this->office)])->toBe([1, 1, 0])
        ->and(PayoutRun::query()->count())->toBe(0)->and(WithdrawalRequest::query()->sole()->status)->toBe('approved');

    ($this->run)('2027-01-28 03:00:00');
    expect(($this->told)($this->ann))->toBe(2);
});

it('leads to the page where the batch is made', function (): void {
    $request = Earn::approved($this->ann, Earn::doctor(3000), 2000);
    ($this->run)('2027-01-21 03:00:00');

    expect(Notification::query()->where('template_key', 'money.finance_batch_due')->where('user_id', $this->ben->id)->sole()->data)->toBe(['id' => $request->id, 'type' => 'withdrawal_request']);
});

it('says nothing when nothing is agreed to, or when all of it is in a batch', function (): void {
    Earn::ask(Earn::doctor(3000), 2000);
    ($this->run)('2027-01-21 03:00:00');
    expect(($this->told)($this->ann))->toBe(0);

    Earn::batch($this->ann, Earn::approved($this->ben, Earn::doctor(3000), 2000));
    ($this->run)('2027-01-28 03:00:00');
    expect(($this->told)($this->ann))->toBe(0);
});

it('follows the weekday of the setting', function (): void {
    Pay::set('payouts.run_weekday', 1);
    Earn::approved($this->ann, Earn::doctor(3000), 2000);
    ($this->run)('2027-01-18 03:00:00');

    expect(($this->told)($this->ann))->toBe(1);
});

it('stands on the desk from the day of the plan until the batch is made', function (): void {
    $request = Earn::approved($this->ann, Earn::doctor(3000), 2000);
    // Agreed to on Friday: Thursday, the last day of the plan, was yesterday.
    expect(($this->line)())->toBeNull();

    $this->clock->set('2027-01-21 05:00:00');
    expect(($this->line)())->toMatchArray(['count' => 1, 'isDue' => true, 'late' => 0, 'url' => '/admin/money/withdrawals']);

    $this->clock->set('2027-01-22 05:00:00');
    expect(($this->line)())->toMatchArray(['count' => 1, 'late' => 1]);

    Earn::batch($this->ann, $request);
    expect(($this->line)())->toBeNull();
});

it('runs every morning at nine in Dhaka', function (): void {
    $events = array_values(array_filter(app(Schedule::class)->events(), static fn (Event $event): bool => $event->description === PayoutDueJob::class));

    expect($events)->toHaveCount(1)->and($events[0]->expression)->toBe('0 9 * * *')->and((string) $events[0]->timezone)->toBe('Asia/Dhaka')->and($events[0]->withoutOverlapping)->toBeTrue();
});
