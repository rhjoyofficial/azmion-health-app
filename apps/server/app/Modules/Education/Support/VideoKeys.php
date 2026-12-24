<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

/** The permission keys of module M16 as the catalogue names them (database/data/permission-matrix.php). */
final class VideoKeys
{
    public const string WATCH = 'education.videos.watch';

    public const string REPORT = 'education.videos.report';

    public const string MANAGE_OWN = 'education.videos.manage_own';

    public const string UPLOAD_COMPANY = 'education.company_videos.upload';

    public const string DECIDE = 'education.doctor_videos.decide';

    public const string MODERATE = 'education.videos.moderate';

    public const string MANAGE_TOPICS = 'education.topics.manage';

    /** The library of the staff too. */
    public const string READ_REPORTS = 'education.reports.read';
}
