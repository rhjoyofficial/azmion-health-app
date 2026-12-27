<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Notify\Sms\SmsAnswer;
use App\Core\Notify\Sms\SmsGateway;
use App\Core\Notify\Sms\SmsMessage;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * An SMS service for tests (plan-WP-15): it says what the test tells it to say, and writes down what it was asked. Nothing leaves
 * the server. Without an answer of its own it takes every message.
 */
final class FakeSmsGateway implements SmsGateway
{
    /** @var list<SmsMessage> what we handed over, also when the answer was a "no" or silence */
    public array $handed = [];

    /** @var list<string> the references we asked about */
    public array $asked = [];

    /** @var list<int> how many transactions were open at each call */
    public array $levels = [];

    /** @var list<SmsAnswer|Closure(SmsMessage): SmsAnswer> the next answers, in order; the last one stays */
    private array $answers = [];

    /** @var array<string, SmsAnswer> what the service knows about a reference */
    private array $knows = [];

    public function __construct(private readonly string $name = 'test_company') {}

    /** Bound as the service of this app. */
    public static function bind(string $name = 'test_company'): self
    {
        $gateway = new self($name);
        app()->instance(SmsGateway::class, $gateway);

        return $gateway;
    }

    /** @param  SmsAnswer|Closure(SmsMessage): SmsAnswer  ...$answers */
    public function says(SmsAnswer|Closure ...$answers): self
    {
        $this->answers = array_values($answers);

        return $this;
    }

    public function knows(string $reference, SmsAnswer $answer): self
    {
        $this->knows[$reference] = $answer;

        return $this;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function send(SmsMessage $message): SmsAnswer
    {
        $this->handed[] = $message;
        $this->levels[] = DB::transactionLevel();
        $answer = count($this->answers) > 1 ? array_shift($this->answers) : ($this->answers[0] ?? SmsAnswer::accepted('T-'.count($this->handed)));

        return $answer instanceof Closure ? $answer($message) : $answer;
    }

    public function ask(string $ourReference): ?SmsAnswer
    {
        $this->asked[] = $ourReference;
        $this->levels[] = DB::transactionLevel();

        return $this->knows[$ourReference] ?? null;
    }

    /** @return list<string> the numbers, in order */
    public function numbers(): array
    {
        return array_map(fn (SmsMessage $message): string => $message->to, $this->handed);
    }
}
