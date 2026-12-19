<?php

declare(strict_types=1);

namespace App\Core\Notify\Sms;

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Phone\BdPhone;
use App\Models\User;

/**
 * The sample guard around whatever sender is bound (plan-WP-07 decision 8, R27, R15 of plan-WP-05): a message to the
 * sample number block `+88013000000NN` or to an `is_sample` user always goes to the log only, even when a real SMS
 * gateway is bound in a later WP, so sample data can never text a real person. Every other message goes to the bound
 * sender, and `available()` is that sender's answer.
 */
final class SampleSafeSmsSender implements SmsSender
{
    /** The sample phone block (spec/02 sample data, WP-05 LoginsSample): +8801300000000 to +8801300000099. */
    private const string SAMPLE_BLOCK = '/^\+88013000000\d{2}$/';

    public function __construct(
        private readonly SmsSender $inner,
        private readonly LogOnlySmsSender $logOnly,
    ) {}

    public function available(): bool
    {
        return $this->inner->available();
    }

    public function send(string $to, string $body, string $templateKey): void
    {
        $e164 = BdPhone::parse($to);

        if ($this->isSample($e164)) {
            $this->logOnly->send($e164, $body, $templateKey);

            return;
        }

        $this->inner->send($e164, $body, $templateKey);
    }

    private function isSample(string $e164): bool
    {
        return preg_match(self::SAMPLE_BLOCK, $e164) === 1
            || User::query()
                ->where('phone_hash', Bytea::literal(BlindIndex::of(BlindIndex::PHONE, $e164)))
                ->where('is_sample', true)
                ->exists();
    }
}
