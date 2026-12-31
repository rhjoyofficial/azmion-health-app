<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

/** The keys of the permission matrix behind the pages for recordings (plan-WP-16 decisions 36 and 38). */
final class RecordingOffice
{
    public const string ASK = 'calls.recording_requests.create';

    public const string DECIDE = 'calls.recording_requests.approve';

    public const string DELIVER = 'calls.recording_requests.deliver';

    public const string REVIEW = 'admin.quality_review.run';
}
