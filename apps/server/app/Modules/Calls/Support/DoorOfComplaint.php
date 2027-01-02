<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Core\Auth\Contracts\AdminSurfacePrompts;
use App\Models\User;
use App\Modules\Calls\Contracts\RecordingOfComplaint;
use App\Modules\Calls\Enums\CaseKind;
use App\Modules\Calls\Enums\CopyKind;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Models\Recording;

final class DoorOfComplaint implements RecordingOfComplaint
{
    public function __construct(private readonly MayWatch $may, private readonly AdminSurfacePrompts $prompts) {}

    public function doorFor(User $staff, string $complaintId, ?string $consultId, ?string $bookingId, CaseKind $kind = CaseKind::Complaint): ?array
    {
        $consultId ??= $bookingId === null ? null : Consult::query()->where('booking_id', $bookingId)->value('id');
        $recording = $consultId === null ? null : Recording::query()->where('consult_id', $consultId)->first();
        $copy = $recording === null || ! $staff->can(CallPermissions::WATCH) ? null : $this->may->copyForCase($staff, $recording, $kind, $complaintId);
        if ($recording === null || $copy === null) {
            return null;
        }
        // A supervisor is a doctor and works on the console.
        $base = ($staff->account_kind === 'doctor' ? '/console' : '/admin')."/recordings/{$recording->id}";

        return ['open' => "{$base}/open", 'close' => "{$base}/close", 'hasPicture' => $copy === CopyKind::Full && $recording->mode === 'audio_video', 'stepUp' => $this->prompts->stepUpOf($staff)];
    }
}
