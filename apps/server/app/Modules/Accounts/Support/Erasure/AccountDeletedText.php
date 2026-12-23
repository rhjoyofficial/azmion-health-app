<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support\Erasure;

use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Notify\NotifyChannel;
use App\Core\Notify\Sms\SmsSender;
use App\Core\Notify\TemplateRenderer;
use App\Core\Ui\BrandTheme;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * "Your account was deleted", the last text of all (plan-WP-08 decision 33, after commit). The number is captured before
 * the erasure, because afterwards nothing here knows it. The erasure stands whatever becomes of this text: a missing
 * template or a gateway that is down is reported and undoes nothing.
 */
final class AccountDeletedText
{
    public const string KEY = 'accounts.account_deleted';

    public function __construct(private readonly SmsSender $sms, private readonly TemplateRenderer $renderer) {}

    public function sendAfterCommit(?string $phone, string $locale): void
    {
        if ($phone === null || $phone === '') {
            return;
        }
        DB::afterCommit(function () use ($phone, $locale): void {
            try {
                $template = NotificationTemplate::query()->publishedFor(self::KEY, NotifyChannel::Sms, $locale === 'en' ? 'en' : 'bn')->firstOrFail();
                $brand = BrandTheme::for(Request::create('/'))->name($template->locale);
                $this->sms->send($phone, $this->renderer->render((string) $template->body, ['brand' => $brand]), self::KEY);
            } catch (Throwable $failed) {
                report($failed);
            }
        });
    }
}
