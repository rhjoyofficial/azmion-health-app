<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

/** Where an upload stands (upload_sessions_status_check, plan-WP-18 decision 9). */
enum UploadStatus: string
{
    case Received = 'received';
    case Reduced = 'reduced';
    case Confirmed = 'confirmed';
    case Refused = 'refused';
    case Abandoned = 'abandoned';
    case Expired = 'expired';

    /** Pages and an original PDF are taken only now. */
    public function isOpen(): bool
    {
        return $this === self::Received || $this === self::Reduced;
    }
}
