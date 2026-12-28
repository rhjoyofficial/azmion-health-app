<?php

declare(strict_types=1);

namespace App\Modules\Support\Support;

/** The permission keys of the messages (`database/data/permission-matrix.php`, M09). */
final class SupportPermissions
{
    public const string NOTICES = 'support.notifications.read_own';

    public const string TEXTS_EDIT = 'support.templates.edit';

    /** An admin, never a content editor (plan-WP-15 decision 19). */
    public const string TEXTS_PUBLISH = 'support.templates.publish';

    /** The office and the admins; no page behind it shows the words of a message (plan-WP-15 decision 18). */
    public const string MESSAGE_LOG = 'support.message_log.read';
}
