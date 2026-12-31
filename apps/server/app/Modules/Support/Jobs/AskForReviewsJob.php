<?php

declare(strict_types=1);

namespace App\Modules\Support\Jobs;

use App\Core\Notify\NoticeKeys;
use App\Core\Notify\NotificationLink;
use App\Core\Notify\Notifier;
use App\Core\Queues\QueueName;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\PersonSide;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Support\Actions\Complaints\ListComplaints;
use App\Modules\Support\Support\ReviewSide;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Every minute: "how was your consult?", `reviews.ask_after_minutes` after it was closed (plan-WP-15 decision 35). In the app alone, once,
 * to whoever may give the review and to nobody else. Not while a complaint about this consult is open: we do not ask somebody for stars
 * whom we owe an answer. A clock that stood still is made good for two hours; after that nobody is asked, the page stays open all the same.
 */
final class AskForReviewsJob implements ShouldQueue
{
    use Queueable;

    public const string NOTICE = 'review.ask';

    private const int LATE_MINUTES = 120;

    private const int AT_ONCE = 500;

    public int $timeout = 55;

    public function __construct()
    {
        $this->onQueue(QueueName::Messages);
    }

    public function handle(SettingsService $settings, Clock $clock, NoticeKeys $keys, Notifier $notifier, PersonSide $people, ReviewSide $side): void
    {
        $until = $clock->now()->subMinutes($settings->int('reviews.ask_after_minutes'));
        $consults = DB::table('consults as c')->where('c.status', 'closed')->whereBetween('c.closed_at', [$until->subMinutes(self::LATE_MINUTES), $until])
            ->whereNotNull('c.started_at')->whereNotNull('c.ended_at')->where('c.close_kind', '<>', 'unable_to_complete')
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('reviews')->whereColumn('reviews.consult_id', 'c.id')->where('author_side', 'patient'))
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('complaints')->whereIn('complaints.status', ListComplaints::IN_WORK)
                ->where(fn (Builder $about) => $about->whereColumn('complaints.consult_id', 'c.id')->orWhereColumn('complaints.booking_id', 'c.booking_id')))
            ->orderBy('c.closed_at')->limit(self::AT_ONCE)->get(['c.id', 'c.person_id']);
        $once = fn (stdClass $consult): string => self::NOTICE.":{$consult->id}:all";
        $untold = array_flip($keys->untold(array_values($consults->map($once)->all())));
        $asked = $consults->filter(fn (stdClass $consult): bool => isset($untold[$once($consult)]));
        $sides = $people->ofMany(array_values($asked->pluck('person_id')->unique()->all()), Scope::Bookings);

        foreach ($asked as $consult) {
            rescue(fn () => DB::transaction(function () use ($consult, $once, $sides, $keys, $notifier, $side): void {
                if ($keys->claim($once($consult)) === null) {
                    return;
                }
                foreach (User::query()->whereIn('id', $sides[$consult->person_id] ?? [])->where('status', 'active')->orderBy('id')->get() as $user) {
                    // The side holds caregivers too, who may not rate, and one of them may not see this consult.
                    if ($side->mayGive($user, $consult->person_id, $consult->id)) {
                        $notifier->notify($user, self::NOTICE, [], new NotificationLink('consult_review', $consult->id), $consult->person_id);
                    }
                }
            }, 3));
        }
    }
}
