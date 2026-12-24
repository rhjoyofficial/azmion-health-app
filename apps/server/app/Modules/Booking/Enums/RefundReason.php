<?php

declare(strict_types=1);

namespace App\Modules\Booking\Enums;

/** `bookings.refund_reason` (plan-WP-12 decision 29): why something may be owed back. WP-13 settles the open rows. */
enum RefundReason: string
{
    case PatientCancel = 'patient_cancel';
    case DoctorUnavailable = 'doctor_unavailable';
    case OfficeCancel = 'office_cancel';
    case InstantQueueTimeout = 'instant_queue_timeout';
    case QueueLeft = 'queue_left';
    case HoldExpiredPaid = 'hold_expired_paid';
    case DoctorNoShow = 'doctor_no_show';
    case PatientNoShow = 'patient_no_show';
}
