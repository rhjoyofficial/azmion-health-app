<?php

declare(strict_types=1);

namespace App\Modules\Foundation\SignIn;

use App\Core\Time\Clock;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * What a guest wanted before the sign-in stood in the way: "Book" on the public page of a doctor (WALK-W12A, finding 3). The session
 * keeps the id of that doctor, never an address: the way back is built here, from one route of our own. So no link and no form
 * can send a person anywhere else with it.
 *
 * Once, for thirty minutes, and only on the patient website. The newest wish counts: whoever asks for another page afterwards
 * wants that one. A sign-out empties the session and the wish with it.
 */
final class KeptWish
{
    private const string ROUTE = 'app.book.doctor';

    private const string KEY = 'sign_in.wished_doctor';

    private const int MINUTES = 30;

    /**
     * For redirectGuestsTo(): notes the wish, then sends the guest to the sign-in page as before.
     *
     * @param  Closure(Request): string  $signInPage
     * @return Closure(Request): string
     */
    public static function before(Closure $signInPage): Closure
    {
        return function (Request $request) use ($signInPage): string {
            self::note($request);

            return $signInPage($request);
        };
    }

    public static function note(Request $request): void
    {
        if (! $request->hasSession() || ! $request->isMethod('GET')) {
            return;
        }

        $doctorId = $request->routeIs(self::ROUTE) ? $request->route('doctor') : null;
        if (is_string($doctorId) && Str::isUuid($doctorId)) {
            $request->session()->put(self::KEY, ['doctor' => strtolower($doctorId), 'until' => self::now() + self::MINUTES * 60]);
        } else {
            $request->session()->forget(self::KEY);
        }
    }

    /** Where the finished sign-in goes on, or null: home. Takes the wish away. */
    public static function take(Request $request, Surface $surface): ?string
    {
        $wish = $request->session()->pull(self::KEY);
        if ($surface !== Surface::PatientWeb || ! is_array($wish) || ! Str::isUuid($wish['doctor'] ?? null) || self::now() >= ($wish['until'] ?? 0)) {
            return null;
        }

        // The path of ROUTE, written out: no code of the app asks the URL generator, which reads the host of the request.
        return "/app/book/{$wish['doctor']}";
    }

    private static function now(): int
    {
        return app(Clock::class)->now()->getTimestamp();
    }
}
