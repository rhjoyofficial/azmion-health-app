<?php

declare(strict_types=1);

use App\Core\Notify\Models\Notification;
use App\Core\Notify\Pot;
use App\Core\Notify\Pots;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\FakeSmsGateway;
use Tests\Support\MessageFixtures;

/*
 * The staff who read the message log hear that a pot is running out (plan-WP-15 decision 6): once a day for each pot at 80 percent,
 * and once when it is used up. The job of every minute tells them, never the message that took the last part.
 */

beforeEach(function (): void {
    AccessFixtures::boot();
    $this->clock = MessageFixtures::boot('2027-01-15 06:00:00');
    FakeSmsGateway::bind();
    $this->office = AccessFixtures::staff(['OPS']);
    $this->admin = AccessFixtures::staff(['ADM']);
    $this->finance = AccessFixtures::staff(['FIN']);
    MessageFixtures::parts(['normal' => 10, 'code_staff' => 10]);
    $this->pots = app(Pots::class);
});

/** @return array<string, list<string>> template => who has it */
function potNotices(): array
{
    return DB::table('notifications')->orderBy('user_id')->get(['template_key', 'user_id'])
        ->groupBy('template_key')->map(fn ($rows) => $rows->pluck('user_id')->all())->all();
}

it('says nothing below 80 percent, then tells the office and the admins once', function (): void {
    $this->pots->take(Pot::Normal, 7);
    MessageFixtures::minute();
    expect(potNotices())->toBe([]);

    $this->pots->take(Pot::Normal, 1);
    MessageFixtures::minute();
    MessageFixtures::minute();

    $told = potNotices();
    expect(array_keys($told))->toBe(['staff.sms_pot_nearly_full'])
        ->and($told['staff.sms_pot_nearly_full'])->toEqualCanonicalizing([$this->office->id, $this->admin->id])
        ->and(DB::table('sms_day_pots')->where('pot', 'normal')->value('told_at'))->not->toBeNull()
        ->and(DB::table('message_logs')->where('channel', 'email')->count())->toBe(2);
});

it('tells them again when it is used up, for each pot and each day anew', function (): void {
    $this->pots->take(Pot::Normal, 8);
    MessageFixtures::minute();
    $this->pots->take(Pot::Normal, 5);
    MessageFixtures::minute();
    expect(array_map(count(...), potNotices()))->toEqual(['staff.sms_pot_full' => 2, 'staff.sms_pot_nearly_full' => 2]);

    // The codes of staff are never refused; their pot only alarms.
    $this->pots->take(Pot::CodeStaff, 12);
    MessageFixtures::minute();
    expect(potNotices()['staff.sms_pot_full'])->toHaveCount(4);

    $this->clock->set('2027-01-16 06:00:00');
    $this->pots->take(Pot::Normal, 8);
    MessageFixtures::minute();
    expect(potNotices()['staff.sms_pot_nearly_full'])->toHaveCount(4);
});

it('names the pot and no person', function (): void {
    $this->pots->take(Pot::Normal, 10);
    MessageFixtures::minute();

    expect(Notification::query()->firstOrFail()->body_enc)->toContain('"normal"');
});
