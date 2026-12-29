<?php

declare(strict_types=1);

use App\Modules\Doctors\Jobs\ExpireCredentialsJob;
use App\Modules\Doctors\Jobs\WarnCredentialsJob;
use App\Modules\Doctors\Models\DoctorCredential;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\AccessFixtures;
use Tests\Support\ReviewFixtures;

/*
 * The two jobs of the documents run by themselves, and a failure is heard (review of W11-B, M2 and M6). Without the line in
 * routes/console.php no registration ever ends, and every other test would stay green.
 */

it('starts by itself: the end of a document every hour, the reminders at eight in Dhaka', function (string $job, string $when): void {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn (ScheduledEvent $event): bool => str_contains((string) $event->description, $job))->values();

    expect($events)->toHaveCount(1)
        ->and($events[0]->expression)->toBe($when)
        ->and((string) $events[0]->timezone)->toBe('Asia/Dhaka')
        ->and($events[0]->withoutOverlapping)->toBeTrue();
})->with([
    // Five past every hour: the first run of a day is five minutes after midnight.
    'the end of a document' => [ExpireCredentialsJob::class, '5 * * * *'],
    'the reminders' => [WarnCredentialsJob::class, '0 8 * * *'],
]);

describe('a doctor the job cannot finish', function (): void {
    beforeEach(function (): void {
        $this->clock = AccessFixtures::boot();
        ReviewFixtures::templates('staff.doctor_expiry_failed');
        $this->admin = AccessFixtures::staff(['ADM']);
        $this->operations = AccessFixtures::staff(['OPS']);
        $this->finance = AccessFixtures::staff(['FIN']);
        Exceptions::fake();
        $this->run = fn () => app()->call([new ExpireCredentialsJob, 'handle']);
        $this->told = fn (): array => array_map(fn ($user): int => count(ReviewFixtures::notices($user->id)), [$this->admin, $this->operations, $this->finance]);
    });

    it('is told to operations and the admins, once a day, until it works', function (): void {
        $doctor = ReviewFixtures::doctor('2027-01-14');
        DB::unprepared(<<<'SQL'
            CREATE FUNCTION wp11b_never() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN IF NEW.status = ''expired'' THEN RAISE EXCEPTION ''broken row''; END IF; RETURN NEW; END';
            CREATE TRIGGER wp11b_never BEFORE UPDATE ON doctor_credentials FOR EACH ROW EXECUTE FUNCTION wp11b_never();
            SQL);

        ($this->run)();
        $this->clock->advance('1 hour');
        ($this->run)();
        expect(($this->told)())->toBe([1, 1, 0]);

        $this->clock->set(CarbonImmutable::parse('2027-01-15 18:05:00', 'UTC')); // 00:05 on the 16th in Dhaka
        ($this->run)();
        expect(($this->told)())->toBe([2, 2, 0]);

        DB::unprepared('DROP TRIGGER wp11b_never ON doctor_credentials');
        ($this->run)();
        expect(($this->told)())->toBe([2, 2, 0])
            ->and(DoctorCredential::query()->where('doctor_id', $doctor->id)->where('type', 'bmdc_registration')->value('status'))->toBe('expired');
    });

    it('is told to nobody on a quiet night', function (): void {
        ReviewFixtures::doctor('2027-01-14');

        ($this->run)();

        expect(($this->told)())->toBe([0, 0, 0]);
    });
});
