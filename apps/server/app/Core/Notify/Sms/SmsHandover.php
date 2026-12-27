<?php

declare(strict_types=1);

namespace App\Core\Notify\Sms;

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Logging\ErrorText;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The only class that speaks to an SMS service (plan-WP-15 decisions 1 and 4). Nobody calls it to send: a message goes through
 * the `Outbox`, which writes its row first.
 *
 * The guard for sample data stands in front of every service (plan-WP-07 decision 8, R27): a number of the sample block
 * `+88013000000NN` or of an `is_sample` login is never handed to a service that could reach a person.
 */
final class SmsHandover
{
    /** The sample phone block (spec/02 sample data, WP-05 LoginsSample): +8801300000000 to +8801300000099. */
    private const string SAMPLE_BLOCK = '/^\+88013000000\d{2}$/';

    /** Not a service: what serviceFor() says of sample data where no log is allowed to hold it. */
    public const string SAMPLE = 'sample';

    public function __construct(
        private readonly SmsGateway $gateway,
        private readonly SmsBinding $binding,
    ) {}

    /** Is there a service at all? Asked before anything is read about a person (R3): false = 503 `sms_unavailable`. */
    public function available(): bool
    {
        return ! $this->gateway instanceof NoSmsGateway;
    }

    /** The name of the service that would take a message to this number, about this person; null = none, SAMPLE = nobody may. */
    public function serviceFor(string $e164, ?string $personId = null): ?string
    {
        if ($this->isSample($e164) || ($personId !== null && DB::table('persons')->where('id', $personId)->where('is_sample', true)->exists())) {
            return $this->binding->mayPractise() ? LogOnlySmsGateway::NAME : self::SAMPLE;
        }

        return $this->available() ? $this->gateway->name() : null;
    }

    /** May a text be written down that is never kept elsewhere, such as a code? Only on a developer PC and in tests. */
    public function mayPractise(): bool
    {
        return $this->binding->mayPractise();
    }

    /** Whatever goes wrong here is "unknown": the message may have gone out. */
    public function send(string $service, SmsMessage $message): SmsAnswer
    {
        try {
            return $this->named($service)?->send($message) ?? SmsAnswer::refused('no_service');
        } catch (Throwable $e) {
            Log::warning('sms.no_answer', ['service' => $service, 'message' => $message->reference, 'error' => ErrorText::message($e)]);

            return SmsAnswer::unknown();
        }
    }

    /** Asks the company whose name stands on the row, also when we have another one by now. Null = it cannot tell. */
    public function ask(string $service, string $ourReference): ?SmsAnswer
    {
        try {
            $answer = $this->named($service)?->ask($ourReference);
        } catch (Throwable $e) {
            Log::warning('sms.ask_failed', ['service' => $service, 'message' => $ourReference, 'error' => ErrorText::message($e)]);

            return null;
        }

        return $answer === null || $answer->kind === 'unknown' || $answer->kind === 'later' ? null : $answer;
    }

    private function named(string $service): ?SmsGateway
    {
        return $this->gateway->name() === $service ? $this->gateway : $this->binding->named($service);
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
