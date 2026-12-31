<?php

declare(strict_types=1);

use App\Core\Notify\AskAgain;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Models\Notification;
use App\Models\User;
use App\Modules\Payments\Jobs\SettleSaleDebtsJob;
use App\Modules\Services\Actions\CancelOrder;
use App\Modules\Services\Actions\Partner\AnswerOrder;
use App\Modules\Services\Jobs\SilentPartnersJob;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Models\ServiceOrderEvent;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PeopleFixtures;
use Tests\Support\ServiceFixtures as Svc;

uses(RefreshDatabase::class);

/*
 * A partner that does not answer (plan-WP-22 decision 14): after 4 hours it is reminded once, after 24 hours the order ends by itself and
 * all of the money goes back. It is noon of 15 January 2027 in Dhaka when the order is sent.
 */

beforeEach(function (): void {
    $this->clock = Svc::boot();
    $this->seed(NotificationTemplateSeeder::class);
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->lab = Svc::lab(['upazila_id' => $this->person->upazila_id, 'areas_served' => [$this->person->upazila_id]]);
    $this->desk = Svc::partnerLogin($this->lab);
    $this->order = Svc::sent($this->user, $this->person->id, $this->lab);
});

afterEach(function (): void {
    Pay::commitChecks();
});

/** The round of the clock at this time (UTC). */
function silent22_at(string $time): void
{
    test()->clock->set($time);
    app()->forgetScopedInstances();
    app()->call([new SilentPartnersJob, 'handle']);
    Pay::commitChecks();
}

/** @return list<string> the notices of this login about orders, the oldest first */
function silent22_told(User $user): array
{
    return array_values(Notification::query()->where('user_id', $user->id)->where('template_key', 'like', 'order.%')->orderBy('created_at')->orderBy('id')->pluck('template_key')->all());
}

/** @return list<string> the logins that get an SMS with this key */
function silent22_texted(string $key): array
{
    return array_values(MessageLog::query()->where('template_key', $key)->where('channel', 'sms')->pluck('user_id')->all());
}

/** @return list<string> */
function silent22_history(string $orderId): array
{
    return array_values(ServiceOrderEvent::query()->where('order_id', $orderId)->whereNotNull('note')->orderBy('at')->orderBy('id')->pluck('note')->all());
}

it('ends the order after the longest time, with all of the money on its way back', function (): void {
    silent22_at('2027-01-16 05:59:59');
    expect($this->order->refresh()->status)->toBe('requested');

    silent22_at('2027-01-16 06:00:00');
    $order = $this->order->refresh();
    expect([$order->status, $order->refund_bp, $order->refund_reason])->toBe(['cancelled', 10000, 'partner_silent'])
        ->and($order->refund_decided_at)->not->toBeNull()->and($order->contact_hidden_at)->not->toBeNull()
        ->and(silent22_history($order->id))->toBe(['sent', 'partner_reminded', 'partner_silent']);

    app()->call([new SettleSaleDebtsJob($order->id), 'handle']);
    Pay::commitChecks();
    expect($order->refresh()->refund_settled_at)->not->toBeNull()->and($order->partner_back_taka)->toBe($order->partner_share_taka)
        ->and(array_column(Pay::refunds(), 0))->toBe(['partner_silent']);

    // The next round finds nothing more to do.
    silent22_at('2027-01-16 07:00:00');
    expect(silent22_history($order->id))->toHaveCount(3)->and(Pay::refunds())->toHaveCount(1);
});

it('reminds the partner once, after the first hours', function (): void {
    silent22_at('2027-01-15 09:59:59');
    expect(silent22_told($this->desk))->toBe(['order.came_in'])->and(silent22_texted('order.waiting'))->toBe([]);

    silent22_at('2027-01-15 10:00:00');
    silent22_at('2027-01-15 12:00:00');
    expect(silent22_told($this->desk))->toBe(['order.came_in', 'order.waiting'])->and(silent22_texted('order.waiting'))->toBe([$this->desk->id])
        ->and(silent22_history($this->order->id))->toBe(['sent', 'partner_reminded']);
});

it('leaves alone an order that was answered, that nobody has paid or that waits for its patient', function (): void {
    $unpaid = Svc::unpaid($this->user, $this->person->id, 500, $this->lab, ['kind' => 'lab_walk_in']);
    app(AnswerOrder::class)->accept($this->desk, $this->order->id);
    silent22_at('2027-01-18 06:00:00');

    expect([$this->order->refresh()->status, $unpaid->refresh()->status])->toBe(['accepted', 'requested'])
        ->and(silent22_told($this->desk))->toBe(['order.came_in']);
});

it('takes the hours of the settings as they are now', function (): void {
    Svc::setting('services.answer_hours', 1);
    Svc::setting('services.answer_max_hours', 2);
    silent22_at('2027-01-15 08:00:00');

    expect($this->order->refresh()->status)->toBe('cancelled');
});

it('tells the patient\'s side and the partner, without a word about what was ordered', function (): void {
    $line = (string) DB::table('service_order_items')->where('order_id', $this->order->id)->value('name_snapshot');
    silent22_at('2027-01-16 06:00:00');

    expect(silent22_told($this->user))->toBe(['order.ended'])->and(silent22_texted('order.ended'))->toBe([$this->user->id])
        ->and(silent22_told($this->desk))->toBe(['order.came_in', 'order.stopped']);
    foreach (Notification::query()->where('template_key', 'like', 'order.%')->get() as $notice) {
        expect($notice->title.' '.$notice->body_enc)->not->toContain($line)->not->toContain('Rahima')->not->toContain('1000')
            ->and($notice->person_id)->toBe($notice->user_id === $this->user->id ? $this->person->id : null);
    }
});

it('tells the patient of the yes and of the no, and the partner when the patient leaves', function (): void {
    app(AnswerOrder::class)->accept($this->desk, $this->order->id);
    expect(silent22_told($this->user))->toBe(['order.accepted']);
    app()->forgetScopedInstances();
    app(CancelOrder::class)->handle($this->user, $this->order->id);
    expect(silent22_told($this->user))->toBe(['order.accepted'])->and(silent22_told($this->desk))->toBe(['order.came_in', 'order.stopped']);

    $second = Svc::sent($this->user, $this->person->id, $this->lab);
    app(AnswerOrder::class)->decline($this->desk, $second->id, 'too_far');
    expect(silent22_told($this->user))->toBe(['order.accepted', 'order.ended'])->and(silent22_told($this->desk))->toBe(['order.came_in', 'order.stopped', 'order.came_in']);
});

it('sends no SMS that is not true any more, or to a login that was taken off', function (): void {
    $gone = Svc::partnerLogin($this->lab);
    silent22_at('2027-01-15 10:00:00');
    $of = fn (User $login): MessageLog => MessageLog::query()->where('template_key', 'order.waiting')->where('channel', 'sms')->where('user_id', $login->id)->sole();
    $sms = $of($this->desk);
    expect(app(AskAgain::class)->reasonNotToSend($sms))->toBeNull()->and(app(AskAgain::class)->reasonNotToSend($of($gone)))->toBeNull();

    DB::table('partner_users')->where('user_id', $gone->id)->update(['revoked_at' => $this->clock->now()]);
    app()->forgetScopedInstances();
    expect(app(AskAgain::class)->reasonNotToSend($of($gone)))->toBe('not_in_circle')->and(app(AskAgain::class)->reasonNotToSend($sms))->toBeNull();

    app(AnswerOrder::class)->accept($this->desk, $this->order->id);
    expect(app(AskAgain::class)->reasonNotToSend($sms))->toBe('not_true_any_more');
});

it('says on both pages until when the answer comes', function (): void {
    PeopleFixtures::web($this->user);
    [, $mine] = PeopleFixtures::page("/app/people/{$this->person->id}/orders/{$this->order->id}");
    OfficeFixtures::signIn($this->desk);
    [, $theirs] = PeopleFixtures::page("/admin/partner/orders/{$this->order->id}");
    expect([$mine['order']['answerBy'], $theirs['order']['answerBy']])->toBe(['2027-01-16T06:00:00Z', '2027-01-16T06:00:00Z']);

    app(AnswerOrder::class)->accept($this->desk, $this->order->id);
    [, $theirs] = PeopleFixtures::page("/admin/partner/orders/{$this->order->id}");
    expect($theirs['order']['answerBy'])->toBeNull();
});

it('goes on with the next order when one fails', function (): void {
    $second = Svc::sent($this->user, $this->person->id, $this->lab);
    ServiceOrder::updating(function (ServiceOrder $order): void {
        if ($order->id === test()->order->id && $order->isDirty('status')) {
            throw new RuntimeException('planted');
        }
    });
    silent22_at('2027-01-16 06:00:00');

    expect([$this->order->refresh()->status, $second->refresh()->status])->toBe(['requested', 'cancelled']);
});
