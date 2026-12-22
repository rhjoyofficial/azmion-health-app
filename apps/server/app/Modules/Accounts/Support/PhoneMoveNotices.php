<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Audit\AuditLogger;
use App\Core\Http\PublicUrl;
use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Notify\NotificationLink;
use App\Core\Notify\NotifyChannel;
use App\Core\Notify\Sms\SmsSender;
use App\Core\Notify\Sms\SmsUnavailable;
use App\Core\Notify\TemplateRenderer;
use App\Core\Time\Clock;
use App\Core\Ui\BrandTheme;
use App\Core\Ui\UiPreferences;
use App\Core\Ui\UiSettings;
use App\Models\User;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Foundation\Actions\IssueTicket;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\TicketKind;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Who hears what about a support number move (plan-WP-08 decisions 37 and 42). Every text leaves out names, numbers and
 * the reason a match failed: the person who reads it may not be the owner of the account.
 */
final class PhoneMoveNotices
{
    private const string LINK = 'phone_move';

    public function __construct(
        private readonly IssueTicket $tickets,
        private readonly SmsSender $sms,
        private readonly TemplateRenderer $renderer,
        private readonly UiSettings $settings,
        private readonly Clock $clock,
        private readonly AuditLogger $audit,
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
     * names no time: an approval may end the link before the owner reads it. The first text the sender took is written on the
     * request: the wait of CR-33 counts from it (review RW8D2, M-2).
     *
     * @throws SmsUnavailable the owner was not warned: no gateway, or no words for it
     */
    public function warnOwner(PhoneChangeRequest $request, string $oldPhone): void
    {
        $owner = User::query()->findOrFail($request->user_id);
        $ticket = $this->tickets->handle(TicketKind::MoveObjection, Surface::PatientWeb, (string) $request->getAttribute('old_phone_hash'),
            'patient', $owner->id, state: ['request_id' => $request->id])->ticket;
        if (! $this->text($oldPhone, $request->returns ? 'accounts.phone_return_requested' : 'accounts.phone_move_requested', $owner->locale, ['link' => PublicUrl::to('/phone-move/object/'.$ticket)])) {
            throw SmsUnavailable::noGateway();
        }
        DB::transaction(function () use ($request): void {
            $now = $this->clock->now();
            $first = PhoneChangeRequest::query()->whereKey($request->id)->whereNull('owner_warned_at')
                ->update(['owner_warned_at' => $now->format('Y-m-d H:i:s.uP'), 'updated_at' => $now->format('Y-m-d H:i:s.uP')]);
            if ($first === 1) {
                $this->audit->audit('phone_move.owner_warned', $request);
            }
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
        DB::afterCommit(function () use ($owner, $oldPhone, $newPhone, $freezeLink): void {
            $this->text($newPhone, 'accounts.phone_move_decided', $owner->locale);
            $this->text($oldPhone, 'accounts.phone_move_old_number', $owner->locale, ['link' => $freezeLink, 'hours' => TicketKind::FREEZE_HOURS]);
        });
    }

    /** A way back was approved: the number that is back hears it as after any move; the number given up hears it without a link. */
    public function returnedAfterCommit(PhoneChangeRequest $request, User $owner, string $givenUp, string $back): void
    {
        AccountNotices::sendAfterCommit($owner, 'accounts.phone_move_decided', link: new NotificationLink(self::LINK, $request->id));
        DB::afterCommit(function () use ($owner, $givenUp, $back): void {
            $this->text($back, 'accounts.phone_move_decided', $owner->locale);
            $this->text($givenUp, 'accounts.phone_return_old_number', $owner->locale);
        });
    }

    /** Refused by staff: the number the request came from hears that nothing moved, in words that tell nothing of the account. */
    public function refusedAfterCommit(string $newPhone): void
    {
        // The language of the account would be a detail of it: the patient default of the platform.
        $locale = $this->settings->oneOf('lang.patient_default', 'bn', UiPreferences::LOCALES);
        DB::afterCommit(function () use ($newPhone, $locale): void {
            $this->text($newPhone, 'accounts.phone_move_refused', $locale);
        });
    }

    /**
     * One text message, and whether the sender took it; no gateway means no message, and the in-app notice stays.
     *
     * @param  array<string, string|int>  $values
     */
    private function text(string $phone, string $key, string $locale, array $values = []): bool
    {
        $template = NotificationTemplate::query()->publishedFor($key, NotifyChannel::Sms, $locale)->first()
            ?? NotificationTemplate::query()->publishedFor($key, NotifyChannel::Sms, $locale === 'bn' ? 'en' : 'bn')->first();
        if ($template === null || ! $this->sms->available()) {
            return false;
        }
        $brand = BrandTheme::for(Request::create('/'))->name($template->locale);
        try {
            $this->sms->send($phone, $this->renderer->render((string) $template->body, ['brand' => $brand] + $values), $key);
        } catch (SmsUnavailable) {
            return false;
        }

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
