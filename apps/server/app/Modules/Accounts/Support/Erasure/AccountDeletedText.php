<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support\Erasure;

use App\Core\Notify\Outbox;
use App\Core\Notify\OutgoingSms;
use App\Core\Notify\Pot;
use App\Core\Notify\SmsTexts;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * "Your account is deleted", the last text of all (plan-WP-08 decision 33). The number is captured before the erasure, because
 * afterwards nothing here knows it; it stands in the row of the message until that ends, and leads to nobody. The erasure stands
 * whatever becomes of the text: missing words are reported and undo nothing.
 */
final class AccountDeletedText
{
    public const string KEY = 'accounts.account_deleted';

    public function __construct(private readonly Outbox $outbox, private readonly SmsTexts $texts) {}

    /** Written with the erasure, sent after its commit. */
    public function sendAfterCommit(?string $phone, string $locale): void
    {
        if ($phone === null || $phone === '') {
            return;
        }
        // A transaction of its own inside the erasure, so an error here ends only this text.
        rescue(fn () => DB::transaction(function () use ($phone, $locale): void {
            // Its own exception: the framework never reports a model that is not found.
            $text = $this->texts->of(self::KEY, $locale) ?? throw new LogicException('no published text for '.self::KEY);
            $this->outbox->sms(OutgoingSms::toNumber($phone, self::KEY, $text->body, Pot::Urgent, templateVersion: $text->version));
        }));
    }
}
