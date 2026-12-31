<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Console;

use App\Models\User;
use App\Modules\Booking\Actions\Queue\AcceptOffer;
use App\Modules\Booking\Actions\Queue\DeclineOffer;
use App\Modules\Booking\Actions\Queue\FinishPatient;
use App\Modules\Booking\Actions\Queue\OfferByHand;
use App\Modules\Booking\Actions\Queue\ShowBoard;
use App\Modules\Booking\Actions\Queue\ShowDutyDesk;
use App\Modules\Booking\Actions\Queue\ShowLine;
use App\Modules\Booking\Actions\Queue\TakePatientBack;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** WP-12b group G, the duty desk: the own offer and patient of a duty doctor, and the whole line for the supervisor of the shift. */
final class DutyDeskController
{
    public function index(Request $request, ShowDutyDesk $desk): Response
    {
        return Inertia::render('console/duty/index', $desk->handle(self::doctor($request)));
    }

    public function accept(Request $request, string $entry, AcceptOffer $accept): RedirectResponse
    {
        $accept->handle(self::doctor($request), strtolower($entry));

        return redirect()->route('console.duty.index', status: 303);
    }

    public function decline(Request $request, string $entry, DeclineOffer $decline): RedirectResponse
    {
        $decline->handle(self::doctor($request), strtolower($entry));

        return redirect()->route('console.duty.index', status: 303);
    }

    /** Only on a machine of ours (routes/console-duty-practice.php). */
    public function finish(Request $request, string $entry, FinishPatient $finish): RedirectResponse
    {
        $finish->handle(self::doctor($request), strtolower($entry));

        return redirect()->route('console.duty.index', status: 303);
    }

    public function board(Request $request, ShowBoard $board): Response
    {
        return Inertia::render('console/duty/board', $board->handle(self::doctor($request), $request));
    }

    public function queue(Request $request, ShowLine $line): Response
    {
        return Inertia::render('console/duty/queue', $line->handle(self::doctor($request), $request));
    }

    public function offer(Request $request, string $entry, OfferByHand $offer): RedirectResponse
    {
        $input = $request->validate(['doctor_id' => ['bail', 'required', 'string', 'uuid'], 'reason' => self::REASON]);
        $offer->handle(self::doctor($request), strtolower($entry), strtolower($input['doctor_id']), $input['reason']);

        return redirect()->route('console.duty.queue', status: 303);
    }

    public function back(Request $request, string $entry, TakePatientBack $back): RedirectResponse
    {
        $back->intoTheLine(self::doctor($request), strtolower($entry), $request->validate(['reason' => self::REASON])['reason']);

        return redirect()->route('console.duty.queue', status: 303);
    }

    public function notTakenPlace(Request $request, string $entry, TakePatientBack $back): RedirectResponse
    {
        $back->notTakenPlace(self::doctor($request), strtolower($entry), $request->validate(['reason' => self::REASON])['reason']);

        return redirect()->route('console.duty.queue', status: 303);
    }

    /** What a supervisor writes for the audit: never a health word, and the page says so. */
    private const array REASON = ['bail', 'required', 'string', 'min:10', 'max:500'];

    private static function doctor(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : abort(401);
    }
}
