<?php

declare(strict_types=1);

use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Models\Notification;
use App\Core\Notify\Sms\NoSmsGateway;
use App\Core\Notify\Sms\SmsAnswer;
use App\Core\Notify\Sms\SmsGateway;
use App\Core\Settings\AlarmPhoneNumbers;
use App\Core\Settings\Checks\AlarmPhones;
use App\Modules\Foundation\Jobs\WatchTheWatchJob;
use App\Modules\Foundation\Models\ServiceAlarm;
use App\Modules\Foundation\Models\ServiceCheck;
use App\Modules\Foundation\Watch\Pocket;
use App\Modules\Foundation\Watch\Probes;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Tests\Support\AccessFixtures;
use Tests\Support\FakeSmsGateway;
use Tests\Support\MessageFixtures;
use Tests\Support\WatchedPart;

/*
 * The watch (FR-FND-07, NFR-05, plan-WP-26 part 26g): every minute, two reds in a row are an alarm, and it is told by what still lives.
 */

const WATCH_PHONES = ['+8801911000001', '+8801911000002'];

beforeEach(function (): void {
    AccessFixtures::boot();
    $this->clock = MessageFixtures::boot('2027-01-15 06:00:00');
    $this->folder = storage_path('framework/testing/watch-'.bin2hex(random_bytes(4)));
    config(['health.watch.folder' => $this->folder, 'mail.default' => 'array', 'app.maintenance.driver' => 'array']);
    foreach (WATCH_PHONES as $phone) {
        app(AlarmPhoneNumbers::class)->keep($phone);
    }
    MessageFixtures::setting('support.alarm_phones', array_map(fn (string $phone): array => ['proof' => AlarmPhones::proofOf($phone)], WATCH_PHONES));
    $this->sms = FakeSmsGateway::bind();
    $this->admins = [AccessFixtures::staff(['ADM']), AccessFixtures::staff(['ADM'])];
    $this->finance = AccessFixtures::staff(['FIN']);
    foreach ($this->admins as $at => $admin) {
        $admin->forceFill(['email' => "admin{$at}@example.test"])->save();
    }
    $this->parts = [];
    foreach (['database', 'cache', 'queue', 'mail', 'calls', 'web', 'late_complaints'] as $name) {
        $this->parts[$name] = new WatchedPart($name);
    }
    app()->instance(Probes::class, new Probes(array_values($this->parts)));
    /** One look, a minute after the last. */
    $this->look = function (int $times = 1): void {
        for ($one = 0; $one < $times; $one++) {
            $this->clock->advance('1 minute');
            $this->artisan('services:watch')->assertSuccessful();
        }
    };
    /** @return array<string, int> what the first admin was told in the app */
    $this->told = fn (): array => Notification::query()->where('user_id', $this->admins[0]->id)->where('template_key', 'like', 'staff.service%')->pluck('template_key')->countBy()->sortKeys()->all();
});
afterEach(fn () => File::deleteDirectory($this->folder));

it('writes one line for each service at every look, and tells nobody anything while all is well', function (): void {
    ($this->look)(2);

    expect(ServiceCheck::query()->where('ok', true)->count())->toBe(14)->and(ServiceAlarm::query()->count())->toBe(0)
        ->and(($this->told)())->toBe([])->and($this->sms->handed)->toBe([]);
});

it('is silent at one red, and tells every admin at the second one in a row', function (): void {
    $this->parts['mail']->fault = 'Cannot reach mail';
    ($this->look)();
    expect(($this->told)())->toBe([])->and(ServiceAlarm::query()->count())->toBe(0);
    $this->parts['mail']->fault = null;
    ($this->look)();
    $this->parts['mail']->fault = 'Cannot reach mail';
    ($this->look)();
    expect(ServiceAlarm::query()->count())->toBe(0);

    ($this->look)();
    $alarm = ServiceAlarm::query()->sole();
    expect($alarm->service)->toBe('mail')->and($alarm->started_at->format('H:i'))->toBe('06:03')->and($alarm->ended_at)->toBeNull()
        ->and($alarm->detail)->toBe('Cannot reach mail');
    foreach ($this->admins as $admin) {
        expect(Notification::query()->where('user_id', $admin->id)->where('template_key', 'staff.service_red')->count())->toBe(1);
    }
    expect(Notification::query()->where('user_id', $this->finance->id)->count())->toBe(0)
        ->and(Mail::mailer('array')->getSymfonyTransport()->messages())->toHaveCount(2)
        // No phone rings at night for this one.
        ->and($this->sms->handed)->toBe([]);
});

it('names the service in the language of each admin, and since when', function (): void {
    $this->admins[0]->forceFill(['locale' => 'en'])->save();
    $this->admins[1]->forceFill(['locale' => 'bn', 'digits' => 'bangla'])->save();
    $this->parts['calls']->fault = 'no answer';
    ($this->look)(2);
    $text = fn (int $admin): string => Notification::query()->where('user_id', $this->admins[$admin]->id)->sole()->body_enc;

    expect($text(0))->toContain('The call server')->toContain('12:01')->and($text(1))->toContain('কল সার্ভার')->toContain('১২:০১');
});

it('also sends an SMS to the alarm phones for the call server and the website', function (string $part): void {
    $this->parts[$part]->fault = 'no answer';
    ($this->look)(2);

    expect(array_map(fn ($one): string => $one->to, $this->sms->handed))->toEqualCanonicalizing(WATCH_PHONES)
        ->and(MessageLog::query()->where('template_key', 'staff.service_red')->where('channel', 'sms')->where('pot', 'urgent')->where('status', 'sent')->count())->toBe(2);
})->with(['calls', 'web']);

it('sends by itself and waits for no worker and no cache', function (): void {
    config(['queue.default' => 'redis', 'cache.default' => 'redis', 'database.redis.default.host' => '127.0.0.1', 'database.redis.default.port' => 1, 'database.redis.cache.host' => '127.0.0.1', 'database.redis.cache.port' => 1]);
    app()->forgetInstance(QueueFactory::class);
    $this->parts['cache']->fault = 'Connection refused';
    $this->parts['web']->fault = '/bn answers 500';
    ($this->look)(2);

    expect(($this->told)())->toBe(['staff.service_red' => 2])->and($this->sms->handed)->toHaveCount(2);
});

it('says nothing of the queue while Valkey is what died', function (): void {
    $this->parts['cache']->fault = $this->parts['queue']->fault = 'Connection refused';
    ($this->look)(3);

    expect(ServiceAlarm::query()->pluck('service')->all())->toBe(['cache']);
});

it('tells it again only after the time of the setting, and no more once an admin has seen it', function (): void {
    MessageFixtures::setting('monitoring.repeat_minutes', 30);
    $this->parts['calls']->fault = 'no answer';
    ($this->look)(31);
    expect(($this->told)())->toBe(['staff.service_red' => 1]);
    ($this->look)();
    expect(($this->told)())->toBe(['staff.service_red' => 2])->and($this->sms->handed)->toHaveCount(4);

    ServiceAlarm::query()->sole()->forceFill(['seen_at' => $this->clock->now(), 'seen_by' => $this->admins[1]->id])->save();
    ($this->look)(40);
    expect(($this->told)())->toBe(['staff.service_red' => 2]);
});

it('repeats what is no stopped service once a day', function (): void {
    $this->parts['late_complaints']->fault = '2 late complaints';
    ($this->look)(2);
    $this->clock->advance('23 hours');
    ($this->look)(2);
    expect(($this->told)())->toBe(['staff.service_red' => 1]);
    $this->clock->advance('1 hour');
    ($this->look)(2);
    expect(($this->told)())->toBe(['staff.service_red' => 2]);
});

it('says once that it is over, to everybody who was told', function (): void {
    $this->parts['calls']->fault = 'no answer';
    ($this->look)(2);
    $this->parts['calls']->fault = null;
    ($this->look)();
    expect(($this->told)())->toBe(['staff.service_red' => 1]);
    ($this->look)(3);

    expect(($this->told)())->toBe(['staff.service_red' => 1, 'staff.service_well' => 1])->and($this->sms->handed)->toHaveCount(4)
        ->and(ServiceAlarm::query()->sole()->ended_at->format('H:i'))->toBe('06:03');
});

it('makes no storm of a service that comes and goes', function (): void {
    for ($round = 0; $round < 6; $round++) {
        $this->parts['calls']->fault = 'no answer';
        ($this->look)(2);
        $this->parts['calls']->fault = null;
        ($this->look)(2);
    }
    // 24 minutes, six times down: told once that it is down and once that it is back. The page shows all six.
    expect(($this->told)())->toBe(['staff.service_red' => 1, 'staff.service_well' => 1])->and(ServiceAlarm::query()->count())->toBe(6);
});

it('keeps who was told, and how it went', function (): void {
    $this->sms->says(SmsAnswer::refused('no_credit'));
    $this->parts['web']->fault = 'no answer';
    ($this->look)(2);
    $told = DB::table('service_alarm_notices')->orderBy('way')->get();

    expect($told->where('way', 'app')->pluck('user_id')->all())->toEqualCanonicalizing(array_column($this->admins, 'id'))
        ->and($told->where('way', 'sms')->pluck('phone_mask')->unique())->toHaveCount(2)
        ->and(json_encode($told))->not->toContain(WATCH_PHONES[0])
        ->and($told->where('way', 'sms')->pluck('outcome')->unique()->all())->not->toContain('sent')
        ->and($told->where('way', 'mail')->pluck('outcome')->unique()->values()->all())->toBe(['logged']);
});

it('is quiet while the app is shut for a release, and begins afresh after it', function (): void {
    $this->parts['calls']->fault = 'no answer';
    ($this->look)();
    $this->artisan('down');
    try {
        ($this->look)(5);
        expect(ServiceCheck::query()->where('service', 'calls')->count())->toBe(1)->and(ServiceAlarm::query()->count())->toBe(0);
    } finally {
        $this->artisan('up');
    }
    ($this->look)();
    expect(ServiceAlarm::query()->count())->toBe(0);
    ($this->look)();
    expect(ServiceAlarm::query()->count())->toBe(1);
});

/** From here on every question to the database fails, as when its server is gone. */
function watchDatabaseDies(object $test): void
{
    $test->parts['database']->fault = 'could not translate host name';
    config(['database.connections.gone' => [...config('database.connections.pgsql'), 'host' => '127.0.0.1', 'port' => 1]]);
    DB::setDefaultConnection('gone');
}

function watchDatabaseComesBack(object $test): void
{
    $test->parts['database']->fault = null;
    DB::setDefaultConnection('pgsql');
}

it('tells it without the database when the database is what died', function (): void {
    ($this->look)();
    watchDatabaseDies($this);
    ($this->look)();
    expect($this->sms->handed)->toBe([]);
    ($this->look)();
    expect(array_map(fn ($one): string => $one->to, $this->sms->handed))->toEqualCanonicalizing(WATCH_PHONES)
        ->and($this->sms->handed[0]->body)->toContain('the database does not answer')
        ->and(Mail::mailer('array')->getSymfonyTransport()->messages())->toHaveCount(2);
    ($this->look)(29);
    expect($this->sms->handed)->toHaveCount(2);
    ($this->look)();
    expect($this->sms->handed)->toHaveCount(4);

    watchDatabaseComesBack($this);
    ($this->look)(2);
    $alarm = ServiceAlarm::query()->sole();
    expect($alarm->service)->toBe('database')->and($alarm->started_at->format('H:i'))->toBe('06:02')->and($alarm->ended_at)->not->toBeNull()
        ->and(($this->told)())->toBe(['staff.service_well' => 1])->and($this->sms->handed)->toHaveCount(6)
        ->and(DB::table('service_alarm_notices')->where('what', 'red')->where('way', 'sms')->count())->toBe(4);
    ($this->look)(3);
    expect(($this->told)())->toBe(['staff.service_well' => 1]);
});

it('says nothing of a database that was away for one look', function (): void {
    ($this->look)();
    watchDatabaseDies($this);
    ($this->look)();
    watchDatabaseComesBack($this);
    ($this->look)(3);

    expect($this->sms->handed)->toBe([])->and(ServiceAlarm::query()->count())->toBe(0);
});

it('counts a look that got stuck like a dead database', function (): void {
    ($this->look)();
    for ($one = 0; $one < 2; $one++) {
        $this->clock->advance('1 minute');
        $this->artisan('services:watch', ['--stuck' => true])->assertSuccessful();
    }
    expect($this->sms->handed)->toHaveCount(2);
});

it('keeps the numbers and addresses on the disk only sealed', function (): void {
    ($this->look)();
    $file = (string) file_get_contents($this->folder.'/'.Pocket::FILE);

    expect($file)->not->toContain('1911000001')->not->toContain('admin0')->and(Crypt::decryptString($file))->toContain('1911000001');
});

it('reports no message as sent where no company for SMS is chosen', function (): void {
    app()->instance(SmsGateway::class, new NoSmsGateway);
    $this->parts['calls']->fault = 'no answer';
    ($this->look)(2);

    expect(DB::table('service_alarm_notices')->where('way', 'sms')->pluck('outcome')->unique()->all())->toBe(['skipped'])->and(($this->told)())->toBe(['staff.service_red' => 1]);
});

it('goes on when one of the admins cannot be told', function (): void {
    Notification::creating(fn (Notification $one) => $one->user_id === $this->admins[0]->id ? throw new RuntimeException('no') : null);
    $this->parts['mail']->fault = 'gone';
    ($this->look)(2);

    expect(Notification::query()->where('user_id', $this->admins[1]->id)->where('template_key', 'staff.service_red')->count())->toBe(1);
});

it('is watched itself by the clock of the jobs', function (): void {
    ($this->look)();
    $clock = function (): void {
        $this->clock->advance('1 minute');
        app()->call([new WatchTheWatchJob, 'handle']);
    };
    $clock();
    expect(ServiceCheck::query()->where('service', 'watch')->sole()->ok)->toBeTrue();
    for ($minute = 0; $minute < 5; $minute++) {
        $clock();
    }
    expect(ServiceAlarm::query()->sole()->service)->toBe('watch')->and(($this->told)())->toBe(['staff.service_red' => 1]);
});
