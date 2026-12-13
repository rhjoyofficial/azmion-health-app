<?php

declare(strict_types=1);

namespace App\Core\Notify\Sms;

use App\Core\Crypto\BlindIndex;
use App\Core\Notify\Models\MessageLog;
use App\Core\Phone\BdPhone;
use App\Core\Time\Clock;

/**
 * The only SMS sender of this build (plan-WP-07 decision 8, K6): nothing leaves the server. Each message becomes one
 * `message_logs` row (channel sms, provider log_only, body encrypted, number as blind index and mask), which the
 * developer message log `/dev/messages` shows. Bound only on a developer PC with sample mode on (SmsBinding), and
 * always used for sample data (SampleSafeSmsSender). Nothing is written to the Laravel log: the body holds the code.
 */
final class LogOnlySmsSender implements SmsSender
{
    public function __construct(private readonly Clock $clock) {}

    public function available(): bool
    {
        return true;
    }

    public function send(string $to, string $body, string $templateKey): void
    {
        $e164 = BdPhone::parse($to);
        $now = $this->clock->now();

        MessageLog::query()->create([
            'channel' => 'sms',
            'to_hash' => BlindIndex::of(BlindIndex::PHONE, $e164),
            'to_masked' => BdPhone::mask($e164),
            'template_key' => $templateKey,
            'body_enc' => $body,
            'provider' => 'log_only',
            'status' => 'logged',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
