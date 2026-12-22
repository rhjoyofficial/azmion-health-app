<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Http\PublicUrl;
use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Notify\NotificationLink;
use App\Core\Notify\NotifyChannel;
use App\Core\Notify\Sms\SmsSender;
use App\Core\Notify\Sms\SmsUnavailable;
use App\Core\Notify\TemplateRenderer;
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
    ) {}

    /**
     * A request was opened: the owner hears it on the app and, with a single-use link to object, on the OLD number; the
     * staff who may decide it hear that one waits. The link is of the configured public address (PublicUrl). The text names
     * no time: the link lives 72 hours, but an approval may end it sooner.
     */
    public function opened(PhoneChangeRequest $request, string $oldPhone): void
    {
        $owner = User::query()->findOrFail($request->user_id);
        $link = new NotificationLink(self::LINK, $request->id);
        AccountNotices::sendAfterCommit($owner, 'accounts.phone_move_requested', link: $link);

        $ticket = $this->tickets->handle(TicketKind::MoveObjection, Surface::PatientWeb, (string) $request->getAttribute('old_phone_hash'),
            'patient', $owner->id, state: ['request_id' => $request->id])->ticket;
        $this->text($oldPhone, 'accounts.phone_move_requested', $owner->locale,
            ['link' => PublicUrl::to('/phone-move/object/'.$ticket)]);

        $this->toStaff('accounts.phone_move_received', $request);
    }

    /** The owner stopped the move: the staff who decide hear it, with a link to the stopped request. */
    public function objected(PhoneChangeRequest $request): void
    {
        $this->toStaff('accounts.phone_move_objected', $request);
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

    /** Refused by staff: the number the request came from hears that nothing moved, in words that tell nothing of the account. */
    public function refusedAfterCommit(string $newPhone): void
    {
        // The language of the account would be a detail of it: the patient default of the platform.
        $locale = $this->settings->oneOf('lang.patient_default', 'bn', UiPreferences::LOCALES);
        DB::afterCommit(fn () => $this->text($newPhone, 'accounts.phone_move_refused', $locale));
    }

    /**
     * One text message; no gateway means no message, and the in-app notice stays.
     *
     * @param  array<string, string|int>  $values
     */
    private function text(string $phone, string $key, string $locale, array $values = []): void
    {
        $template = NotificationTemplate::query()->publishedFor($key, NotifyChannel::Sms, $locale)->first()
            ?? NotificationTemplate::query()->publishedFor($key, NotifyChannel::Sms, $locale === 'bn' ? 'en' : 'bn')->first();
        if ($template === null || ! $this->sms->available()) {
            return;
        }
        $brand = BrandTheme::for(Request::create('/'))->name($template->locale);
        try {
            $this->sms->send($phone, $this->renderer->render((string) $template->body, ['brand' => $brand] + $values), $key);
        } catch (SmsUnavailable) {
            // Nothing to do: see above.
        }
    }

    /** Every active account that may decide a move. */
    private function toStaff(string $key, PhoneChangeRequest $request): void
    {
        foreach (MoveDeciders::all() as $user) {
            AccountNotices::sendAfterCommit($user, $key, link: new NotificationLink(self::LINK, $request->id));
        }
    }
}
