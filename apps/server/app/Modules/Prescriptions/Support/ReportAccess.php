<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Calls\Support\ConsultState;
use App\Modules\Calls\Support\ConsultStates;
use App\Modules\DoctorPortal\Support\ReportChat;
use App\Modules\DoctorPortal\Support\ReportChats;
use App\Modules\Doctors\Support\ApprovedDoctor;
use Carbon\CarbonImmutable;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Who has to do with a report after a consult (plan-WP-17 decision 39): the person or a manager of the family, never when the consult is
 * hidden from them, and the doctor it was sent to. Everybody else gets a 404, as for an id that never was.
 */
final readonly class ReportAccess
{
    public function __construct(private PersonGuard $guard, private BookingAccess $bookings, private ConsultStates $consults, private ReportChats $chats, private RxAccess $doctors, private Clock $clock) {}

    /** @return array{0: ConsultState, 1: PersonBasis} */
    public function consult(User $viewer, string $consultId): array
    {
        $consult = $this->consults->find(strtolower($consultId));
        $basis = $consult === null ? null : $this->basis($viewer, $consult->personId, $consult->id);

        return $consult === null || $basis === null ? throw new NotFoundHttpException : [$consult, $basis];
    }

    /** @return array{0: ReportChat, 1: PersonBasis} */
    public function forSide(User $viewer, string $chatId): array
    {
        $chat = $this->chats->find($chatId);
        $basis = $chat === null ? null : $this->basis($viewer, $chat->personId, $chat->consultId);

        return $chat === null || $basis === null ? throw new NotFoundHttpException : [$chat, $basis];
    }

    /** While it waits for the answer, and afterwards as long as the doctor may read this patient. */
    public function forDoctor(User $doctor, string $chatId): ReportChat
    {
        $doctorId = ApprovedDoctor::idOf($doctor);
        $chat = $doctorId === null ? null : $this->chats->find($chatId);
        if ($chat === null || $chat->doctorId !== $doctorId || ($chat->answeredAt !== null && ! $this->doctors->isInsideWindow($this->consults->get($chat->consultId)))) {
            throw new NotFoundHttpException;
        }

        return $chat;
    }

    /** The free days of the consult: closed, with a doctor, and its window not over yet. */
    public function isOpen(ConsultState $consult): bool
    {
        return $consult->status === 'closed' && $consult->doctorId !== null && $consult->followupUntil?->isAfter($this->clock->now()) === true;
    }

    /** The papers are open to the doctor until the later of the two: the window ends, or the answer is due. */
    public static function papersUntil(ConsultState $consult, CarbonImmutable $dueAt): CarbonImmutable
    {
        return $consult->followupUntil?->isAfter($dueAt) === true ? $consult->followupUntil : $dueAt;
    }

    /** Null: not the own side, or the consult is hidden from this reader. */
    public function basis(User $viewer, string $personId, string $consultId): ?PersonBasis
    {
        $basis = $this->guard->basisOf($viewer, $personId, Scope::Prescriptions);

        return $basis !== null && PatientPapers::isOwnSide($basis) && ! $this->bookings->isConsultHiddenFrom($viewer, $personId, $consultId) ? $basis : null;
    }
}
