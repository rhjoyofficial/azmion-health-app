<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use Illuminate\Support\Facades\DB;

/**
 * Has this doctor agreed to the newest onboarding text (plan-WP-11 decisions 9 and 46)? Asked at approve, at going on
 * duty and, from WP-16, at the join of a call; a no is always 422 `doctor_consent_required`. The Bangla and the English
 * text are two rows with one version, so the VERSION is compared and never the id. With no published text at all the
 * answer is no.
 */
final class DoctorConsentStatus
{
    /** `consent_documents.key` of the text every doctor accepts. */
    public const string DOCUMENT_KEY = 'doctor_onboarding';

    /** The version a doctor must have agreed to; null while no text is published. */
    public function currentVersion(): ?int
    {
        $version = DB::table('consent_documents')->where('key', self::DOCUMENT_KEY)->where('status', 'published')->max('version');

        return $version === null ? null : (int) $version;
    }

    public function isCurrent(string $doctorId): bool
    {
        $current = $this->currentVersion();
        if ($current === null) {
            return false;
        }

        $newest = DB::table('doctor_consent_records as r')->join('consent_documents as d', 'd.id', '=', 'r.consent_document_id')
            ->where('r.doctor_id', $doctorId)->where('d.key', self::DOCUMENT_KEY)
            ->orderByDesc('r.recorded_at')->orderByDesc('r.id')
            ->first(['r.action', 'd.version']);

        return $newest !== null && $newest->action === 'given' && (int) $newest->version === $current;
    }
}
