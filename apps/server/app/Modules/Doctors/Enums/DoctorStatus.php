<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Enums;

/** `doctors.status` (plan-WP-11 decision 7). The allowed moves stand in Models\Doctor::statusTransitions(). */
enum DoctorStatus: string
{
    case Draft = 'draft';
    case Applied = 'applied';
    case UnderReview = 'under_review';
    case ChangesRequested = 'changes_requested';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Suspended = 'suspended';
    case Left = 'left';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
