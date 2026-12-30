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

    public const string CHAT_USE = 'support.chat.use';

    public const string CHAT_ANSWER = 'support.chat.answer';

    public const string TASKS_WORK = 'support.call_tasks.work';

    public const string COMPLAINT_FILE = 'support.complaints.file';

    public const string COMPLAINT_HANDLE = 'support.complaints.handle';

    /** A doctor answers a question of ours; the complaint behind it is never shown (plan-WP-15 decision 29). */
    public const string QUESTION_ANSWER = 'support.complaints.answer_own';

    /** A patient reviews, a doctor writes a note; whose consult it is is asked by ReviewSide and GiveFeedback (plan-WP-15 decision 35). */
    public const string RATINGS_GIVE = 'support.ratings.give';

    public const string REVIEWS_MODERATE = 'support.reviews.moderate';
}
