<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Http\Controllers;

use App\Modules\Accounts\Support\PersonNames;
use App\Modules\DoctorPortal\Actions\Chats\ReadOwnChat;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Prescriptions\Http\Support\PatientPage;
use App\Modules\Prescriptions\Http\Support\SignedInUser;
use Illuminate\Http\Request;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The answer of a doctor, for the side of the person (PA-77). */
final class OwnChatController
{
    public function __invoke(Request $request, string $chat, ReadOwnChat $read, PersonNames $names): Response
    {
        $request->validate(['before' => ['bail', 'nullable', 'string', 'uuid']]);
        [$shown, $personId, $basis] = $read->handle(SignedInUser::of($request), $chat, $request->filled('before') ? $request->string('before')->toString() : null);

        $name = $names->ofPerson($personId) ?? throw new NotFoundHttpException;

        return AuthPages::render('patient/doctor-chats/show', [
            'barName' => PatientPage::barName($basis, $name),
            'person' => ['name' => $name],
            'chat' => $shown,
            'bookUrl' => "/app/people/{$personId}/book",
            'helperUrl' => "/app/helper?person={$personId}",
        ]);
    }
}
