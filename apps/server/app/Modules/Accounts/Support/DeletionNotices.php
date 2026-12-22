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
 * It names nobody and says nothing about health (T13). Operations cannot start a deletion without it.
 */
final class DeletionNotices
{
    public const string STARTED = 'accounts.deletion_in_progress';

    public function __construct(
        private readonly Families $families,
        private readonly SmsSender $sms,
        private readonly TemplateRenderer $renderer,
    ) {}

    /** Call inside the transaction that moves the request; everything goes out after its commit. */
    public function started(DataRightsRequest $request): void
    {
        foreach ($this->families->managersOf($request->person()->firstOrFail()) as $user) {
            AccountNotices::sendAfterCommit($user, self::STARTED, personId: $request->person_id);
            DB::afterCommit(fn () => $this->text($user));
        }
    }

    private function text(User $user): void
    {
        $phone = $user->phone_enc;
        if ($user->status === 'erased' || ! is_string($phone) || $phone === '') {
            return;
        }
        $template = NotificationTemplate::query()->publishedFor(self::STARTED, NotifyChannel::Sms, $user->locale === 'en' ? 'en' : 'bn')->firstOrFail();
        try {
            $this->sms->send($phone, $this->renderer->render((string) $template->body, ['brand' => BrandTheme::for(Request::create('/'))->name($template->locale)]), self::STARTED);
        } catch (SmsUnavailable) {
            // No SMS gateway here: the in-app notice stands.
        }
    }
}
