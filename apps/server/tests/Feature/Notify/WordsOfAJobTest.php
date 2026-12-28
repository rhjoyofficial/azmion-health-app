<?php

declare(strict_types=1);

use App\Core\Notify\AskAgain;
use App\Core\Notify\Contracts\MayStillHear;
use App\Core\Notify\Contracts\StillTrue;
use App\Core\Notify\Jobs\SendMessage;
use App\Core\Notify\MessageAbout;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Models\Notification;
use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Notify\Notifier;
use App\Core\Notify\NothingToAsk;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Core\Notify\NotifyFixtures;
use Tests\Support\FakeSmsGateway;
use Tests\Support\MessageFixtures;

/*
 * A job tells thousands of people the same thing (plan-WP-15, the peak): the words, our name and the digits are read once for it and
 * dropped at its end. What stops a message is read for each one.
 */

/** A job that does what the test says. It goes through the queue `sync`, with the same events as at a worker. */
final class WordsTestJob implements ShouldQueue
{
    use Queueable;

    public static ?Closure $work = null;

    public function handle(): void
    {
        (self::$work ?? throw new LogicException('no work'))();
    }

    public static function run(Closure $work): void
    {
        self::$work = $work;
        dispatch_sync(new self);
    }
}

beforeEach(function (): void {
    MessageFixtures::boot();
    $this->sms = FakeSmsGateway::bind();
    $this->user = MessageFixtures::login();
    $this->person = NotifyFixtures::personOf($this->user);
    app(AskAgain::class)->shownTo('booking', fn (): MayStillHear => new class implements MayStillHear
    {
        public function mayStillHear(string $userId, ?string $personId, ?MessageAbout $about): bool
        {
            return true;
        }
    });
    app(AskAgain::class)->about('booking', fn (): StillTrue => new NothingToAsk);
});

afterEach(fn () => WordsTestJob::$work = null);

function wordsNotify(): Notification
{
    $booking = (string) Str::uuid7();

    return app(Notifier::class)->notify(test()->user, 'booking.reminder_hour', ['doctor' => 'Dr. Rahman', 'date' => '16/01/2027', 'time' => '18:00', 'minutes' => 60],
        personId: test()->person, locale: 'en', once: "booking.reminder_hour:{$booking}", about: new MessageAbout('booking', $booking)) ?? throw new LogicException('told before');
}

/** The office publishes a new text of the reminder in the app. */
function wordsPublish(string $title): void
{
    $text = ['key' => 'booking.reminder_hour', 'channel' => 'in_app', 'locale' => 'en'];
    $last = (int) DB::table('notification_templates')->where($text)->max('version');
    DB::table('notification_templates')->where($text)->where('status', 'published')->update(['status' => 'retired']);
    DB::table('notification_templates')->insert([...$text, 'version' => $last + 1, 'status' => 'published', 'title' => $title, 'body' => 'Your consult begins soon.', 'edited_by' => NotificationTemplate::SEEDED_BY]);
}

it('asks five things of the database for each further notice of a job: the switch, two keys, two rows', function (): void {
    Queue::fake([SendMessage::class]);
    $counts = [];
    $statements = 0;
    DB::listen(function () use (&$statements): void {
        $statements++;
    });
    WordsTestJob::run(function () use (&$counts, &$statements): void {
        foreach (range(1, 4) as $ignored) {
            // As the jobs do it: each in the transaction of its own change, where every setting is read fresh.
            $before = $statements;
            DB::transaction(fn () => wordsNotify());
            $counts[] = $statements - $before;
        }
    });

    expect(array_slice($counts, 1))->toBe([5, 5, 5])
        ->and(MessageLog::query()->where('channel', 'sms')->count())->toBe(4);
});

it('keeps a text and our name for one job, and the next job has the new ones', function (): void {
    $seen = [];
    WordsTestJob::run(function () use (&$seen): void {
        $seen[] = wordsNotify()->title;
        wordsPublish('A new title');
        MessageFixtures::setting('brand.name_en', 'Newname');
        $seen[] = wordsNotify()->title;
    });
    WordsTestJob::run(function () use (&$seen): void {
        $seen[] = wordsNotify()->title;
    });

    expect($seen[0])->not->toBe('A new title')
        ->and($seen[1])->toBe($seen[0])
        ->and($seen[2])->toBe('A new title')
        ->and($this->sms->handed)->toHaveCount(3)
        ->and($this->sms->handed[1]->body)->toStartWith('Dorodi: ')
        ->and($this->sms->handed[2]->body)->toStartWith('Newname: ');
});

it('keeps the words of a job while another one runs inside it, which has its own', function (): void {
    $seen = [];
    WordsTestJob::run(function () use (&$seen): void {
        $seen[] = wordsNotify()->title;
        wordsPublish('A new title');
        WordsTestJob::run(function () use (&$seen): void {
            $seen[] = wordsNotify()->title;
        });
        $seen[] = wordsNotify()->title;
    });

    expect($seen)->toBe([$seen[0], 'A new title', $seen[0]])->and($seen[0])->not->toBe('A new title');
});

it('keeps nothing of a job that broke', function (): void {
    try {
        WordsTestJob::run(function (): void {
            wordsNotify();
            wordsPublish('A new title');
            throw new RuntimeException('the job broke');
        });
    } catch (RuntimeException) {
    }

    expect(wordsNotify()->title)->toBe('A new title');
});

it('keeps nothing where no job runs: a page and a command see a new text at once', function (): void {
    wordsNotify();
    wordsPublish('A new title');

    expect(wordsNotify()->title)->toBe('A new title');
});

it('stops the next message of a running job when a switch is thrown', function (string $setting, mixed $value, array $rows): void {
    WordsTestJob::run(function () use ($setting, $value): void {
        DB::transaction(fn () => wordsNotify());
        MessageFixtures::setting($setting, $value);
        DB::transaction(fn () => wordsNotify());
    });

    expect(MessageLog::query()->orderBy('id')->get()->map(fn (MessageLog $row): string => trim("{$row->status} {$row->reason}"))->all())->toBe($rows)
        ->and($this->sms->handed)->toHaveCount(1)
        // The notice itself stands in the app.
        ->and(Notification::query()->count())->toBe(2);
})->with([
    'no SMS for this notice' => ['notifications.sms_by_notice', ['reminder_minutes' => []], ['sent']],
    'nothing left for today' => ['sms.daily_parts', ['code_staff' => 300, 'code_known' => 2000, 'code_new' => 700, 'critical' => 200, 'urgent' => 500, 'night_alarm' => 100, 'normal' => 0], ['sent', 'skipped day_limit']],
    'enough for one person' => ['sms.per_person', ['normal_hour' => 1, 'normal_day' => 1, 'urgent_hour' => 1], ['sent', 'skipped person_limit']],
]);
