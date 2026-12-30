<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Actions\Notes;

use App\Models\User;
use App\Modules\Calls\Support\ConsultStates;
use App\Modules\DoctorPortal\Support\NoteState;
use App\Modules\Prescriptions\Support\RxAccess;

/** The notes of an own consult, all versions. The opening is written into the access log before the answer leaves. */
final class ReadNotes
{
    public function __construct(private readonly RxAccess $access, private readonly ConsultStates $consults) {}

    public function handle(User $doctor, string $consultId): NoteState
    {
        $consult = $this->access->ownConsult($doctor, $consultId);
        $this->consults->wasRead($consult->id);

        return NoteState::now($consult);
    }
}
