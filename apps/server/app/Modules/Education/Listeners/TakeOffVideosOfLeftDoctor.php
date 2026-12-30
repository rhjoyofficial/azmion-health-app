<?php

declare(strict_types=1);

namespace App\Modules\Education\Listeners;

use App\Core\Queues\QueueName;
use App\Modules\Doctors\Events\DoctorStatusChanged;
use App\Modules\Education\Support\LeftDoctorVideos;
use Illuminate\Contracts\Queue\ShouldQueue;

/** On the queue, so the audit trail names the server and not whoever ended the work with the doctor. CleanVideoFilesJob finds what is missed. */
final class TakeOffVideosOfLeftDoctor implements ShouldQueue
{
    public function __construct(private readonly LeftDoctorVideos $videos) {}

    public function viaQueue(): string
    {
        return QueueName::Media->value;
    }

    public function shouldQueue(DoctorStatusChanged $event): bool
    {
        return $event->to === 'left';
    }

    public function handle(DoctorStatusChanged $event): void
    {
        if ($event->to !== 'left') {
            return;
        }
        foreach (LeftDoctorVideos::query()->where('doctor_id', $event->doctorId)->orderBy('id')->pluck('id') as $id) {
            $this->videos->takeOff((string) $id);
        }
    }
}
