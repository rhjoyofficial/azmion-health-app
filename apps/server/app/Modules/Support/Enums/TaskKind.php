<?php

declare(strict_types=1);

namespace App\Modules\Support\Enums;

/** What a task of the office is for (`support_tasks.kind`, plan-WP-15 decision 23). */
enum TaskKind: string
{
    /** After the emergency button of a doctor (WP-19). */
    case CareCall = 'care_call';
    case CallBack = 'call_back';
    case RefundFollowUp = 'refund_follow_up';
    case DataRequestFollowUp = 'data_request_follow_up';

    /** Nobody has seen a dangerous value (WP-18b). The task names no value. */
    case CriticalAlert = 'critical_alert';
    case LockedOut = 'locked_out';

    /** A message that must arrive did not (decision 7). */
    case Undelivered = 'undelivered';

    /** A danger word that nobody of ours has looked at (decision 34). */
    case DangerMessage = 'danger_message';
}
