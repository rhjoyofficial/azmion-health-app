<?php

declare(strict_types=1);

namespace App\Modules\Booking\Listeners;

use App\Core\Files\Events\FileScanned;
use App\Core\Files\Scan\ScanState;
use App\Modules\Booking\Events\VisitWordsChanged;
use App\Modules\Booking\Models\VoiceNote;

/** Before the scanner's yes nobody is told of a recording (VisitFacts::voice()); with its first yes the helper of the doctor may begin. */
final class VoiceNoteIsClean
{
    public function handle(FileScanned $event): void
    {
        if ($event->state !== ScanState::Clean || ! $event->isFirst) {
            return;
        }
        $booking = VoiceNote::query()->where('file_id', $event->fileId)->value('booking_id');
        if ($booking !== null) {
            VisitWordsChanged::dispatch((string) $booking);
        }
    }
}
