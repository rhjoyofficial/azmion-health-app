<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Support;

use App\Modules\DoctorPortal\Models\DoctorChat;
use Carbon\CarbonImmutable;

/** One report after a consult as plain values, for the module that sends and answers it (plan-WP-17 decision 39). */
final readonly class ReportChat
{
    public function __construct(
        public string $id,
        public string $personId,
        public string $consultId,
        public string $doctorId,
        public CarbonImmutable $sentAt,
        public CarbonImmutable $dueAt,
        public ?CarbonImmutable $answeredAt,
    ) {}

    public static function of(DoctorChat $chat): self
    {
        return new self($chat->id, $chat->person_id, (string) $chat->consult_id, (string) $chat->assigned_doctor_id, $chat->created_at, $chat->sla_due_at, $chat->answered_at);
    }
}
