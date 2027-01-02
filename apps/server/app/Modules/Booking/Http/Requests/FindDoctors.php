<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Requests;

use App\Core\Directory\DoctorFilters;
use App\Core\Time\DhakaTime;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use InvalidArgumentException;
use Normalizer;

/**
 * What the list of doctors is asked. The word somebody looks for and the field of medicine say what a person suffers from, and
 * the address names that person: so both come in a header, percent-encoded, and stand in no address, no session and no log. The
 * cursor of the directory holds a name and an id: it goes out encrypted.
 *
 * What cannot be read counts as not asked: this is a list to look through, not a form to fill in.
 */
final readonly class FindDoctors
{
    private function __construct(public DoctorFilters $filters, public ?string $day, public ?string $cursor) {}

    /** @param  string|null  $field  the field of medicine when the page names none */
    public static function from(Request $request, ?string $field = null): self
    {
        $day = self::day($request->query('day'));

        return new self(
            new DoctorFilters(q: self::word($request), speciality: self::field($request) ?? $field, availableFrom: $day === null ? null : DhakaTime::dayStart($day)),
            $day,
            self::cursor($request->query('cursor')),
        );
    }

    /** The address of the next page: the cursor, and the day when one is asked. The page sends its headers again. */
    public function next(string $list, string $cursor): string
    {
        return $list.'?'.http_build_query(['cursor' => $cursor, ...($this->day === null ? [] : ['day' => $this->day])], encoding_type: PHP_QUERY_RFC3986);
    }

    public static function seal(string $cursor): string
    {
        return Crypt::encryptString($cursor);
    }

    private static function word(Request $request): ?string
    {
        $word = self::header($request, 'X-Dorodi-Search');

        return $word !== null && preg_match('/\A[^\x00-\x1F\x7F]{1,60}\z/u', $word) === 1 ? $word : null;
    }

    private static function field(Request $request): ?string
    {
        return preg_match('/\Aspeciality=([a-z0-9-]{1,80})\z/', self::header($request, 'X-Dorodi-Filter') ?? '', $found) === 1 ? $found[1] : null;
    }

    private static function header(Request $request, string $name): ?string
    {
        $text = rawurldecode((string) $request->header($name));
        $text = mb_check_encoding($text, 'UTF-8') ? trim(Normalizer::normalize($text, Normalizer::FORM_C) ?: $text) : '';

        return $text === '' ? null : $text;
    }

    private static function day(mixed $day): ?string
    {
        try {
            return is_string($day) && DhakaTime::dayStart($day)->isValid() ? $day : null;
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private static function cursor(mixed $sealed): ?string
    {
        try {
            return is_string($sealed) && $sealed !== '' ? Crypt::decryptString($sealed) : null;
        } catch (DecryptException) {
            return null;
        }
    }
}
