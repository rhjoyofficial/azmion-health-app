<?php

declare(strict_types=1);

use App\Core\Notify\AskAgain;
use App\Core\Notify\Circle;
use App\Core\Notify\Contracts\MayStillHear;
use App\Core\Notify\MessageAbout;
use App\Core\Notify\OutgoingSms;
use App\Core\Notify\Pot;
use App\Core\Notify\Pots;
use App\Core\Notify\SmsByNotice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FakeSmsGateway;
use Tests\Support\MessageFixtures;

/*
 * A dangerous value (plan-WP-15 decision 6, for WP-18b): nothing that keeps an ordinary message back is on it. The night, the count
 * of a login, the brake, the other pots and the switches: all of them at once.
 */

beforeEach(function (): void {
    // 02:00 in Dhaka.
    $this->clock = MessageFixtures::boot('2027-01-14 20:00:00');
    $this->sms = FakeSmsGateway::bind();
    $this->user = MessageFixtures::login();
    app(AskAgain::class)->circle(Circle::Critical, fn (): MayStillHear => new class implements MayStillHear
    {
        public function mayStillHear(string $userId, ?string $personId, ?MessageAbout $about): bool
        {
            return true;
        }
    });
});

function criticalSend(): string
{
    $id = MessageFixtures::rowOnly(OutgoingSms::toLogin(test()->user->id, 'vault.critical_value', 'A message is waiting.', Pot::Critical, Circle::Critical, (string) Str::uuid7(), MessageFixtures::thing(), mustArrive: true));
    MessageFixtures::send($id);

    return trim(MessageFixtures::row($id)->status.' '.MessageFixtures::row($id)->reason);
}

it('goes when everything else is held', function (): void {
    MessageFixtures::parts(['normal' => 0, 'urgent' => 0, 'code_known' => 0, 'code_new' => 0, 'night_alarm' => 0]);
    MessageFixtures::setting('sms.per_person', ['normal_hour' => 1, 'normal_day' => 1, 'urgent_hour' => 1]);
    MessageFixtures::setting('sms.per_second', 1);
    MessageFixtures::setting(SmsByNotice::KEY, ['booking_confirmed' => false, 'booking_changed' => false, 'reminder_minutes' => []]);

    expect([criticalSend(), criticalSend(), criticalSend()])->toBe(['sent', 'sent', 'sent'])->and($this->sms->handed)->toHaveCount(3);
});

it('takes only from its own pot, and says so when that one is used up', function (): void {
    MessageFixtures::parts(['critical' => 1]);

    expect([criticalSend(), criticalSend()])->toBe(['sent', 'skipped day_limit'])
        ->and(app(Pots::class)->today()['critical'])->parts->toBe(1)->refused->toBe(1)
        ->and(DB::table('sms_day_pots')->where('pot', '<>', 'critical')->sum('parts'))->toBeIn([0, '0', null]);
});
