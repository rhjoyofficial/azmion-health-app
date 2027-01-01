<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Admin;

use App\Core\Http\PublicUrl;
use App\Modules\Booking\Actions\Assist\AskForYes;
use App\Modules\Booking\Actions\Intake\ReadIntake;
use App\Modules\Booking\Actions\Intake\SaveIntake;
use App\Modules\Booking\Http\Middleware\InOpenSession;
use App\Modules\Booking\Http\Requests\IntakeRequest;
use App\Modules\Booking\Http\Support\HelpPages;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Booking\Support\HelpSessions;
use App\Modules\Booking\Support\OpenHelp;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Foundation\Http\Requests\CodeRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Response;

/** One booking of the patient beside a health worker: the form, the yes by a code, and what it costs (plan-WP-24 decisions 24 to 26, AD-65). */
final readonly class BesideBookingController
{
    public function show(Request $request, string $session, string $booking, HelpSessions $sessions, HelpPages $pages): Response
    {
        $help = InOpenSession::help($request);

        return AuthPages::render('admin/hw/booking', [
            ...$pages->booking($help, $sessions->booking($help, $booking)), 'problem' => AuthPages::problem($request), 'codeMinutes' => AuthPages::codeValidMinutes(),
        ]);
    }

    /** Written once, as the patient says it, and not read back: what stands there may come from the phone of the patient. */
    public function intake(IntakeRequest $request, string $session, string $booking, HelpSessions $sessions, ReadIntake $read, SaveIntake $save): RedirectResponse
    {
        $help = InOpenSession::help($request);
        $row = $sessions->booking($help, $booking);
        if ($read->handle($row)['version'] !== null) {
            throw new BookingProblem('form_is_written', field: 'form');
        }
        $save->handle($help->login, $help->personId(), $row->id, $request->answers(), null);

        return self::to($help, "bookings/{$row->id}");
    }

    public function sendCode(Request $request, string $session, string $booking, HelpSessions $sessions, AskForYes $ask): RedirectResponse
    {
        $help = InOpenSession::help($request);
        $row = $sessions->booking($help, $booking);
        $request->validate(['version' => ['bail', 'required', 'integer', 'min:1'], 'shown_locale' => ['bail', 'required', 'string', Rule::in(['bn', 'en'])]]);
        $ask->send($help, $row, $request->integer('version'), $request->string('shown_locale')->toString());

        return self::to($help, "bookings/{$row->id}");
    }

    public function consent(CodeRequest $request, string $session, string $booking, HelpSessions $sessions, AskForYes $ask): RedirectResponse
    {
        $help = InOpenSession::help($request);
        $row = $sessions->booking($help, $booking);
        $ask->answer($help, $row, (string) $request->validated('code'));

        return self::to($help, "bookings/{$row->id}");
    }

    private static function to(OpenHelp $help, string $path): RedirectResponse
    {
        return redirect(PublicUrl::to($help->at($path)), 303);
    }
}
