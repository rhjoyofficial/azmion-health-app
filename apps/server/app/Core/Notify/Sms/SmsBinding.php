<?php

declare(strict_types=1);

namespace App\Core\Notify\Sms;

use App\Core\Sample\SampleMode;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use RuntimeException;
use Throwable;

/**
 * Which SMS service the app gets (plan-WP-07 decision 8, plan-WP-15 decision 4, K6), decided at every resolve so a change of
 * sample mode applies with no restart:
 * - `SMS_GATEWAY` names a company of `config/sms.php`: that one, everywhere;
 * - `practice`: the practice service, only in local and testing with sample mode on; elsewhere the app does not start with it;
 * - `off`: on a developer PC with sample mode on the messages are written down (`log_only`), everywhere else there is no
 *   service: a code request answers 503 `sms_unavailable`, and a message ends as `no_service`.
 *
 * Wired by a provider: `SmsBinding::register($this->app);` (it overrides Core's fail-closed default).
 */
final class SmsBinding
{
    private const array PRACTICE_ENVIRONMENTS = ['local', 'testing'];

    public function __construct(
        private readonly Application $app,
        private readonly Repository $config,
    ) {}

    public static function register(Application $app): void
    {
        $app->make(self::class)->refuseWrongName();
        $app->bind(SmsGateway::class, fn (Application $app): SmsGateway => $app->make(self::class)->gateway());
        $app->bind(SmsSender::class, fn (Application $app): SmsSender => $app->make(self::class)->oldSender());
    }

    public function gateway(): SmsGateway
    {
        $name = $this->chosen();

        return match (true) {
            $name === NoSmsGateway::NAME && $this->mayPractise() => $this->app->make(LogOnlySmsGateway::class),
            $name === NoSmsGateway::NAME, $name === PracticeSmsGateway::NAME && ! $this->mayPractise() => new NoSmsGateway,
            default => $this->named($name) ?? new NoSmsGateway,
        };
    }

    /** The service of this name, also one we do not use for new messages any more; null = we do not know it (any more). */
    public function named(string $name): ?SmsGateway
    {
        $class = [LogOnlySmsGateway::NAME => LogOnlySmsGateway::class, PracticeSmsGateway::NAME => PracticeSmsGateway::class][$name]
            ?? $this->services()[$name] ?? null;
        $gateway = $class === null ? null : $this->app->make($class);

        return $gateway instanceof SmsGateway ? $gateway : null;
    }

    /** May a message be written down instead of sent? Fail closed: an unreadable setting (not seeded yet, database down) is a no. */
    public function mayPractise(): bool
    {
        if (! in_array($this->app->environment(), self::PRACTICE_ENVIRONMENTS, true)) {
            return false;
        }

        try {
            return $this->app->make(SampleMode::class)->isOn();
        } catch (Throwable) {
            return false;
        }
    }

    /** A wrong name would be found by the first person who waits for a code. So it is found at the start. */
    private function refuseWrongName(): void
    {
        $name = $this->chosen();
        if ($name === PracticeSmsGateway::NAME && ! in_array($this->app->environment(), self::PRACTICE_ENVIRONMENTS, true)) {
            throw new RuntimeException('SMS_GATEWAY=practice sends nothing: it is allowed only in local and testing');
        }
        if (! in_array($name, [NoSmsGateway::NAME, PracticeSmsGateway::NAME, ...array_keys($this->services())], true)) {
            throw new RuntimeException('SMS_GATEWAY names a service that config/sms.php does not know');
        }
    }

    private function oldSender(): SmsSender
    {
        $logOnly = $this->app->make(LogOnlySmsSender::class);

        return new SampleSafeSmsSender($this->mayPractise() ? $logOnly : new UnavailableSmsSender, $logOnly);
    }

    private function chosen(): string
    {
        return (string) $this->config->get('sms.gateway', NoSmsGateway::NAME);
    }

    /** @return array<string, string> */
    private function services(): array
    {
        return (array) $this->config->get('sms.services', []);
    }
}
