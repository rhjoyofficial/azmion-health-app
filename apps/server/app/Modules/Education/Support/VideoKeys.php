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

    /** The website and the blog. */
    public const string EDIT_WEBSITE = 'admin.web_pages.edit';

    /**
     * Who changes a topic holds both. The medical lead holds MANAGE_TOPICS for the safety text only (spec/03 M16, note "ML A*"), and a
     * topic is a part of the public website; that second key is with the content editor and the admin.
     */
    public const array TOPICS = [self::MANAGE_TOPICS, self::EDIT_WEBSITE];

    /** The library of the staff too. */
    public const string READ_REPORTS = 'education.reports.read';
}
