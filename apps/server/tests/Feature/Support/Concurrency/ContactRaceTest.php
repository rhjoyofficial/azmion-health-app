<?php

declare(strict_types=1);

use App\Core\Time\TestClock;
use App\Modules\Support\Actions\Contact\WriteContactMessage;
use App\Modules\Support\Models\ContactMessage;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\RacePair;
use Tests\Support\SupportFixtures;

/*
 * The contact form (plan-WP-15 decision 32, T15), two connections that commit: a double press is one message, and a number has three a day.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    Queue::fake();
    $this->pair = new RacePair;
    $this->pair->committed(function (): void {
        (new NotificationTemplateSeeder)->run();
        SupportFixtures::dangerList();
    });
});

afterEach(function (): void {
    $this->pair->committed(function (): void {
        DB::table('sms_day_pots')->delete();
        DB::table('notice_keys')->delete();
    });
    $this->pair->down();
});

function wp15bRaceContact(string $id): string
{
    return app(WriteContactMessage::class)->handle($id, 'question', 'Karim Uddin', '+8801711000091', null, 'Are you open?', null, 'en')->number;
}

it('is one message when a form is pressed twice at once', function (string $level): void {
    $id = (string) Str::uuid7();
    $answer = $this->pair->raceThenAgain($level, fn (): string => wp15bRaceContact($id), fn (): string => wp15bRaceContact($id));
    $all = $this->pair->on(fn (): array => ContactMessage::query()->pluck('number')->all());

    expect($all)->toHaveCount(1)->and($answer)->toBe(['waited' => true, 'value' => $all[0], 'error' => null]);
})->with(RacePair::LEVELS);

it('lets one of two at once be the third of the day', function (string $level): void {
    $this->pair->committed(function (): void {
        wp15bRaceContact((string) Str::uuid7());
        wp15bRaceContact((string) Str::uuid7());
    });
    $answer = $this->pair->raceThenAgain($level, fn (): string => wp15bRaceContact((string) Str::uuid7()), fn (): string => wp15bRaceContact((string) Str::uuid7()));

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'contact_enough'])->and($this->pair->on(fn (): int => ContactMessage::query()->count()))->toBe(3);
})->with(RacePair::LEVELS);
