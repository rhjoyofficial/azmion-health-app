<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Accounts\Models\Person;
use Illuminate\Http\Request;

/**
 * How far a health worker has come with one number: looked up, code sent, code proved (plan-WP-24 decisions 21 and 22). It lives in the
 * session of the login on the server, which is encrypted at rest, so the number stands in no address, no log and no page. One number at a
 * time; it is forgotten after `sessions.step_up_minutes`, a proved code after `otp.valid_minutes`, and with the login.
 */
final readonly class HelpSteps
{
    public const string LOOK = 'look';

    public const string FOUND = 'found';

    public const string CODE = 'code';

    public const string PICK = 'pick';

    private const string KEY = 'booking.help';

    public function __construct(private SettingsService $settings, private Clock $clock) {}

    /** @param  Person|null  $found  whom the look-up found; the name is kept as its first letters alone */
    public function lookedUp(Request $request, string $phone, ?Person $found): void
    {
        $this->put($request, [
            'phone' => $phone,
            'step' => $found === null ? self::LOOK : self::FOUND,
            'match' => $found !== null,
            'initials' => $found === null ? null : self::initials((string) $found->display_name),
            'locale' => $found === null ? 'bn' : (string) $found->getAttribute('preferred_language'),
            'code_id' => null,
        ], $this->settings->int('sessions.step_up_minutes'));
    }

    public function codeSent(Request $request): void
    {
        $this->put($request, ['step' => self::CODE, 'code_id' => null] + $this->state($request), $this->settings->int('sessions.step_up_minutes'));
    }

    public function proved(Request $request, string $codeId): void
    {
        $this->put($request, ['step' => self::PICK, 'code_id' => $codeId] + $this->state($request), $this->settings->int('otp.valid_minutes'));
    }

    public function forget(Request $request): void
    {
        $request->session()->forget(self::KEY);
    }

    /** @return array{phone: string, step: string, match: bool, initials: string|null, locale: string, code_id: string|null}|array{} empty: nothing was looked up, or too long ago */
    public function state(Request $request): array
    {
        $kept = $request->session()->get(self::KEY);
        if (! is_array($kept) || ($kept['staff'] ?? null) !== $request->user()?->getAuthIdentifier() || ! is_int($kept['ends_at'] ?? null)
            || $kept['ends_at'] <= $this->clock->now()->getTimestamp() || ! is_string($kept['phone'] ?? null) || ! is_string($kept['step'] ?? null)) {
            return [];
        }

        return [
            'phone' => $kept['phone'], 'step' => $kept['step'], 'match' => ($kept['match'] ?? null) === true,
            'initials' => is_string($kept['initials'] ?? null) ? $kept['initials'] : null,
            'locale' => ($kept['locale'] ?? null) === 'en' ? 'en' : 'bn',
            'code_id' => is_string($kept['code_id'] ?? null) ? $kept['code_id'] : null,
        ];
    }

    /** @param  array<string, mixed>  $state */
    private function put(Request $request, array $state, int $minutes): void
    {
        $request->session()->put(self::KEY, ['staff' => $request->user()?->getAuthIdentifier(), 'ends_at' => $this->clock->now()->addMinutes($minutes)->getTimestamp()] + $state);
    }

    /** "Rahima Begum" is "R. B." */
    private static function initials(string $name): string
    {
        $words = preg_split('/[\s.]+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return implode(' ', array_map(static fn (string $word): string => mb_strtoupper((string) grapheme_substr($word, 0, 1)).'.', $words));
    }
}
