<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Notify\BesideTheChange;
use App\Core\Notify\Circle;
use App\Core\Notify\MessageAbout;
use App\Core\Notify\MessageState;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Outbox;
use App\Core\Notify\OutgoingSms;
use App\Core\Notify\Pot;
use App\Core\Notify\SmsTexts;
use App\Core\Time\Clock;
use App\Core\Time\DateFormat;
use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\Erasure\DeletionStops;
use App\Modules\Foundation\Support\SecurityNotices;
use Carbon\CarbonInterface;
use LogicException;

/**
 * Everything that is said about a deletion, one method per notice (plan-WP-08 decisions 29, 33, 42 and 51; CR-28). Who is
 * told is one rule (receivers()): the person's own login; for a dependant every manager with an open login; for a dependant
 * the family removed the managers of the group they were removed from, who cannot keep it themselves and are told to contact
 * us; and operations when nobody of that family is left.
 *
 * The texts name the date and the button, nobody and nothing about health (T13); only "was kept" names the dependant, in the
 * app, to their managers. NoticeRules lets these texts pass to a switched-off person, because they are how that person hears of it
 * at all.
 *
 * Call every method but textLastNotice() inside the transaction that makes it true: its texts are rows of that transaction
 * and go out after the commit, and a text nobody can send leaves the in-app notice. textLastNotice() is the other way round:
 * nothing is erased on a notice that was not handed over, so it waits for the answer and gives back the row that holds it.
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
        private readonly Outbox $outbox,
        private readonly SmsTexts $texts,
        private readonly Clock $clock,
    ) {}

    /** Operations look at the request; whoever is told can still cancel it. Operations cannot start a deletion without this. */
    public function started(DataRightsRequest $request): void
    {
        $person = self::person($request);
        $told = $this->receivers($request);
        $this->tell($told, $request, $person->deleted_at !== null ? self::STARTED_REMOVED : self::STARTED);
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
        $this->tell($others, $request, 'accounts.dependant_deletion_requested');
    }

    /** The accept: switched off, with the last day to come back (`erase_after`). The person is signed out, so they get a text alone. */
    public function accepted(DataRightsRequest $request): void
    {
        $person = self::person($request);
        $told = $this->receivers($request);
        $date = self::day($request->erase_after ?? throw new LogicException('an accepted deletion has a date'));
        $key = self::keyFor($request, $person, 'accepted');
        if ($person->user_id === null) {
            $this->tell($told, $request, $key, ['date' => $date], text: false);
        }
        $this->textAccept($request, $told, $key, ['date' => $date]);
        if ($person->deleted_at !== null && $told === []) {
            $this->tellOperations($key, ['date' => $date]);
        }
    }

    /**
     * The logins a notice about this deletion goes to now; the caller of textLastNotice() reads them under its locks.
     *
     * @return list<User>
     */
    public function receivers(DataRightsRequest $request): array
    {
        $person = self::person($request);

        return $person->deleted_at !== null ? $this->former->managersOf($person->id) : $this->families->managersOf($person);
    }

    /**
     * The text of the last notice to one of the receivers, sent NOW and outside every transaction: no lock is held while a text
     * goes out. The row says what became of it (plan-WP-15 decision 1), so a worker that died after the text left finds it here
     * and sends no second one. The caller records it (`last_notice_at`), and only then the notice counts.
     *
     * @param  CarbonInterface  $eraseAfter  the date the text names (DeletionDates::afterNotice)
     * @return MessageLog|null null: this login has no number any more
     */
    public function textLastNotice(DataRightsRequest $request, User $user, CarbonInterface $eraseAfter): ?MessageLog
    {
        $person = self::person($request);
        $about = new MessageAbout('deletion', $request->id);
        $key = self::keyFor($request, $person, 'last_notice');
        $last = $this->outbox->lastAbout($about, userId: $user->id, templateKey: $key);
        if ($last !== null && $this->isOfThisNotice($last, $request, $user)) {
            return $last;
        }
        $sms = $this->sms($user, $request, $key, ['date' => self::day($eraseAfter)]);
        if ($sms === null) {
            return null;
        }
        $this->outbox->smsNow($sms);

        return $this->outbox->lastAbout($about, userId: $user->id, templateKey: $key);
    }

    /**
     * In the transaction that records the last notice: the managers of a dependant find it in the app as well, and for a removed
     * dependant with nobody left operations get it.
     *
     * @param  list<User>  $receivers  receivers(), as the caller read them under its locks
     */
    public function lastNoticeGiven(DataRightsRequest $request, array $receivers, CarbonInterface $eraseAfter): void
    {
        $person = self::person($request);
        $key = self::keyFor($request, $person, 'last_notice');
        $values = ['date' => self::day($eraseAfter)];
        if ($receivers === []) {
            $this->tellOperations($key, $values);
        } elseif ($person->user_id === null) {
            $this->tell($receivers, $request, $key, $values, text: false);
        }
    }

    /**
     * The text of an earlier run that still speaks for this one: written in this wait, not longer ago than the mornings a notice is
     * tried, to the number the login has now, and no run has dealt with its end yet: a notice that was recorded, or failed, is over.
     */
    private function isOfThisNotice(MessageLog $row, DataRightsRequest $request, User $user): bool
    {
        return $request->switched_off_at !== null && $row->created_at->greaterThanOrEqualTo($request->switched_off_at)
            && $row->created_at->greaterThan($this->clock->now()->subDays(DeletionStops::NOTICE_TRIES))
            && ($row->to_hash === null || hash_equals($row->to_hash, (string) $user->phone_hash))
            && $row->followed_up_at === null
            && (MessageState::from($row->status)->handedOver() || $row->due_at !== null || $row->endedWithoutArriving());
    }

    /** The person, or one of the managers, kept the record. Every manager hears it with the name, also the one who pressed. */
    public function kept(DataRightsRequest $request): void
    {
        $person = self::person($request);
        if ($person->user_id !== null) {
            $this->tell($this->receivers($request), $request, 'accounts.deletion_kept');

            return;
        }
        $this->tell($this->receivers($request), $request, 'accounts.dependant_deletion_kept', ['name' => $person->display_name], text: false);
    }

    /** An admin took the accept back: the record is open and the request still stands. */
    public function acceptUndone(DataRightsRequest $request): void
    {
        $this->tell($this->receivers($request), $request, 'accounts.deletion_accept_undone');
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
    private static function keyFor(DataRightsRequest $request, Person $person, string $what): string
    {
        return match (true) {
            // These words name no button: nobody can keep that record.
            $request->getAttribute('origin') === DataRequests::RESTORE => "accounts.restored_deletion_{$what}",
            $person->user_id !== null => "accounts.deletion_{$what}",
            $person->deleted_at !== null => "accounts.removed_deletion_{$what}",
            default => "accounts.dependant_deletion_{$what}",
        };
    }

    /**
     * @param  list<User>  $users
     * @param  array<string, string>  $values
     */
    private function tell(array $users, DataRightsRequest $request, string $key, array $values = [], bool $inApp = true, bool $text = true): void
    {
        foreach ($users as $user) {
            if ($inApp) {
                AccountNotices::sendAfterCommit($user, $key, $values, personId: $request->person_id);
            }
            if ($text) {
                $this->write($user, $request, $key, $values);
            }
        }
    }

    /**
     * The texts of an accept. The person is signed out and finds no notice in the app, so operations hear of a text that did not
     * arrive, once: they see on the list whom to call (review RW8F1, L5). DeletionText tells them when the row ends without it.
     *
     * @param  list<User>  $users
     * @param  array<string, string>  $values
     */
    private function textAccept(DataRightsRequest $request, array $users, string $key, array $values): void
    {
        $written = array_filter($users, fn (User $user): bool => $this->write($user, $request, $key, $values, mustArrive: true));
        if (count($written) < count($users)) {
            $this->acceptUntexted();
        }
    }

    public function acceptUntexted(): void
    {
        $this->tellOperations(self::UNTEXTED);
    }

    /** @param  array<string, string>  $values */
    private function write(User $user, DataRightsRequest $request, string $key, array $values, bool $mustArrive = false): bool
    {
        $isWritten = false;
        BesideTheChange::write(function () use ($user, $request, $key, $values, $mustArrive, &$isWritten): void {
            $sms = $this->sms($user, $request, $key, $values, $mustArrive);
            if ($sms !== null) {
                $this->outbox->sms($sms);
                $isWritten = true;
            }
        });

        return $isWritten;
    }

    /** @param  array<string, string>  $values */
    private function tellOperations(string $key, array $values = []): void
    {
        foreach (DataRequests::operations() as $staff) {
            AccountNotices::sendAfterCommit($staff, $key, $values);
        }
    }

    /**
     * The circle is the login itself, because no other circle knows who hears of a deletion: the person when they are switched off, and
     * the former managers of a removed dependant. DeletionText asks receivers() again when the text leaves, so a manager who left the
     * family meanwhile hears nothing about the child.
     *
     * @param  array<string, string>  $values
     * @return OutgoingSms|null null: this login has no number any more
     */
    private function sms(User $user, DataRightsRequest $request, string $key, array $values, bool $mustArrive = false): ?OutgoingSms
    {
        $phone = $user->phone_enc;
        if ($user->status === 'erased' || ! is_string($phone) || $phone === '') {
            return null;
        }
        $text = $this->texts->of($key, $user->locale, $values) ?? throw new LogicException("no published text for {$key}");

        return OutgoingSms::toLogin($user->id, $key, $text->body, Pot::Urgent, Circle::Login, $request->person_id,
            new MessageAbout('deletion', $request->id), mustArrive: $mustArrive, templateVersion: $text->version);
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
