<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Accounts\Support\HelpedPerson;
use App\Modules\Booking\Support\EndedHelp;
use Illuminate\Http\Request;

/**
 * How far a health worker has come with one number: looked up, code sent, code proved (plan-WP-24 decisions 21, 22 and 27). It lives in the
 * session of the login on the server, which is encrypted at rest, so the number stands in no address, no log and no page. One number at a
 * time; it is forgotten after `sessions.step_up_minutes`, a proved code after `otp.valid_minutes`, and with the login.
 */
final readonly class HelpSteps
{
    public const string LOOK = 'look';

    public const string FOUND = 'found';

    public const string CODE = 'code';

    public const string PICK = 'pick';

    /** Somebody was typed in; the patient reads the texts, ticks and reads the code out (decision 27). */
    public const string AGREE = 'agree';

    /** The code was right and the number has an account: who is the person to its holder? */
    public const string FAMILY = 'family';

    private const string KEY = 'booking.help';

    public function __construct(private SettingsService $settings, private Clock $clock) {}

    /** @param  HelpedPerson|null  $found  whom the look-up found; the name is kept as its first letters alone */
    public function lookedUp(Request $request, string $phone, ?HelpedPerson $found): void
    {
        $this->put($request, [
            'phone' => $phone,
            'step' => $found === null ? self::LOOK : self::FOUND,
            'match' => $found !== null,
            'initials' => $found === null ? null : EndedHelp::initials($found->name),
            'locale' => $found === null ? 'bn' : $found->language,
            'code_id' => null,
            'person' => [],
            'consent' => null,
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

    /** @param  array<string, string|null>  $person  column of `persons` => what the worker typed; a code is on its way */
    public function typed(Request $request, array $person): void
    {
        $this->put($request, ['step' => self::AGREE, 'person' => $person, 'locale' => $person['preferred_language'] ?? 'bn', 'code_id' => null, 'consent' => null] + $this->state($request),
            $this->settings->int('sessions.step_up_minutes'));
    }

    /** @param  array{ticks: array<string, bool>, versions: array<string, int>, shown: string}  $consent  what the patient ticked before the code was right */
    public function agreed(Request $request, string $codeId, array $consent): void
    {
        $this->put($request, ['step' => self::FAMILY, 'code_id' => $codeId, 'consent' => $consent] + $this->state($request), $this->settings->int('otp.valid_minutes'));
    }

    public function forget(Request $request): void
    {
        $request->session()->forget(self::KEY);
    }

    /** @return array{phone: string, step: string, match: bool, initials: string|null, locale: string, code_id: string|null, person: array<string, string|null>, consent: array{ticks: array<string, bool>, versions: array<string, int>, shown: string}|null}|array{} empty: nothing was looked up, or too long ago */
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
            'person' => self::person($kept['person'] ?? null),
            'consent' => self::consent($kept['consent'] ?? null),
        ];
    }

    /** @return array<string, string|null> what typed() kept */
    private static function person(mixed $kept): array
    {
        $person = [];
        foreach (is_array($kept) ? $kept : [] as $column => $value) {
            $person[(string) $column] = is_string($value) ? $value : null;
        }

        return $person;
    }

    /** @return array{ticks: array<string, bool>, versions: array<string, int>, shown: string}|null what agreed() kept */
    private static function consent(mixed $kept): ?array
    {
        if (! is_array($kept) || ! is_array($kept['ticks'] ?? null) || ! is_array($kept['versions'] ?? null) || ! is_string($kept['shown'] ?? null)) {
            return null;
        }
        $ticks = [];
        foreach ($kept['ticks'] as $key => $isTicked) {
            $ticks[(string) $key] = $isTicked === true;
        }
        $versions = [];
        foreach ($kept['versions'] as $key => $version) {
            $versions[(string) $key] = is_int($version) ? $version : 0;
        }

        return ['ticks' => $ticks, 'versions' => $versions, 'shown' => $kept['shown']];
    }

    /** @param  array<string, mixed>  $state */
    private function put(Request $request, array $state, int $minutes): void
    {
        $request->session()->put(self::KEY, ['staff' => $request->user()?->getAuthIdentifier(), 'ends_at' => $this->clock->now()->addMinutes($minutes)->getTimestamp()] + $state);
    }
}
