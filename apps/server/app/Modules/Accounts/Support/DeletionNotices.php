<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Notify\NotifyChannel;
use App\Core\Notify\Sms\SmsSender;
use App\Core\Notify\Sms\SmsUnavailable;
use App\Core\Notify\TemplateRenderer;
use App\Core\Time\DateFormat;
use App\Core\Ui\BrandTheme;
use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Support\SecurityNotices;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

/**
 * Everything that is said about a deletion, one method per notice (plan-WP-08 decisions 29, 33, 42 and 51; CR-28). Who is
 * told is one rule (receivers()): the person's own login; for a dependant every manager with an open login; for a dependant
 * the family removed the managers of the group they were removed from, who cannot keep it themselves and are told to contact
 * us; and operations when nobody of that family is left.
 *
 * The texts name the date and the button, nobody and nothing about health (T13); only "was kept" names the dependant, in the
 * app, to their managers. The texts go through the SmsSender and not through the gate that stays silent for a switched-off
 * person (DeliverNotification), because they are how that person hears of it at all.
 *
 * Call every method but lastNotice() inside the transaction that makes it true: it goes out after the commit, and a text
 * nobody can send leaves the in-app notice. lastNotice() is the other way round: nothing is erased on a notice that was not
 * handed over, so it sends at once and says who got it, or throws.
 */
final class DeletionNotices
{
    public const string STARTED = 'accounts.deletion_in_progress';

    /** Of a removed dependant: to the former managers, and to operations when there is none. */
    public const string STARTED_REMOVED = 'accounts.removed_deletion_in_progress';

    public const string UNTOLD = 'accounts.removed_deletion_untold';

    public const string STOPPED = 'accounts.deletion_stopped';

    /** To operations: the text of an accept was not handed over, so somebody may not know that the account waits. */
    public const string UNTEXTED = 'accounts.deletion_accept_untexted';

    public function __construct(
        private readonly Families $families,
        private readonly FormerFamily $former,
        private readonly SmsSender $sms,
        private readonly TemplateRenderer $renderer,
    ) {}

    /** Operations look at the request; whoever is told can still cancel it. Operations cannot start a deletion without this. */
    public function started(DataRightsRequest $request): void
    {
        $person = self::person($request);
        $told = $this->receivers($request);
        $this->tell($told, $person, $person->deleted_at !== null ? self::STARTED_REMOVED : self::STARTED);
        if ($person->deleted_at !== null && $told === []) {
            $this->tellOperations(self::UNTOLD);
        }
    }

    /** One manager asked for the deletion of a dependant: the others hear it, for any of them can cancel it alone. */
    public function requested(DataRightsRequest $request, User $askedBy): void
    {
        $person = self::person($request);
        if ($person->user_id !== null || $person->deleted_at !== null) {
            return;
        }
        $others = array_values(array_filter($this->families->managersOf($person), fn (User $user): bool => $user->id !== $askedBy->id));
        $this->tell($others, $person, 'accounts.dependant_deletion_requested');
    }

    /** The accept: switched off, with the last day to come back (`erase_after`). The person is signed out, so they get a text alone. */
    public function accepted(DataRightsRequest $request): void
    {
        $person = self::person($request);
        $told = $this->receivers($request);
        $date = self::day($request->erase_after ?? throw new LogicException('an accepted deletion has a date'));
        $key = self::keyFor($person, 'accepted');
        if ($person->user_id === null) {
            $this->tell($told, $person, $key, ['date' => $date], text: false);
        }
        $this->textAccept($told, $key, ['date' => $date]);
        if ($person->deleted_at !== null && $told === []) {
            $this->tellOperations($key, ['date' => $date]);
        }
    }

    /**
     * The logins a notice about this deletion goes to now; the caller of lastNotice() reads them under its locks.
     *
     * @return list<User>
     */
    public function receivers(DataRightsRequest $request): array
    {
        $person = self::person($request);

        return $person->deleted_at !== null ? $this->former->managersOf($person->id) : $this->families->managersOf($person);
    }

    /**
     * The last notice, sent NOW and outside every transaction: no lock is held while a text goes out. The caller records what
     * this gives back (`last_notice_to`), and only then the notice counts. For a removed dependant with nobody left,
     * operations get it and the list is empty; for anybody else an empty list is the caller's `no_manager`, never a notice.
     *
     * @param  list<User>  $receivers  receivers(), as the caller read them under its locks
     * @param  CarbonInterface  $eraseAfter  the date the caller will store with the notice (DeletionDates::afterNotice)
     * @return list<string> the user ids whose text was handed to the SMS service
     *
     * @throws SmsUnavailable nothing may be recorded: the request is stopped with `sms_unavailable`
     */
    public function lastNotice(DataRightsRequest $request, array $receivers, CarbonInterface $eraseAfter): array
    {
        $person = self::person($request);
        if ($receivers === [] && $person->deleted_at === null) {
            throw new LogicException('nobody was told of the end of this deletion');
        }
        $key = self::keyFor($person, 'last_notice');
        $values = ['date' => self::day($eraseAfter)];
        $given = [];
        // Every text first: when one cannot be sent, nobody finds a notice in the app that does not count.
        foreach ($receivers as $user) {
            if ($this->send($user, $key, $values)) {
                $given[] = $user->id;
            }
        }
        if ($receivers !== [] && $given === []) {
            throw new LogicException('no receiver of the last notice has a number');
        }
        if ($person->user_id === null) {
            foreach ($receivers as $user) {
                AccountNotices::sendAfterCommit($user, $key, $values, personId: $person->id);
            }
        }
        if ($receivers === []) {
            $this->tellOperations($key, $values);
        }

        return $given;
    }

    /** The person, or one of the managers, kept the record. Every manager hears it with the name, also the one who pressed. */
    public function kept(DataRightsRequest $request): void
    {
        $person = self::person($request);
        if ($person->user_id !== null) {
            $this->tell($this->receivers($request), $person, 'accounts.deletion_kept');

            return;
        }
        $this->tell($this->receivers($request), $person, 'accounts.dependant_deletion_kept', ['name' => $person->display_name], text: false);
    }

    /** An admin took the accept back: the record is open and the request still stands. */
    public function acceptUndone(DataRightsRequest $request): void
    {
        $this->tell($this->receivers($request), self::person($request), 'accounts.deletion_accept_undone');
    }

    /** To operations and the admins, once each: a deletion could not be finished. The list of requests shows which and why. */
    public function stopped(DataRightsRequest $request): void
    {
        $staff = [];
        foreach ([...DataRequests::operations(), ...SecurityNotices::activeAdmins()] as $user) {
            $staff[$user->id] = $user;
        }
        foreach ($staff as $user) {
            AccountNotices::sendAfterCommit($user, self::STOPPED);
        }
    }

    /** @param  'accepted'|'last_notice'  $what */
    private static function keyFor(Person $person, string $what): string
    {
        return match (true) {
            $person->user_id !== null => "accounts.deletion_{$what}",
            $person->deleted_at !== null => "accounts.removed_deletion_{$what}",
            default => "accounts.dependant_deletion_{$what}",
        };
    }

    /**
     * @param  list<User>  $users
     * @param  array<string, string>  $values
     */
    private function tell(array $users, Person $person, string $key, array $values = [], bool $inApp = true, bool $text = true): void
    {
        foreach ($users as $user) {
            if ($inApp) {
                AccountNotices::sendAfterCommit($user, $key, $values, personId: $person->id);
            }
            if ($text) {
                DB::afterCommit(function () use ($user, $key, $values): void {
                    try {
                        $this->send($user, $key, $values);
                    } catch (SmsUnavailable) {
                        // No SMS gateway here: the in-app notice stands, and an accept asked for the gateway first (DeletionChecks).
                    } catch (Throwable $e) {
                        // What this tells of is committed: a fault with one text is reported and never keeps the others from hearing it.
                        report($e);
                    }
                });
            }
        }
    }

    /**
     * The texts of an accept. The person is signed out and finds no notice in the app, so a text that could not be handed over
     * is told to operations, once: they see on the list whom to call (review RW8F1, L5). One that goes wrong stops no other.
     *
     * @param  list<User>  $users
     * @param  array<string, string>  $values
     */
    private function textAccept(array $users, string $key, array $values): void
    {
        DB::afterCommit(function () use ($users, $key, $values): void {
            $given = 0;
            foreach ($users as $user) {
                try {
                    $given += $this->send($user, $key, $values) ? 1 : 0;
                } catch (SmsUnavailable) {
                    continue;
                } catch (Throwable $fault) {
                    report($fault);
                }
            }
            if ($given < count($users)) {
                $this->tellOperations(self::UNTEXTED);
            }
        });
    }

    /** @param  array<string, string>  $values */
    private function tellOperations(string $key, array $values = []): void
    {
        foreach (DataRequests::operations() as $staff) {
            AccountNotices::sendAfterCommit($staff, $key, $values);
        }
    }

    /**
     * @param  array<string, string>  $values
     * @return bool false: this login has no number any more
     *
     * @throws SmsUnavailable
     */
    private function send(User $user, string $key, array $values): bool
    {
        $phone = $user->phone_enc;
        if ($user->status === 'erased' || ! is_string($phone) || $phone === '') {
            return false;
        }
        $template = NotificationTemplate::query()->publishedFor($key, NotifyChannel::Sms, $user->locale === 'en' ? 'en' : 'bn')->firstOrFail();
        $brand = BrandTheme::for(Request::create('/'))->name($template->locale);
        $this->sms->send($phone, $this->renderer->render((string) $template->body, ['brand' => $brand] + $values), $key);

        return true;
    }

    private static function person(DataRightsRequest $request): Person
    {
        return $request->person()->firstOrFail();
    }

    private static function day(CarbonInterface $moment): string
    {
        return DateFormat::date($moment);
    }
}
