<?php

declare(strict_types=1);

namespace App\Modules\Payments\Gateway;

use App\Core\Sample\SampleMode;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Log;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Our store at SSLCommerz, and which of its two hosts may be used (plan-WP-13 decision 2). The test bank: outside the website and in
 * sample mode. The real one: on the website with sample mode off. Every other mix, and an account that is not whole, is none: money of
 * the test bank would buy real consults, or a test would take real money. Decided at every call.
 */
final class SslCommerzAccount
{
    public const string NO_STORE = 'no_store';

    public const string SAMPLE_ON_WEBSITE = 'sample_mode_on_the_website';

    public const string SAMPLE_OFF_ELSEWHERE = 'sample_mode_off_outside_the_website';

    /** The setting could not be read. */
    public const string SAMPLE_UNKNOWN = 'sample_mode_unknown';

    public function __construct(private readonly Application $app, private readonly Factory $http, private readonly Repository $cache) {}

    /** Null: shut. shutBecause() says why. */
    public function gateway(): ?SslCommerzGateway
    {
        return $this->shutBecause() !== null ? null : new SslCommerzGateway(
            $this->app->environment('production') ? SslCommerzHost::Live : SslCommerzHost::Sandbox,
            $this->word('store_id'), $this->word('store_password'), $this->http, $this->app->make(LoggerInterface::class),
        );
    }

    /** One of the words above, for the page of the office and the log; null: it may be used. */
    public function shutBecause(): ?string
    {
        if ($this->word('store_id') === '' || $this->word('store_password') === '') {
            return self::NO_STORE;
        }
        try {
            $isSample = $this->app->make(SampleMode::class)->isOn();
        } catch (Throwable) {
            return self::SAMPLE_UNKNOWN;
        }
        if ($this->app->environment('production')) {
            return $isSample ? self::SAMPLE_ON_WEBSITE : null;
        }

        return $isSample ? null : self::SAMPLE_OFF_ELSEWHERE;
    }

    /** This bank is the chosen one and cannot be used: said once a day for each reason, not at every page. */
    public function reportShut(): void
    {
        $why = $this->shutBecause();
        if ($why !== null && $this->cache->add("payments:sslcommerz-shut:{$why}", true, 86_400)) {
            Log::error('payments.gateway_shut', ['reason' => $why]);
        }
    }

    /** @param array<array-key, mixed> $body */
    public function hasSigned(array $body): bool
    {
        return SslCommerzSign::isRight($body, $this->word('store_password'));
    }

    private function word(string $name): string
    {
        $word = config("payments.sslcommerz.{$name}");

        return is_string($word) ? trim($word) : '';
    }
}
