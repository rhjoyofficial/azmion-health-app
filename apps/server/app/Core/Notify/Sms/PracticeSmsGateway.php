<?php

declare(strict_types=1);

namespace App\Core\Notify\Sms;

use App\Core\Time\Clock;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Config\Repository as Config;
use RuntimeException;

/**
 * A service to practise with (plan-WP-15 decision 4, `SMS_GATEWAY=practice`): it behaves like a real one and sends nothing.
 * Only on a developer PC and in tests with sample mode on. The last two digits of these numbers have a meaning, every other
 * number is taken:
 *
 *   +8801900000001  taken, and it arrives          +8801900000004  answers too late: it did take it, ask() knows
 *   +8801900000002  taken, never arrives           +8801900000005  the line breaks: nobody knows
 *   +8801900000003  refused, wrong number          +8801900000006  "later", every time
 *
 * With SMS_PRACTICE_PER_SECOND above 0 it says "later" to everybody above that speed, as a real one does.
 */
final class PracticeSmsGateway implements SmsGateway
{
    public const string NAME = 'practice';

    private const string NUMBERS = '+88019000000';

    public function __construct(
        private readonly Repository $cache,
        private readonly Config $config,
        private readonly Clock $clock,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function send(SmsMessage $message): SmsAnswer
    {
        if ($this->isTooFast()) {
            return SmsAnswer::later(1);
        }

        $number = 'P-'.$message->reference;

        return match (str_starts_with($message->to, self::NUMBERS) ? substr($message->to, -2) : '01') {
            '03' => SmsAnswer::refused('wrong_number'),
            '04' => $this->takeButStaySilent($message->reference, $number),
            '05' => throw new RuntimeException('practice: the line broke'),
            '06' => SmsAnswer::later(),
            default => SmsAnswer::accepted($number),
        };
    }

    public function ask(string $ourReference): ?SmsAnswer
    {
        $number = $this->cache->get(self::key($ourReference));

        return is_string($number) ? SmsAnswer::accepted($number) : null;
    }

    private function takeButStaySilent(string $reference, string $number): SmsAnswer
    {
        $this->cache->put(self::key($reference), $number, 3600);

        return SmsAnswer::unknown();
    }

    private function isTooFast(): bool
    {
        $limit = (int) $this->config->get('sms.practice.per_second');
        if ($limit < 1) {
            return false;
        }
        $second = 'sms.practice.second.'.$this->clock->now()->getTimestamp();
        $this->cache->add($second, 0, 5);

        return (int) $this->cache->increment($second) > $limit;
    }

    private static function key(string $reference): string
    {
        return "sms.practice.taken.{$reference}";
    }
}
