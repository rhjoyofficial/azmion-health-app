<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Http\Controllers\Web;

use App\Modules\Prescriptions\Actions\Patient\AnswerPrivateNote;
use App\Modules\Prescriptions\Actions\Patient\ChangeReminder;
use App\Modules\Prescriptions\Actions\Patient\SayFirstDay;
use App\Modules\Prescriptions\Http\Requests\FirstDayRequest;
use App\Modules\Prescriptions\Http\Requests\ReminderRequest;
use App\Modules\Prescriptions\Http\Support\SignedInUser;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * What the patient's side does with a prescription (plan-WP-17 decisions 17 and 37): the first day, the bell, and the two answers to a note
 * about a private medicine. Who may do it is asked in each Action; the page loads itself again after a yes.
 */
final readonly class OwnMedicineController
{
    public function start(FirstDayRequest $request, SayFirstDay $say, string $prescription): Response
    {
        $say->handle(SignedInUser::of($request), $prescription, $request->day());

        return response()->noContent();
    }

    public function reminder(ReminderRequest $request, ChangeReminder $change, string $reminder): Response
    {
        $change->handle(SignedInUser::of($request), $reminder, $request->boolean('isOn'), $request->times());

        return response()->noContent();
    }

    public function read(Request $request, AnswerPrivateNote $answer, string $conflict): Response
    {
        $answer->read(SignedInUser::of($request), $conflict);

        return response()->noContent();
    }

    public function show(Request $request, AnswerPrivateNote $answer, string $conflict): Response
    {
        $answer->show(SignedInUser::of($request), $conflict);

        return response()->noContent();
    }
}
