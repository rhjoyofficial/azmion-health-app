<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Http\PublicUrl;
use App\Core\Notify\BesideTheChange;
use App\Core\Notify\MessageAbout;
use App\Core\Notify\MessageState;
use App\Core\Notify\NotificationLink;
use App\Core\Notify\Outbox;
use App\Core\Notify\OutgoingSms;
use App\Core\Notify\Pot;
use App\Core\Notify\Sms\SmsSender;
use App\Core\Notify\Sms\SmsUnavailable;
use App\Core\Notify\SmsTexts;
use App\Core\Ui\UiPreferences;
use App\Core\Ui\UiSettings;
use App\Models\User;
use App\Modules\Accounts\Jobs\NoteOwnerWarnedJob;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Foundation\Actions\IssueTicket;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\TicketKind;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Who hears what about a support number move (plan-WP-08 decisions 37 and 42). Every text leaves out names, numbers and
 * the reason a match failed: the person who reads it may not be the owner of the account.
 */
final class PhoneMoveNotices
{
    /** The two texts of warnOwner(): the approval waits until one of them was handed over. */
    public const string MOVE_WARNING = 'accounts.phone_move_requested';

    public const string RETURN_WARNING = 'accounts.phone_return_requested';

    private const string LINK = 'phone_move';

    public function __construct(
        private readonly IssueTicket $tickets,
        private readonly SmsSender $sms,
        private readonly SmsTexts $texts,
        private readonly Outbox $outbox,
        private readonly UiSettings $settings,
    ) {}

    /** A request was opened: the owner hears it on the app, and the staff who may decide it hear that one waits. */
    public function opened(PhoneChangeRequest $request): void
    {
        if ($request->returns) {
            // The account is locked, so the app shows its holder nothing: they hear it by the text of warnOwner.
            $this->toStaff('accounts.phone_return_received', $request);

            return;
        }
        AccountNotices::sendAfterCommit(User::query()->findOrFail($request->user_id), 'accounts.phone_move_requested', link: new NotificationLink(self::LINK, $request->id));
        $this->toStaff('accounts.phone_move_received', $request);
    }

    /**
     * The warning to the OLD number, with a single-use link to object at the configured public address (PublicUrl). The text
     * names no time: an approval may end the link before the owner reads it. Here it is only written down; the wait of CR-33
     * counts from the moment a service took it, and NoteOwnerWarnedJob writes that moment on the request (plan-WP-15 decision 1).
     * While one is on its way, or has arrived, no second one is written.
     *
     * @return bool false: one is still on its way
     *
     * @throws SmsUnavailable the owner cannot be warned: no gateway, or no words for it
     */
    public function warnOwner(PhoneChangeRequest $request, string $oldPhone): bool
    {
        return DB::transaction(function () use ($request, $oldPhone): bool {
            // Two at the same moment: the second one waits here and finds the text of the first.
            PhoneChangeRequest::query()->whereKey($request->id)->lockForUpdate()->first();
            $key = $request->returns ? self::RETURN_WARNING : self::MOVE_WARNING;
            $about = new MessageAbout('phone_move', $request->id);
            $last = $this->outbox->lastAbout($about, $oldPhone, templateKey: $key);
            if ($last !== null && $last->due_at !== null) {
                return false;
            }
            if ($last === null || ! MessageState::from($last->status)->handedOver()) {
                $owner = User::query()->findOrFail($request->user_id);
                if (! $this->canText()) {
                    throw SmsUnavailable::noGateway();
                }
                $ticket = $this->tickets->handle(TicketKind::MoveObjection, Surface::PatientWeb, (string) $request->getAttribute('old_phone_hash'),
                    'patient', $owner->id, state: ['request_id' => $request->id])->ticket;
                if (! $this->text($oldPhone, $key, $owner->locale, ['link' => PublicUrl::to('/phone-move/object/'.$ticket)], $owner, $about)) {
                    throw SmsUnavailable::noGateway();
                }
            }
            $id = $request->id;
            DB::afterCommit(fn () => NoteOwnerWarnedJob::dispatch($id));

            return true;
        }, 2);
    }

    /** A text can be sent from here at all. */
    public function canText(): bool
    {
        return $this->sms->available();
    }

    /** Another number claims the account of an open request: the staff who decide hear it. */
    public function secondClaim(PhoneChangeRequest $request): void
    {
        $this->toStaff('accounts.phone_move_second_claim', $request);
    }

    /** The owner stopped the move: the staff who decide hear it, with a link to the stopped request. */
    public function objected(PhoneChangeRequest $request): void
    {
        $this->toStaff('accounts.phone_move_objected', $request);
    }

    /** The number the account has now objects to a way back: both sides say the account is theirs, and the request goes on. */
    public function bothClaim(PhoneChangeRequest $request): void
    {
        $this->toStaff('accounts.phone_return_objected', $request);
    }

    /** Approved: the account's new number and its notices hear it; the old number that it is replaced, with $freezeLink. */
    public function completedAfterCommit(PhoneChangeRequest $request, User $owner, string $oldPhone, string $newPhone, string $freezeLink): void
    {
        AccountNotices::sendAfterCommit($owner, 'accounts.phone_move_decided', link: new NotificationLink(self::LINK, $request->id));
        $this->tell($newPhone, 'accounts.phone_move_decided', $owner->locale, owner: $owner);
        $this->tell($oldPhone, 'accounts.phone_move_old_number', $owner->locale, ['link' => $freezeLink, 'hours' => TicketKind::FREEZE_HOURS], $owner);
    }

    /** A way back was approved: the number that is back hears it as after any move; the number given up hears it without a link. */
    public function returnedAfterCommit(PhoneChangeRequest $request, User $owner, string $givenUp, string $back): void
    {
        AccountNotices::sendAfterCommit($owner, 'accounts.phone_move_decided', link: new NotificationLink(self::LINK, $request->id));
        $this->tell($back, 'accounts.phone_move_decided', $owner->locale, owner: $owner);
        $this->tell($givenUp, 'accounts.phone_return_old_number', $owner->locale, owner: $owner);
    }

    /** Refused by staff: the number the request came from hears that nothing moved, in words that tell nothing of the account. */
    public function refusedAfterCommit(string $newPhone): void
    {
        // The language of the account would be a detail of it: the patient default of the platform.
        $locale = $this->settings->oneOf('lang.patient_default', 'bn', UiPreferences::LOCALES);
        $this->tell($newPhone, 'accounts.phone_move_refused', $locale);
    }

    /**
     * A text about a move that is decided: the decision stands whatever is wrong with the text.
     *
     * @param  array<string, string|int>  $values
     */
    private function tell(string $phone, string $key, string $locale, array $values = [], ?User $owner = null): void
    {
        BesideTheChange::write(fn (): bool => $this->text($phone, $key, $locale, $values, $owner) ?: throw new LogicException("no published text for {$key}"));
    }

    /**
     * One text to exactly this number, as a row of the open transaction; the warning of warnOwner() fails with it. False: there are
     * no words for it. Without a service the row says so, and the in-app notice stays.
     *
     * @param  array<string, string|int>  $values
     * @param  User|null  $owner  the account it is about; null when the number may belong to somebody else
     */
    private function text(string $phone, string $key, string $locale, array $values = [], ?User $owner = null, ?MessageAbout $about = null): bool
    {
        $text = $this->texts->of($key, $locale, $values);
        if ($text === null) {
            return false;
        }
        $personId = $owner === null ? null : Person::query()->where('user_id', $owner->id)->value('id');
        $this->outbox->sms(OutgoingSms::toNumber($phone, $key, $text->body, Pot::Urgent, $owner?->id, $personId, $about, templateVersion: $text->version));

        return true;
    }

    /** Every active account that may decide a move. */
    private function toStaff(string $key, PhoneChangeRequest $request): void
    {
        foreach (MoveDeciders::all() as $user) {
            AccountNotices::sendAfterCommit($user, $key, link: new NotificationLink(self::LINK, $request->id));
        }
    }
}
