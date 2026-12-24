<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Files\Models\StoredFile;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use Carbon\CarbonImmutable;

/**
 * Until when a doctor may open an own PDF (plan-WP-11 decision 14, CR-32): `doctors.own_document_open_hours` after the
 * server stored it, closed at the very end of that time; 0 hours = never. The setting is read each time and copied
 * nowhere, so a lower value closes what was sent before. The Policy, the link and the page all ask here. An own PICTURE
 * has no such limit: the Policy does not ask for one.
 */
final class OwnDocumentWindow
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    /** The end of the time, or null when it is closed. */
    public function openUntil(StoredFile $file): ?CarbonImmutable
    {
        $until = $file->created_at->addHours($this->settings->int('doctors.own_document_open_hours'));

        return $this->clock->now()->lessThan($until) ? $until : null;
    }
}
