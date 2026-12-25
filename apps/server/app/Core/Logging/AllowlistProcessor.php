<?php

declare(strict_types=1);

namespace App\Core\Logging;

use BackedEnum;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use Throwable;
use UnitEnum;

/**
 * Logs never hold secrets or health data (plan-WP-07 decision 40, spec/03 section 8.6, T04, T11). Runs on every
 * channel (AllowlistTap, config/logging.php), before the placeholder processor, so a `{phone}` placeholder of a
 * dropped key is never filled in.
 *
 * - Context and extra keep only ALLOWED keys, keys ending in one of ALLOWED_SUFFIXES, and `*_id` keys whose value is
 *   an id (a uuid or a small whole number). Every other key is dropped; its NAME is listed under `context_dropped` /
 *   `extra_dropped` so a reader knows something was there.
 * - The text of the message and of every kept value is masked: a run of 10 or more digits (Latin or Bangla) and a
 *   Bangladesh mobile number written with spaces or dashes keep their last 3 digits; a Sanctum token `<id>|<secret>`
 *   and a bearer header become `[token]`.
 * - An exception becomes its class, masked message, file and line, the previous exception and the frames WITHOUT
 *   their arguments (an argument can be a PIN). Of a database error the values are left out, here and in the message
 *   of the record (DatabaseErrorText). Any other object becomes `[object Class]`.
 * Running it twice gives the same record (a stack channel runs each channel's processors).
 */
final class AllowlistProcessor implements ProcessorInterface
{
    /** Request id, route, actor, role, status, timing, event names and counts (decision 40), plus the framework's own. */
    public const array ALLOWED = [
        'request_id', 'route', 'route_name', 'method', 'status', 'status_code', 'duration_ms', 'actor_role', 'role',
        'active_role', 'userId', 'event', 'check', 'reason', 'count', 'days', 'rows', 'problems', 'template_key',
        'template_version', 'locale', 'channel', 'job', 'queue', 'attempt', 'limiter', 'retry_after_seconds',
        'body_length', 'error', 'error_code', 'problem_code', 'exception', 'context_dropped', 'extra_dropped',
    ];

    /** Counts and timings by name. */
    public const array ALLOWED_SUFFIXES = ['_count', '_ms'];

    private const int MAX_FRAMES = 30;

    private const int MAX_DEPTH = 5;

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            message: self::mask(DatabaseErrorText::clean($record->message, self::thrown($record->context))),
            context: $this->filter($record->context, 'context_dropped'),
            extra: $this->filter($record->extra, 'extra_dropped'),
        );
    }

    /** @param  array<array-key, mixed>  $context */
    private static function thrown(array $context): ?Throwable
    {
        $thrown = $context['exception'] ?? null;

        return $thrown instanceof Throwable ? $thrown : null;
    }

    /** Mask digit runs, phone numbers and tokens in a text. */
    public static function mask(string $text): string
    {
        // Sanctum personal access tokens and bearer headers.
        $text = (string) preg_replace('/\bBearer\s+\S+/i', 'Bearer [token]', $text);
        $text = (string) preg_replace('/[0-9A-Za-z-]+\|[A-Za-z0-9_]{20,}/', '[token]', $text);
        // A run of 10 or more digits (phone numbers, long ids), Latin or Bangla.
        $text = (string) preg_replace_callback('/\p{Nd}{10,}/u', fn (array $m): string => self::keepLastThree($m[0]), $text);

        // A Bangladesh mobile number written with spaces or dashes (01712 345678, +880 1712-345678).
        return (string) preg_replace_callback(
            '/(?<![0-9])(?:\+?880[\s-]?)?0?1[3-9][0-9]{2}[\s-]?[0-9]{3}[\s-]?[0-9]{3}(?![0-9])/',
            fn (array $m): string => self::keepLastThree($m[0]),
            $text,
        );
    }

    /**
     * @param  array<array-key, mixed>  $fields
     * @return array<array-key, mixed>
     */
    private function filter(array $fields, string $droppedKey): array
    {
        $kept = [];
        $dropped = [];
        foreach ($fields as $key => $value) {
            $name = (string) $key;
            if (self::isAllowed($name)) {
                $kept[$key] = $name === 'exception' ? self::exception($value) : self::clean($value, 0);
            } elseif (str_ends_with($name, '_id')) {
                $kept[$key] = self::isId($value) ? $value : '[not an id]';
            } else {
                $dropped[] = $name;
            }
        }

        if ($dropped !== []) {
            $already = isset($kept[$droppedKey]) && is_array($kept[$droppedKey]) ? $kept[$droppedKey] : [];
            $all = array_values(array_unique([...array_map('strval', $already), ...$dropped]));
            sort($all);
            $kept[$droppedKey] = $all;
        }

        return $kept;
    }

    private static function isAllowed(string $name): bool
    {
        if (in_array($name, self::ALLOWED, true)) {
            return true;
        }
        foreach (self::ALLOWED_SUFFIXES as $suffix) {
            if (str_ends_with($name, $suffix)) {
                return true;
            }
        }

        return false;
    }

    private static function isId(mixed $value): bool
    {
        if (is_int($value)) {
            return $value >= 0 && $value < 1_000_000_000;
        }

        return is_string($value)
            && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $value) === 1;
    }

    private static function clean(mixed $value, int $depth): mixed
    {
        return match (true) {
            is_string($value) => self::mask($value),
            $value === null, is_bool($value), is_int($value), is_float($value) => $value,
            is_array($value) => $depth >= self::MAX_DEPTH
                ? '[array]'
                : array_map(fn (mixed $v): mixed => self::clean($v, $depth + 1), $value),
            $value instanceof BackedEnum => self::clean($value->value, $depth),
            $value instanceof UnitEnum => $value->name,
            $value instanceof Throwable => self::exception($value),
            is_object($value) => '[object '.$value::class.']',
            default => '[value]',
        };
    }

    /** @return array<string, mixed>|string|null */
    private static function exception(mixed $value, int $depth = 0): array|string|null
    {
        if (! $value instanceof Throwable) {
            // Already turned into an array by an earlier run, or a plain value under the key: clean it as a value.
            /** @var array<string, mixed>|string|null */
            return self::clean($value, 0);
        }

        $frames = [];
        foreach (array_slice($value->getTrace(), 0, self::MAX_FRAMES) as $frame) {
            $where = isset($frame['file']) ? $frame['file'].':'.($frame['line'] ?? 0) : '[internal]';
            $call = ($frame['class'] ?? '').($frame['type'] ?? '').$frame['function'].'()';
            $frames[] = "{$where} {$call}";
        }

        $previous = $value->getPrevious();

        return [
            'class' => $value::class,
            'message' => self::mask(DatabaseErrorText::clean($value->getMessage(), $value)),
            'code' => is_int($value->getCode()) ? $value->getCode() : 0,
            'file' => $value->getFile().':'.$value->getLine(),
            'trace' => $frames,
            'previous' => $previous !== null && $depth < 3 ? self::exception($previous, $depth + 1) : null,
        ];
    }

    private static function keepLastThree(string $match): string
    {
        $digits = preg_match_all('/\p{Nd}/u', $match);
        $toHide = max(0, (int) $digits - 3);

        return (string) preg_replace_callback('/\p{Nd}/u', function (array $m) use (&$toHide): string {
            if ($toHide > 0) {
                $toHide--;

                return '*';
            }

            return $m[0];
        }, $match);
    }
}
