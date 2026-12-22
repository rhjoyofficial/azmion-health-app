<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Notify\NotifyChannel;
use App\Core\Notify\Sms\SmsSender;
use App\Core\Notify\Sms\SmsUnavailable;
use App\Core\Notify\TemplateRenderer;
use App\Core\Ui\BrandTheme;
use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * "We have started work on your deletion request. You can still cancel it." (plan-WP-08 decision 29, review R13): in-app
 * and by SMS, to everybody who can still cancel it: the person's own login, else every live manager of their family.
 * For a dependant the family removed: to the managers of the group they were removed from, who cannot cancel it and are
 * told to contact us; when none of them is left, to operations (review RW8D1, M4).
 * It names nobody and says nothing about health (T13). Operations cannot start a deletion without it.
 */
final class DeletionNotices
{
    public const string STARTED = 'accounts.deletion_in_progress';

    /** Of a removed dependant: to the former managers, and to operations when there is none. */
    public const string STARTED_REMOVED = 'accounts.removed_deletion_in_progress';

    public const string UNTOLD = 'accounts.removed_deletion_untold';

    public function __construct(
        private readonly Families $families,
        private readonly FormerFamily $former,
        private readonly SmsSender $sms,
        private readonly TemplateRenderer $renderer,
    ) {}

    /** Call inside the transaction that moves the request; everything goes out after its commit. */
    public function started(DataRightsRequest $request): void
    {
        $person = $request->person()->firstOrFail();
        $removed = $person->deleted_at !== null;
        $key = $removed ? self::STARTED_REMOVED : self::STARTED;
        $told = $removed ? $this->former->managersOf($person->id) : $this->families->managersOf($person);
        foreach ($told as $user) {
            AccountNotices::sendAfterCommit($user, $key, personId: $person->id);
            DB::afterCommit(fn () => $this->text($user, $key));
        }
        if ($removed && $told === []) {
            foreach (DataRequests::operations() as $staff) {
                AccountNotices::sendAfterCommit($staff, self::UNTOLD);
            }
        }
    }

    private function text(User $user, string $key): void
    {
        $phone = $user->phone_enc;
        if ($user->status === 'erased' || ! is_string($phone) || $phone === '') {
            return;
        }
        $template = NotificationTemplate::query()->publishedFor($key, NotifyChannel::Sms, $user->locale === 'en' ? 'en' : 'bn')->firstOrFail();
        try {
            $this->sms->send($phone, $this->renderer->render((string) $template->body, ['brand' => BrandTheme::for(Request::create('/'))->name($template->locale)]), $key);
        } catch (SmsUnavailable) {
            // No SMS gateway here: the in-app notice stands.
        }
    }
}
