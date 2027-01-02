<?php

declare(strict_types=1);

namespace App\Core\Health\Checks;

use App\Core\Health\HealthCheck;
use App\Core\Health\TcpProbe;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Does the website answer: the web server in front, the app itself (/up) and a page that needs the database and the cache (/bn)? Asked by the watch, which is a
 * process of its own; not by the health page, which would ask itself.
 */
final class WebCheck implements HealthCheck
{
    public function name(): string
    {
        return 'web';
    }

    public function run(): void
    {
        $front = config()->string('health.watch.front');
        if ($front !== '') {
            [$host, $port] = explode(':', $front, 2);
            TcpProbe::open($host, (int) $port, (float) config()->integer('health.timeout_seconds'));
        }
        foreach (config()->array('health.watch.web') as $address) {
            $address = (string) $address;
            $page = (string) parse_url($address, PHP_URL_PATH);
            try {
                $answer = Http::timeout(config()->integer('health.watch.web_seconds'))->withoutRedirecting()->get($address);
            } catch (ConnectionException) {
                throw new RuntimeException("{$page} does not answer");
            }
            if ($answer->status() >= 400) {
                throw new RuntimeException("{$page} answers {$answer->status()}");
            }
        }
    }
}
