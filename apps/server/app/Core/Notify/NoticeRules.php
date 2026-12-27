<?php

declare(strict_types=1);

namespace App\Core\Notify;

use App\Core\Notify\Models\MessageLog;

/** What code decides about a message, by its text key; no setting reaches it (plan-WP-15 decisions 9 and 10). */
final class NoticeRules
{
    /**
     * The words a person must get in any case, because it is how they hear of it at all: also when their account is switched
     * off, over the limit per login and with an empty pot (plan-WP-15, "The 28 SMS of today"). Everything `security.` too.
     */
    private const array IN_ANY_CASE = [
        'accounts.deletion_accepted', 'accounts.dependant_deletion_accepted', 'accounts.removed_deletion_accepted',
        'accounts.deletion_last_notice', 'accounts.dependant_deletion_last_notice', 'accounts.removed_deletion_last_notice',
        'accounts.account_deleted',
        'accounts.deletion_in_progress', 'accounts.removed_deletion_in_progress', 'accounts.dependant_deletion_requested', 'accounts.deletion_kept', 'accounts.deletion_accept_undone',
        'accounts.phone_move_requested', 'accounts.phone_return_requested',
        'accounts.phone_move_decided', 'accounts.phone_move_old_number', 'accounts.phone_return_old_number', 'accounts.phone_move_refused',
    ];

    public static function goesInAnyCase(string $templateKey): bool
    {
        return str_starts_with($templateKey, 'security.') || in_array($templateKey, self::IN_ANY_CASE, true);
    }

    /**
     * A word to somebody who is erased, or about a child who is: every other account text names the person it is about, and an
     * erasure takes that away (EndMessagesOf). When such a row ends, its text goes as well.
     */
    public static function isLastWord(MessageLog $row): bool
    {
        return $row->person_id === null && in_array($row->template_key, self::IN_ANY_CASE, true);
    }
}
