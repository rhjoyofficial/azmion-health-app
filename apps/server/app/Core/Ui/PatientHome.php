<?php

declare(strict_types=1);

namespace App\Core\Ui;

use App\Core\Desk\CarefulRead;
use Closure;
use Illuminate\Contracts\Container\Container;

/** Gathers the home page of a patient from the modules (PA-15, WP-26). A part that fails or takes too long says so, and the page stands. */
final class PatientHome
{
    /** What waits, from what costs money to what has time. A line of a key that is not here stands last. */
    private const array ORDER = ['dues', 'referrals', 'follow_up', 'notice', 'profile'];

    /** @var array<string, list<Closure(): mixed>>|null */
    private ?array $parts = null;

    public function __construct(private readonly Container $app) {}

    /** The help in danger for this person, or the page of the website that helps everybody. Nothing may take this away. */
    public function emergencyUrl(?HomeAsk $ask): string
    {
        foreach ($this->of(HomePart::EMERGENCY, $ask) as $part) {
            $url = rescue($part);
            if (is_string($url)) {
                return $url;
            }
        }

        return route('site.emergency', ['locale' => app()->getLocale()], false);
    }

    /**
     * @param  HomePart::NEXT|HomePart::DOCTOR  $name
     * @return array{isRead: bool, data: mixed}
     */
    public function one(string $name, ?HomeAsk $ask): array
    {
        foreach ($this->of($name, $ask) as $part) {
            [$isRead, $data] = CarefulRead::of($part);
            if (! $isRead || $data !== null) {
                return ['isRead' => $isRead, 'data' => $data];
            }
        }

        return ['isRead' => true, 'data' => null];
    }

    /** @return array{isRead: bool, data: list<array<string, mixed>>} */
    public function waits(?HomeAsk $ask): array
    {
        $isAllRead = true;
        $lines = [];
        foreach ($this->of(HomePart::WAITS, $ask) as $part) {
            [$isRead, $some] = CarefulRead::of($part);
            $isAllRead = $isAllRead && $isRead;
            /** @var list<HomeLine>|null $some */
            $lines = [...$lines, ...($some ?? [])];
        }
        $place = array_flip(self::ORDER);
        // usort keeps the order of two lines that are equal.
        usort($lines, static fn (HomeLine $a, HomeLine $b): int => ($place[$a->key] ?? 99) <=> ($place[$b->key] ?? 99));

        return ['isRead' => $isAllRead, 'data' => array_map(static fn (HomeLine $line): array => $line->toArray(), $lines)];
    }

    /** @return array{isRead: bool, data: object} */
    public function ways(?HomeAsk $ask): array
    {
        $isAllRead = true;
        $ways = [];
        foreach ($this->of(HomePart::WAYS, $ask) as $part) {
            $some = rescue($part, false);
            $isAllRead = $isAllRead && is_array($some);
            $ways = [...$ways, ...(is_array($some) ? $some : [])];
        }

        return ['isRead' => $isAllRead, 'data' => (object) $ways];
    }

    /** @return list<Closure(): mixed> nobody without a person of their own has a part */
    private function of(string $name, ?HomeAsk $ask): array
    {
        if ($ask === null) {
            return [];
        }
        if ($this->parts === null) {
            $this->parts = [];
            /** @var iterable<HomePart> $modules */
            $modules = $this->app->tagged(HomePart::TAG);
            foreach ($modules as $module) {
                foreach ($module->for($ask) as $key => $part) {
                    $this->parts[$key][] = $part;
                }
            }
        }

        return $this->parts[$name] ?? [];
    }
}
